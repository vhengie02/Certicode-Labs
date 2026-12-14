import * as vscode from 'vscode';
import * as http from 'http';
import * as https from 'https';
import { URL } from 'url';
import * as crypto from 'crypto';
import WebSocketPolyfill from 'ws';
import { isLabFolderFor, labFolderName, labIdOf, relativePathInside } from './labFolder';
import { SupabaseTransport } from './teamSync/supabaseTransport';
import { TeamDoc } from './teamSync/teamDoc';
import { DocStore } from './teamSync/transport';
import { VscodeSyncHost } from './teamSync/vscodeHost';
import { isShareableName, WorkspaceSync } from './teamSync/workspaceSync';

const API_PREFIX = '/api/v1';
// Sent with every request so the server can tell students running an outdated build.
const EXTENSION_VERSION: string = vscode.extensions.getExtension('certicode.certicode-labs')?.packageJSON?.version ?? '0.0.0';
// Check progress and submit run the code and then grade it with Claude on the server
// (up to ~25 s + 45 s, capped at 60 s on Vercel), so they get more than the default 15 s.
const GRADING_TIMEOUT_MS = 90000;
const TRUSTED_BACKENDS_KEY = 'certicode.trustedBackends';
const STARTER_OWNERS_KEY = 'certicode.starterFileOwners';
// The connected session, so a window reload can pick it up again. The token lives in SecretStorage.
const RESUME_SESSION_KEY = 'certicode.resumeSession';
/** The anomaly warning last shown, so a window reload doesn't show it again. */
const SHOWN_WARNING_KEY = 'certicode.shownAnomalyWarning';
/**
 * The files.readonlyInclude pattern this extension added while an attempt is paused, with its
 * workspace and session. Kept across reloads, so a resume while VS Code was closed still
 * unlocks the files.
 */
const PAUSE_LOCK_KEY = 'certicode.pauseLock';
const RESUME_TOKEN_SECRET = 'certicode.resumeSessionToken';
// A reload restarts the extension within seconds; the server waits 12 s before treating VS Code as closed.
// This must end first, leaving time for the first ping: once the lab page leaves, the camera is off, and
// a resumed session would carry on without it. VsCodeResumeWindowTest checks the two values.
const RESUME_WINDOW_MS = 8000;
// Chat text shorter than this never excuses a paste (a one-letter message would match almost anything).
const MIN_CHAT_SNIPPET_LENGTH = 20;
// A chat message inside a paste excuses it only if the message is most of the pasted text.
const MIN_CHAT_SHARE_OF_PASTE = 0.8;
// An insertion this long, or a deletion this long, is treated as a block of code rather than typing.
const MIN_BLOCK_LENGTH = 25;
// A shorter insertion that matches the clipboard is flagged as a paste from this many characters,
// not counting whitespace. Below it, a copied name or keyword stays typing.
const MIN_SHORT_PASTE_CHARS = 8;
// Blocks kept so that pasting code the student cut earlier isn't flagged.
const MAX_REMOVED_BLOCKS = 50;
// Pasted text kept for the instructor. The server keeps the same amount.
const MAX_PASTE_SNIPPET_LENGTH = 10000;
// Code that arrives without being typed or pasted is reported from this size, not counting
// whitespace. A snippet or quick fix stays below it. The server's typing check uses the same size.
const LARGE_INSERT_MIN_CHARS = 100;
// Blocks this close together are one insert, because an AI tool can write an answer in parts.
const INSERT_RUN_GAP_MS = 3000;
// How long a block waits for its document to become dirty before it counts as a reload from disk.
const DIRTY_WAIT_MS = 250;
// A paste or drop the editor announced explains a change that arrives within this time.
const TRANSFER_MATCH_MS = 2000;
// New or changed lines from which a lab file changed outside the editor is reported.
const EXTERNAL_CHANGE_MIN_LINES = 5;
// Long enough for the editor's own save event to arrive before the file on disk is compared.
const DISK_CHECK_DELAY_MS = 1000;
// A blur can reach the extension a moment after our modal dialog closes; it is still the dialog's
const MODAL_FOCUS_GRACE_MS = 1000;
// Code files sent besides the lab's starter files. Only source types: notes, data and config can hold secrets.
const STUDENT_FILE_GLOB = '**/*.{c,cc,cpp,cxx,h,hpp,java,kt,py,js,jsx,ts,tsx,go,rs,cs,php,rb,swift,sh,html,css,sql}';
const STUDENT_FILE_EXCLUDE = '**/{node_modules,vendor,.git,build,out,dist,target,bin,obj,__pycache__,venv,.venv,.certicode,.vscode,.idea}/**';
// The same two lists, to test one file name against them
const STUDENT_FILE_EXTENSIONS = new Set(/\{(.+)\}$/.exec(STUDENT_FILE_GLOB)![1].split(','));
const STUDENT_FILE_EXCLUDED_FOLDERS = new Set(/\{(.+)\}/.exec(STUDENT_FILE_EXCLUDE)![1].split(','));

/** Whether a name relative to the lab folder is a code file that would be sent with the lab. */
function isStudentCodeFile(name: string): boolean {
    const folders = name.split('/');
    const fileName = folders.pop() ?? '';
    const dot = fileName.lastIndexOf('.');
    return dot >= 0
        && STUDENT_FILE_EXTENSIONS.has(fileName.slice(dot + 1).toLowerCase())
        && !folders.some(folder => STUDENT_FILE_EXCLUDED_FOLDERS.has(folder));
}
// Files looked at in the lab folder, so a very large folder can't slow down a submit.
const MAX_STUDENT_FILES_SCANNED = 500;
// The server refuses a whole submission over these (MAX_SUBMISSION_FILES and MAX_SUBMISSION_CHARS).
const MAX_SUBMISSION_FILES = 50;
const MAX_SUBMISSION_FILE_CHARS = 100000;
// All the extra files together, to keep the request well under the host's body size limit.
const MAX_STUDENT_FILES_CHARS = 300000;
// Covers the time between the attempt starting on the server and this editor hearing about it.
const ATTEMPT_START_SLACK_MS = 60000;

export class SidebarProvider implements vscode.WebviewViewProvider, vscode.Disposable {
    private _view?: vscode.WebviewView;
    private _sessionId?: number;
    private _backendUrl: string = 'http://localhost';
    private _apiToken?: string;
    private _pingInterval?: any;
    private _chatPollInterval?: any;
    private _isReconnecting: boolean = false;
    private _lastSessionData: any = null;
    // A check-progress or submit is waiting on the grader; further clicks are ignored until it answers
    private _gradingInFlight: boolean = false;

    // Feature 1: Starter Files & Integrity
    private _starterFileSnapshots: Map<string, string> = new Map();
    // Each lab file as this editor last left it on disk, to notice changes made elsewhere. Starter
    // files, and code files that appeared in the lab folder during the attempt.
    private _starterDiskTexts: Map<string, string> = new Map();
    // Files that appeared on disk since the last disk check, by URI
    private _createdFiles: Map<string, vscode.Uri> = new Map();
    private _diskCheckTimer?: NodeJS.Timeout;
    /** What to do once a document becomes dirty, by document (see whenDirty). */
    private _awaitingDirty: Map<string, Set<() => void>> = new Map();
    // Read-only starter files (document URI -> original content) and a re-entrancy flag for restoring them
    private _readonlyFiles: Map<string, { name: string; content: string }> = new Map();
    private _restoringReadonly = false;
    private _filesGenerated: boolean = false;
    // The folder this session's lab files live in, once found (see labFolder)
    private _labFolderUri?: vscode.Uri;
    private _fileWatcher?: vscode.FileSystemWatcher;
    private _missingFiles: string[] = [];

    // Feature 2: Diff Engine & Attribution
    private _diffDebounceTimer?: NodeJS.Timeout;
    private _lastDiffStats: { lines_added: number; lines_deleted: number; lines_modified: number; files: any[] } = {
        lines_added: 0,
        lines_deleted: 0,
        lines_modified: 0,
        files: []
    };

    // Feature 3: Team Chat
    private _unreadChatCount: number = 0;
    private _isChatTabActive: boolean = false;
    // Recent chat text and who wrote it. Only a teammate's message excuses a paste
    private _recentChatSnippets: Array<{ text: string; userId: unknown }> = [];
    // Text the editor said it is pasting or dropping, by document. A drop never touches the
    // clipboard, and the clipboard can't be read everywhere, so this is checked first.
    private _pendingTransfers: Array<{ document: string; text: string; source: 'paste' | 'drop'; until: number }> = [];

    // Moving the student's own code isn't a paste from outside. The latest text of each open
    // document gives what a change removed, and removed blocks stay in reach for the paste.
    private _documentTexts: Map<string, string> = new Map();
    private _removedBlocks: Array<{ document: string; text: string; fromLabFile: boolean }> = [];

    // Blocks that were neither typed nor pasted, kept until it's clear how large the insert is
    private _insertRun?: { document: string; file: string; text: string; wpm: number };
    private _insertRunTimer?: NodeJS.Timeout;

    // Feature 4: WPM Baseline & Paste Anomaly Interceptor
    private _keystrokeTimestamps: number[] = [];
    private _totalKeystrokes: number = 0;
    private _currentWpm: number = 0;
    private _wpmSyncTimer?: NodeJS.Timeout;

    // Feature 5: Focus Tracking & Live Leaderboard
    private _windowStateListener?: vscode.Disposable;
    /** How many of our own modal dialogs are open; each one takes OS focus from the window. */
    private _openModalDialogs = 0;
    /** When our last modal dialog closed, in ms since epoch. */
    private _lastModalClosedAt = 0;
    private _leaderboardInterval?: any;

    // Feature 11: Continuous Idle Detection & Overall Session WPM
    private _lastActivityTime: number = Date.now();
    private _lastIdleAlertMinutes: number = 0;
    private _sessionStartTime: number = Date.now();
    // When the attempt started by this computer's clock, to compare with file times on its disk
    private _attemptStartLocalMs: number = 0;
    private _idleCheckInterval?: any;
    private _cursorListener?: vscode.Disposable;
    private _scrollListener?: vscode.Disposable;
    private _activeEditorListener?: vscode.Disposable;
    private _taskListener?: vscode.Disposable;
    private _terminalListener?: vscode.Disposable;
    /** Shared typing on a group lab: the team's files, kept the same in every teammate's editor. */
    private _teamSync?: WorkspaceSync;
    private _teamSyncHost?: VscodeSyncHost;
    /** Which session and team the running (or starting) shared typing is for. */
    private _teamSyncKey?: string;
    private _teamSyncState?: { state: 'on' | 'connecting' | 'off'; reason?: string };
    /** Counts starts and stops of shared typing, so a start that was overtaken knows it. */
    private _teamSyncGeneration = 0;
    /** The files are open and bound: the line counts can come from shared typing. */
    private _teamSyncReady = false;
    /** What a stopped shared typing still had on its way to the editor, briefly. */
    private _stoppedTeamSync?: { host: VscodeSyncHost; inFlight: Map<string, string>; until: number };
    private _lastUndoWarning = 0;

    // WebSocket Real-time Unified Stream (Features 1, 2, 5)
    private _ws?: any;
    private _wsConnected: boolean = false;
    // Polling is only paused once the server confirms a channel subscription.
    private _wsSubscribed: boolean = false;
    private _wsReconnectTimer?: any;
    private _wsRetryDelayMs: number = 10000;

    private _seenChatCount: number = 0;
    private _lastChatCount: number = 0;
    // Workspace-wide listeners, registered once and disposed with the provider.
    private _workspaceDisposables: vscode.Disposable[] = [];
    private _outdatedWarnedSessionId: number | undefined;
    // Set when the server refuses this build (426 extension_outdated); syncing stops until the next connect.
    private _extensionRejected?: { minVersion: string; downloadUrl: string };

    constructor(
        private readonly _extensionUri: vscode.Uri,
        private readonly _globalState: vscode.Memento,
        private readonly _secrets: vscode.SecretStorage
    ) {}

    /**
     * Reconnect to the session this window had before a reload. VS Code shuts the extension down
     * the same way for a reload and a close, so a shutdown only counts as a reload if the
     * extension starts again within RESUME_WINDOW_MS; after that the student starts again from
     * the lab page.
     */
    public async resumeAfterReload(): Promise<void> {
        const saved = this._globalState.get<{ backendUrl: string; sessionId: number; closedAt?: number }>(RESUME_SESSION_KEY);
        if (!saved?.closedAt || Date.now() - saved.closedAt > RESUME_WINDOW_MS) {
            await this.forgetSession();
            return;
        }
        // Only a server the student already approved; a resume never asks
        if (!this._globalState.get<string[]>(TRUSTED_BACKENDS_KEY, []).includes(saved.backendUrl)) {
            await this.forgetSession();
            return;
        }
        const token = await this._secrets.get(RESUME_TOKEN_SECRET);
        await this.connectToSession(saved.backendUrl, saved.sessionId, token || undefined);
    }

    private async rememberSession(): Promise<void> {
        if (!this._backendUrl || !this._sessionId) {
            return;
        }
        await this._globalState.update(RESUME_SESSION_KEY, { backendUrl: this._backendUrl, sessionId: this._sessionId });
        if (this._apiToken) {
            await this._secrets.store(RESUME_TOKEN_SECRET, this._apiToken);
        } else {
            await this._secrets.delete(RESUME_TOKEN_SECRET);
        }
    }

    private async forgetSession(): Promise<void> {
        await this._globalState.update(RESUME_SESSION_KEY, undefined);
        await this._secrets.delete(RESUME_TOKEN_SECRET);
    }

    public dispose() {
        this.stopSessionTimers();
        this._workspaceDisposables.forEach(d => d.dispose());
        this._workspaceDisposables = [];
        if (this._windowStateListener) { this._windowStateListener.dispose(); this._windowStateListener = undefined; }
    }

    /**
     * Stop every timer, listener, and socket tied to the active session.
     */
    private stopSessionTimers() {
        if (this._pingInterval) { clearInterval(this._pingInterval); this._pingInterval = undefined; }
        if (this._chatPollInterval) { clearInterval(this._chatPollInterval); this._chatPollInterval = undefined; }
        if (this._leaderboardInterval) { clearInterval(this._leaderboardInterval); this._leaderboardInterval = undefined; }
        if (this._wpmSyncTimer) { clearTimeout(this._wpmSyncTimer); this._wpmSyncTimer = undefined; }
        if (this._diffDebounceTimer) { clearTimeout(this._diffDebounceTimer); this._diffDebounceTimer = undefined; }
        if (this._diskCheckTimer) { clearTimeout(this._diskCheckTimer); this._diskCheckTimer = undefined; }
        if (this._insertRunTimer) { clearTimeout(this._insertRunTimer); this._insertRunTimer = undefined; }
        this._insertRun = undefined;
        if (this._idleCheckInterval) { clearInterval(this._idleCheckInterval); this._idleCheckInterval = undefined; }
        this.disposeActivityListeners();
        this.disconnectWebSocket();
        this.stopTeamSync();
    }

    /**
     * Ask before talking to a backend the student has not connected to before. Deep links can
     * name any server, and a connected server decides which files are written to the workspace.
     */
    private async ensureTrustedBackend(rawUrl: string): Promise<string | undefined> {
        let url: URL;
        try {
            url = new URL(rawUrl.trim());
        } catch {
            vscode.window.showErrorMessage(`CertiCode: "${rawUrl}" is not a valid backend URL.`);
            return undefined;
        }

        const isLocal = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname);
        if (url.protocol !== 'https:' && !(isLocal && url.protocol === 'http:')) {
            vscode.window.showErrorMessage('CertiCode: The backend must use https:// (http:// is only allowed for localhost).');
            return undefined;
        }

        const origin = url.origin;
        const trusted = this._globalState.get<string[]>(TRUSTED_BACKENDS_KEY, []);
        if (!trusted.includes(origin)) {
            const choice = await this.showModalWarning(
                `Connect to the CertiCode lab server at ${origin}? It will be able to create files in your workspace and receive your code and activity.`,
                'Connect'
            );
            if (choice !== 'Connect') {
                return undefined;
            }
            await this._globalState.update(TRUSTED_BACKENDS_KEY, [...trusted, origin]);
        }

        return origin;
    }

    /**
     * Resolve a server-provided relative file name inside the workspace root.
     * Rejects absolute paths and anything that would escape the root (e.g. "../../.bashrc").
     */
    private resolveWorkspaceFile(rootUri: vscode.Uri, name: unknown): vscode.Uri | undefined {
        if (typeof name !== 'string' || name.trim() === '') {
            return undefined;
        }
        const normalized = name.replace(/\\/g, '/');
        const segments = normalized.split('/');
        if (normalized.startsWith('/') || /^[a-zA-Z]:/.test(normalized) || segments.some(s => s === '..')) {
            return undefined;
        }
        return vscode.Uri.joinPath(rootUri, ...segments.filter(s => s !== '' && s !== '.'));
    }

    /**
     * The folder this lab's files live in: a folder of its own inside the workspace, found
     * again by the lab's id on a resume. A lab already in progress from an older build, which
     * wrote its files straight into the workspace, stays there, so the student's work is found.
     * Undefined when no folder is open.
     */
    private async labFolder(): Promise<vscode.Uri | undefined> {
        const root = vscode.workspace.workspaceFolders?.[0]?.uri;
        if (!root) { return undefined; }
        if (this._labFolderUri) { return this._labFolderUri; }

        const lab = this._lastSessionData?.laboratory;
        const id = labIdOf(lab);
        if (id === undefined) {
            // No lab to name a folder after (not synced yet, or an older server): the workspace itself
            return root;
        }
        this._labFolderUri = await this.findLabFolder(root, id, lab);
        return this._labFolderUri;
    }

    private async findLabFolder(root: vscode.Uri, id: number, lab: any): Promise<vscode.Uri> {
        // The student opened the lab's own folder in VS Code
        const rootName = root.fsPath.split(/[\\/]/).filter(Boolean).pop() ?? '';
        if (isLabFolderFor(rootName, id)) {
            return root;
        }

        try {
            const existing = (await vscode.workspace.fs.readDirectory(root))
                .filter(([name, type]) => (type & vscode.FileType.Directory) !== 0 && isLabFolderFor(name, id))
                .map(([name]) => name)
                .sort();
            if (existing.length > 0) {
                return vscode.Uri.joinPath(root, existing[0]);
            }
        } catch {
            // An unreadable workspace: the lab gets a new folder
        }

        if (await this.hasSessionFilesAtRoot(root, lab?.starter_files || [])) {
            return root;
        }
        return vscode.Uri.joinPath(root, labFolderName(lab?.title, id));
    }

    /**
     * Whether an older build wrote this session's starter files straight into the workspace and
     * they are still there.
     */
    private async hasSessionFilesAtRoot(root: vscode.Uri, starterFiles: Array<{ name?: unknown }>): Promise<boolean> {
        if (!this._sessionId) { return false; }
        const owners = this.starterFileOwners(root);
        for (const file of starterFiles) {
            const fileUri = this.resolveWorkspaceFile(root, file.name);
            if (!fileUri || owners[file.name as string] !== this._sessionId) { continue; }
            try {
                await vscode.workspace.fs.stat(fileUri);
                return true;
            } catch {
                // Gone: not where the work is
            }
        }
        return false;
    }

    /** A path as the student sees it in the explorer: relative to the workspace, with "/". */
    private workspacePathOf(uri: vscode.Uri): string {
        const root = vscode.workspace.workspaceFolders?.[0]?.uri;
        return (root && relativePathInside(root.fsPath, uri.fsPath)) || uri.fsPath;
    }

    /**
     * Read a lab file as the student currently sees it: the open editor buffer (including
     * unsaved edits) when the file is open, otherwise the file on disk.
     */
    private async readWorkspaceText(fileUri: vscode.Uri): Promise<string> {
        const openDoc = vscode.workspace.textDocuments.find(d => d.uri.toString() === fileUri.toString());
        if (openDoc) {
            return openDoc.getText();
        }
        return new TextDecoder().decode(await vscode.workspace.fs.readFile(fileUri));
    }

    /**
     * Whether an editor event comes from the student's own code, as opposed to Output panels,
     * logs, settings, or files outside the lab workspace.
     */
    private isStudentDocument(doc: vscode.TextDocument): boolean {
        if (doc.uri.scheme === 'untitled') {
            return true;
        }
        return doc.uri.scheme === 'file' && vscode.workspace.getWorkspaceFolder(doc.uri) !== undefined;
    }

    public resolveWebviewView(
        webviewView: vscode.WebviewView,
        context: vscode.WebviewViewResolveContext,
        _token: vscode.CancellationToken
    ) {
        this._view = webviewView;

        webviewView.webview.options = {
            enableScripts: true,
            localResourceRoots: [this._extensionUri]
        };

        webviewView.webview.html = this._getHtmlForWebview(webviewView.webview);

        if (this._sessionId) {
            this.startMonitoring();
            if (this._lastSessionData) {
                webviewView.webview.postMessage({
                    type: 'update',
                    data: this._lastSessionData,
                    isReconnecting: false
                });
            }
        }

        // Listen for postMessages from Webview
        webviewView.webview.onDidReceiveMessage(async (data) => {
            switch (data.type) {
                case 'webviewReady': {
                    if (this._teamSyncState) {
                        this._view?.webview.postMessage({ type: 'teamSync', ...this._teamSyncState });
                    }
                    if (this._extensionRejected) {
                        this.postExtensionOutdated();
                    } else if (this._sessionId) {
                        if (this._lastSessionData) {
                            this._view?.webview.postMessage({
                                type: 'update',
                                data: this._lastSessionData,
                                isReconnecting: false
                            });
                        } else {
                            await this.syncSessionState();
                        }
                    }
                    break;
                }
                case 'checkProgress': {
                    this.handleCheckProgress();
                    break;
                }
                case 'submit': {
                    this.handleSubmit();
                    break;
                }
                case 'exit': {
                    this.handleExit(data.skipConfirm ? false : true);
                    break;
                }
                case 'chooseLeader': {
                    this.handleChooseLeader(Number(data.candidateId));
                    break;
                }
                case 'sendChat': {
                    if (this.isGroupLab()) {
                        this.handleSendChat(data.message, data.codeSnippet);
                    }
                    break;
                }
                case 'openUpdateDownload': {
                    if (this._extensionRejected?.downloadUrl) {
                        vscode.env.openExternal(vscode.Uri.parse(this._extensionRejected.downloadUrl));
                    }
                    break;
                }
                case 'setChatTabActive': {
                    this._isChatTabActive = data.active;
                    if (data.active) {
                        this._unreadChatCount = 0;
                        this._seenChatCount = this._lastChatCount;
                        this._view?.webview.postMessage({ type: 'unreadReset' });
                    }
                    break;
                }
                case 'retryFileGeneration': {
                    if (this._lastSessionData?.laboratory?.starter_files) {
                        await this.provisionStarterFiles(this._lastSessionData.laboratory.starter_files);
                    }
                    break;
                }
                case 'openFile': {
                    const folder = await this.labFolder();
                    const fileUri = folder ? this.resolveWorkspaceFile(folder, data.name) : undefined;
                    if (fileUri) {
                        try {
                            const doc = await vscode.workspace.openTextDocument(fileUri);
                            await vscode.window.showTextDocument(doc, { preview: false });
                            break;
                        } catch {}
                    }
                    const sfile = (this._lastSessionData?.laboratory?.starter_files || []).find((f: any) => f.name === data.name);
                    if (sfile) {
                        await this.openUnsavedStarterFile(sfile);
                    }
                    break;
                }
                case 'getLeaderboard': {
                    await this.fetchLeaderboard();
                    break;
                }
                case 'telemetry':
                case 'cameraTelemetry': {
                    await this.sendTelemetry(data.eventType, data.payload);
                    break;
                }
            }
        });

        // Catch up on chat and leaderboard skipped or slowed while the view was hidden
        webviewView.onDidChangeVisibility(() => {
            if (webviewView.visible && this._sessionId) {
                this.fetchChatMessages();
                this.fetchLeaderboard();
            }
        });

        // Setup FileSystemWatcher and Document change tracking
        this.setupWorkspaceWatchers();
    }

    /**
     * Connect directly to a session (called via deep-linking custom URI handler).
     * This is the only way in: students start labs from the website, never by typing session details.
     */
    public async connectToSession(backendUrl: string, sessionId: number, apiToken?: string): Promise<boolean> {
        const origin = await this.ensureTrustedBackend(backendUrl);
        if (!origin) {
            return false;
        }

        // Another lab or attempt: forget the previous one's starter baseline, read-only files
        // and session data, so diffs and paste checks compare against this lab's files
        if (this._sessionId !== sessionId) {
            this._starterFileSnapshots.clear();
            this._starterDiskTexts.clear();
            this._createdFiles.clear();
            this._pendingTransfers = [];
            this._readonlyFiles.clear();
            this._removedBlocks = [];
            this._lastSessionData = null;
            this._attemptStartLocalMs = 0;
            this._filesGenerated = false;
            this._labFolderUri = undefined;
        }

        this._backendUrl = origin;
        this._sessionId = sessionId;
        this._apiToken = apiToken;
        this._extensionRejected = undefined;

        // If view already exists, re-render its HTML immediately so the webview launches into session mode
        if (this._view) {
            this._view.webview.html = this._getHtmlForWebview(this._view.webview);
        }

        this.startMonitoring();
        this.rememberSession().catch(() => { /* a reload then needs the lab page again */ });

        // Send immediate ping to notify backend that VS Code extension is active
        this.sendVsCodePing();

        // Focus the sidebar view in VS Code
        vscode.commands.executeCommand('workbench.view.extension.certicode-explorer');
        vscode.commands.executeCommand('certicode-labs.sidebar.focus');
        return true;
    }

    public async sendVsCodePing() {
        if (!this._sessionId) {
            return;
        }
        try {
            const prefix = API_PREFIX;
            await this.makeRequest('POST', `${prefix}/sessions/${this._sessionId}/ping`, {
                source: 'vscode',
                client: 'vscode_extension',
                timestamp: new Date().toISOString()
            });
        } catch (err) {
            // Heartbeat warning ignored
        }
    }

    /**
     * Tell the server this VS Code window is closing, so the browser page leaves
     * camera mode now instead of waiting for the heartbeat to go stale.
     */
    public async notifyVsCodeClosed() {
        if (!this._sessionId) {
            return;
        }
        // If this is a reload, the next activation resumes the session (resumeAfterReload)
        const saved = this._globalState.get<{ backendUrl: string; sessionId: number }>(RESUME_SESSION_KEY);
        if (saved?.sessionId === this._sessionId) {
            await this._globalState.update(RESUME_SESSION_KEY, { ...saved, closedAt: Date.now() });
        }
        try {
            await this.makeRequest('POST', `${API_PREFIX}/sessions/${this._sessionId}/vscode-disconnect`, {
                source: 'vscode',
                client: 'vscode_extension',
                timestamp: new Date().toISOString()
            }, 3000);
        } catch (err) {
            // Best effort: the browser falls back to the stale heartbeat
        }
    }

    private startMonitoring() {
        if (this._pingInterval) {
            clearInterval(this._pingInterval);
        }
        if (this._chatPollInterval) {
            clearInterval(this._chatPollInterval);
        }
        if (this._leaderboardInterval) {
            clearInterval(this._leaderboardInterval);
        }

        this._filesGenerated = false;
        this._unreadChatCount = 0;
        this._keystrokeTimestamps = [];
        this._totalKeystrokes = 0;
        this._currentWpm = 0;
        this._seenChatCount = 0;
        this._lastChatCount = 0;
        this._wsRetryDelayMs = 10000;

        // Feature 11: Initialize Idle Tracking & Activity Listeners
        this._lastActivityTime = Date.now();
        this._lastIdleAlertMinutes = 0;
        this._sessionStartTime = Date.now();
        if (this._idleCheckInterval) {
            clearInterval(this._idleCheckInterval);
        }
        this._idleCheckInterval = setInterval(() => {
            this.checkIdleState();
        }, 20000);
        this.setupActivityListeners();

        // Setup window focus tracking (Feature 5)
        this.setupFocusTracking();

        // Live updates connect after the first session sync (see syncSessionState), which carries the config.
        this.disconnectWebSocket();

        // Sync immediately. The session read is also the heartbeat: the server records an
        // extension ping for it (X-Client: vscode), so there is no separate /ping call.
        this._syncFailures = 0;
        this.syncSessionState();
        this.fetchLeaderboard();

        // Sync every 15 seconds to detect dropped connections / keepalive. While the server
        // keeps failing, back off: every 30 s, 60 s, then 2 min until a sync succeeds.
        let syncTick = 0;
        this._pingInterval = setInterval(() => {
            syncTick++;
            if (syncTick % this.syncEveryTicks() === 0) {
                this.syncSessionState();
            }
        }, 15000);

        // Chat sync every 4 seconds while the sidebar is visible, every 16 seconds while hidden.
        // It keeps running when hidden because recent chat snippets feed paste suppression rule B.
        // Only team labs have a chat, and nothing is polled while the server is unreachable.
        let chatTick = 0;
        this._chatPollInterval = setInterval(() => {
            chatTick++;
            if (this._wsSubscribed || this._isReconnecting || !this.isGroupLab()) {
                return;
            }
            if (this._view?.visible || chatTick % 4 === 0) {
                this.fetchChatMessages();
            }
        }, 4000);

        // Leaderboard sync every 10 seconds, only while visible (display only)
        this._leaderboardInterval = setInterval(() => {
            if (!this._wsSubscribed && !this._isReconnecting && this._view?.visible) {
                this.fetchLeaderboard();
            }
        }, 10000);
    }

    /** Sync failures in a row; each one doubles the gap between syncs, up to 2 minutes. */
    private _syncFailures: number = 0;

    private syncEveryTicks(): number {
        return Math.min(8, 2 ** this._syncFailures);
    }

    private isGroupLab(): boolean {
        return this._lastSessionData?.is_group_lab === true;
    }

    /**
     * Live updates over Pusher Channels, when the server advertises it in the session payload
     * (`realtime`). Private channels are signed by the backend using this session's token.
     * Without that config the extension simply keeps polling.
     */
    private connectWebSocket() {
        this.disconnectWebSocket();

        const realtime = this._lastSessionData?.realtime;
        const WSClass = (globalThis as any).WebSocket || (global as any).WebSocket;
        if (!WSClass || !this._sessionId || !realtime?.key || !realtime?.ws_host) {
            return;
        }

        const sessionId = this._sessionId;
        const channels = [`private-lab-session.${sessionId}`, `private-lab-session.${sessionId}.chat`];
        const subscribed = new Set<string>();

        try {
            const ws = new WSClass(`wss://${realtime.ws_host}/app/${encodeURIComponent(realtime.key)}?protocol=7&client=js&version=8.4.0&flash=false`);
            this._ws = ws;

            ws.onopen = () => {
                this._wsConnected = true;
            };

            ws.onmessage = async (event: any) => {
                let payload: any;
                try {
                    payload = JSON.parse(typeof event.data === 'string' ? event.data : event.data.toString());
                } catch {
                    return; // Ignore frame parsing errors
                }
                const data = typeof payload.data === 'string' ? this.safeJson(payload.data) : payload.data;

                switch (payload.event) {
                    case 'pusher:connection_established':
                        for (const channel of channels) {
                            try {
                                const res = await this.makeRequest('POST', `${API_PREFIX}/sessions/${sessionId}/broadcasting/auth`, {
                                    socket_id: data?.socket_id,
                                    channel_name: channel
                                });
                                const auth = res.status === 200 ? this.safeJson(res.body)?.auth : undefined;
                                if (auth && this._ws === ws) {
                                    ws.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel, auth } }));
                                }
                            } catch {
                                // Stay on polling for this channel
                            }
                        }
                        return;
                    case 'pusher_internal:subscription_succeeded':
                        subscribed.add(payload.channel);
                        // Only stop polling once both channels deliver (chat also feeds paste suppression)
                        this._wsSubscribed = channels.every(c => subscribed.has(c));
                        this._wsRetryDelayMs = 10000;
                        return;
                    case 'pusher:ping':
                        ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
                        return;
                    case 'chat.message':
                        if (data?.chat) {
                            this.handleIncomingWsChat(data.chat);
                        }
                        return;
                    case 'diff.updated':
                        if (data?.diff_stats) {
                            this._lastDiffStats = data.diff_stats;
                            this._view?.webview.postMessage({ type: 'diffUpdate', diffStats: this._lastDiffStats });
                        }
                        return;
                    case 'leaderboard.updated':
                        if (data?.leaderboard) {
                            this._view?.webview.postMessage({
                                type: 'leaderboardData',
                                leaderboard: data.leaderboard.leaderboard || [],
                                availability_mode: data.leaderboard.availability_mode || 'open',
                                shared_time_remaining_formatted: data.leaderboard.shared_time_remaining_formatted,
                                live_status: data.leaderboard.live_status
                            });
                        }
                        return;
                }
            };

            ws.onerror = () => {
                this._wsConnected = false;
            };

            ws.onclose = () => {
                if (this._ws !== ws) {
                    return; // a newer socket replaced this one; let it manage reconnects
                }
                this._wsConnected = false;
                this._wsSubscribed = false;
                if (this._sessionId && !this._wsReconnectTimer) {
                    // Back off: 10s, 20s, ... up to 5 min.
                    const delay = this._wsRetryDelayMs;
                    this._wsRetryDelayMs = Math.min(this._wsRetryDelayMs * 2, 300000);
                    this._wsReconnectTimer = setTimeout(() => {
                        this._wsReconnectTimer = undefined;
                        this.connectWebSocket();
                    }, delay);
                }
            };
        } catch {
            this._wsConnected = false;
        }
    }

    private safeJson(text: string): any {
        try {
            return JSON.parse(text);
        } catch {
            return undefined;
        }
    }

    private disconnectWebSocket() {
        if (this._wsReconnectTimer) {
            clearTimeout(this._wsReconnectTimer);
            this._wsReconnectTimer = undefined;
        }
        if (this._ws) {
            try { this._ws.close(); } catch {}
            this._ws = undefined;
        }
        this._wsConnected = false;
        this._wsSubscribed = false;
    }

    private handleIncomingWsChat(chat: any) {
        if (!chat) { return; }
        this.rememberChatText(chat);
        this._lastChatCount++;
        if (this._isChatTabActive) {
            this._seenChatCount = this._lastChatCount;
        } else {
            this._unreadChatCount++;
        }
        this._view?.webview.postMessage({
            type: 'chatAppend',
            chat: chat,
            unreadCount: this._unreadChatCount
        });
    }

    /**
     * Tell the student about a new anomaly warning (three, then the lab's anomaly action). The
     * server sends the count and a plain sentence, never the flag's details. Each warning is
     * shown once, keyed by its number and time, so a reopened attempt's new warning 1 still
     * shows. Not modal: a modal dialog takes OS focus on Windows, which would count as leaving
     * VS Code and could give the next warning by itself.
     */
    showAnomalyWarning(warnings: any) {
        const latest = warnings?.latest;
        if (!this._sessionId || !latest || typeof latest.number !== 'number' || typeof latest.message !== 'string') {
            return;
        }
        const key = `${this._sessionId}:${latest.number}:${latest.at ?? ''}`;
        if (this._globalState.get<string>(SHOWN_WARNING_KEY) === key) {
            return;
        }
        void this._globalState.update(SHOWN_WARNING_KEY, key);

        const max = typeof warnings.max === 'number' ? warnings.max : 3;
        const next = typeof warnings.next_step === 'string' ? ` ${warnings.next_step}` : '';
        const text = `CertiCode warning ${latest.number} of ${max}: ${latest.message}${next}`;
        if (warnings.stopped === true) {
            void vscode.window.showErrorMessage(text);
        } else {
            void vscode.window.showWarningMessage(text);
        }
    }

    /**
     * Hold the student's work while the attempt is paused after anomaly warnings: the lab's code
     * files become read-only (files.readonlyInclude, VS Code 1.79+) until the instructor resumes
     * or stops the attempt. The server refuses Check Progress and Submit meanwhile, so this only
     * keeps the student from typing into work that can't be handed in; a student can still turn
     * the setting off, and edits made anyway are flagged as before. The pattern covers code files
     * only, never .vscode/settings.json, which holds the setting itself.
     */
    async applyPauseState(warnings: any): Promise<void> {
        if (!this._sessionId || typeof warnings?.paused !== 'boolean') {
            return;
        }
        const lock = this._globalState.get<{ root: string; pattern: string | null; sessionId: number }>(PAUSE_LOCK_KEY);

        if (warnings.paused) {
            if (lock?.sessionId === this._sessionId) {
                return;
            }
            const root = vscode.workspace.workspaceFolders?.[0]?.uri;
            const folder = await this.labFolder();
            let pattern: string | null = null;
            if (root && folder) {
                const prefix = relativePathInside(root.fsPath, folder.fsPath);
                pattern = prefix ? `${prefix}/${STUDENT_FILE_GLOB}` : STUDENT_FILE_GLOB;
                await this.setReadonlyPattern(root, pattern, true);
            }
            await this._globalState.update(PAUSE_LOCK_KEY, { root: root?.fsPath ?? '', pattern, sessionId: this._sessionId });
            const next = typeof warnings.next_step === 'string' ? ` ${warnings.next_step}` : '';
            void vscode.window.showErrorMessage(
                `CertiCode: your attempt is paused.${next} Your lab files are read-only and Check Progress and Submit are held until then. Your time stands still.`
            );
            return;
        }

        if (!lock) {
            return;
        }
        if (lock.pattern && lock.root) {
            await this.setReadonlyPattern(vscode.Uri.file(lock.root), lock.pattern, false);
        }
        await this._globalState.update(PAUSE_LOCK_KEY, undefined);
        // A stopped attempt has its own message; only a resume is news here
        if (lock.sessionId === this._sessionId && warnings.stopped !== true) {
            void vscode.window.showInformationMessage('CertiCode: your instructor resumed your attempt. Your lab files can be edited again, and your time carries on.');
        }
    }

    /** Add or remove one files.readonlyInclude pattern, keeping the others (read-only starter files). */
    private async setReadonlyPattern(root: vscode.Uri, pattern: string, on: boolean): Promise<void> {
        try {
            const config = vscode.workspace.getConfiguration('files', root);
            const next: Record<string, boolean> = { ...(config.get<Record<string, boolean>>('readonlyInclude') || {}) };
            if (on) {
                next[pattern] = true;
            } else {
                delete next[pattern];
            }
            await config.update('readonlyInclude', Object.keys(next).length > 0 ? next : undefined, vscode.ConfigurationTarget.Workspace);
        } catch (e) {
            // Older VS Code doesn't know the setting; the server still holds the work
            console.warn('CertiCode: could not change files.readonlyInclude', e);
        }
    }

    /**
     * Ask once per session to install the latest build when the server says this one is too old.
     */
    private warnIfOutdated(data: any) {
        if (!data?.extension_outdated || this._outdatedWarnedSessionId === this._sessionId) {
            return;
        }
        this._outdatedWarnedSessionId = this._sessionId;
        const required = data.extension_min_version ? ` ${data.extension_min_version}` : '';
        vscode.window.showWarningMessage(
            `CertiCode: this extension (v${EXTENSION_VERSION}) is outdated. Install version${required} or newer so your lab works correctly.`,
            'Download update'
        ).then(choice => {
            if (choice === 'Download update' && data.extension_download_url) {
                vscode.env.openExternal(vscode.Uri.parse(data.extension_download_url));
            }
        });
    }

    /**
     * The server refused this build (426 extension_outdated). Retrying cannot help, so stop
     * every timer and tell the student to install the latest build.
     */
    private handleExtensionRejected(body: string) {
        if (this._extensionRejected) {
            return;
        }
        let data: any = {};
        try {
            data = JSON.parse(body);
        } catch {}
        this._extensionRejected = {
            minVersion: typeof data.min_version === 'string' ? data.min_version : '',
            downloadUrl: typeof data.download_url === 'string' ? data.download_url : `${this._backendUrl}/downloads/certicode-labs.vsix`,
        };
        this._isReconnecting = false;
        this.stopSessionTimers();
        this.postExtensionOutdated();

        const required = this._extensionRejected.minVersion ? ` ${this._extensionRejected.minVersion} or newer` : '';
        vscode.window.showErrorMessage(
            `CertiCode: this extension (v${EXTENSION_VERSION}) is no longer supported. Install version${required} to continue your lab.`,
            'Download update'
        ).then(choice => {
            if (choice === 'Download update' && this._extensionRejected?.downloadUrl) {
                vscode.env.openExternal(vscode.Uri.parse(this._extensionRejected.downloadUrl));
            }
        });
    }

    private postExtensionOutdated() {
        this._view?.webview.postMessage({
            type: 'extensionOutdated',
            minVersion: this._extensionRejected?.minVersion || ''
        });
    }

    private async syncSessionState() {
        if (!this._sessionId) {
            return;
        }

        try {
            const prefix = API_PREFIX;
            const result = await this.makeRequest('GET', `${prefix}/sessions/${this._sessionId}`);

            if (!this._sessionId) {
                return;
            }

            if (result.status === 200) {
                this._isReconnecting = false;
                this._syncFailures = 0;
                const data = JSON.parse(result.body);
                this._lastSessionData = data;
                this.warnIfOutdated(data);
                this.showAnomalyWarning(data.anomaly_warnings);
                void this.applyPauseState(data.anomaly_warnings);

                // A window reload restarts the count at zero, so carry on from the server's
                if (typeof data.keystroke_count === 'number') {
                    this._totalKeystrokes = Math.max(this._totalKeystrokes, data.keystroke_count);
                }

                if (data.realtime && !this._ws && !this._wsReconnectTimer) {
                    this.connectWebSocket();
                }

                if (data.started_at) {
                    const startedMs = new Date(data.started_at).getTime();
                    if (!isNaN(startedMs) && startedMs > 0) {
                        this._sessionStartTime = startedMs;
                    }
                    // From the server's elapsed time, so a wrong clock here doesn't matter
                    if (typeof data.elapsed_seconds === 'number') {
                        this._attemptStartLocalMs = Date.now() - data.elapsed_seconds * 1000;
                    }
                }

                // Feature 1: Provision starter files on first connect
                if (!this._filesGenerated && data.laboratory?.starter_files && Array.isArray(data.laboratory.starter_files)) {
                    await this.provisionStarterFiles(data.laboratory.starter_files);
                } else {
                    await this.verifyWorkspaceFileIntegrity();
                }

                this._view?.webview.postMessage({
                    type: 'update',
                    data: data,
                    isReconnecting: false
                });

                void this.updateTeamSync(data);

                // Fetch chats if group lab
                if (this.isGroupLab()) {
                    this.fetchChatMessages();
                }
            } else if (result.status === 401) {
                // Missing or wrong session token (e.g. connected by typing the ID instead of using the link).
                this._isReconnecting = false;
                this.stopSessionTimers();
                this._view?.webview.postMessage({
                    type: 'error',
                    message: 'This lab needs to be opened from the website. Open it on Certicode and click "Continue in VS Code".'
                });
                vscode.window.showErrorMessage('CertiCode: Not authorized for this lab session. Open the lab on the Certicode website and click "Continue in VS Code".');
            } else if (result.status === 426) {
                // makeRequest already stopped syncing and told the student to update
                return;
            } else if (result.status === 403) {
                this._isReconnecting = false;
                try {
                    const errData = JSON.parse(result.body);
                    this._view?.webview.postMessage({
                        type: 'liveLabBlocked',
                        error: errData.error || 'live_blocked',
                        message: errData.message || 'Access blocked for this Live Lab.'
                    });
                } catch {
                    this._view?.webview.postMessage({
                        type: 'liveLabBlocked',
                        error: 'live_blocked',
                        message: 'Access blocked for this Live Lab.'
                    });
                }
            } else {
                throw new Error(`Server returned status code: ${result.status}`);
            }
        } catch (err) {
            this._isReconnecting = true;
            this._syncFailures++;
            this._view?.webview.postMessage({
                type: 'reconnecting',
                isReconnecting: true
            });
        }
    }

    /**
     * Helper to detect document language from file extension.
     */
    private detectLanguage(filename: string): string {
        const ext = filename.split('.').pop()?.toLowerCase() || '';
        switch (ext) {
            case 'c':
            case 'h':
                return 'c';
            case 'cpp':
            case 'cc':
            case 'cxx':
            case 'hpp':
                return 'cpp';
            case 'java':
                return 'java';
            case 'py':
                return 'python';
            case 'js':
            case 'jsx':
                return 'javascript';
            case 'ts':
            case 'tsx':
                return 'typescript';
            case 'sh':
            case 'bash':
                return 'shellscript';
            case 'html':
                return 'html';
            case 'css':
                return 'css';
            case 'json':
                return 'json';
            default:
                return 'plaintext';
        }
    }

    /**
     * Make the lab's read-only starter files read-only in the editor (files.readonlyInclude,
     * VS Code 1.79+) and remember their original content so guardReadonlyFile can restore
     * them if they change anyway (older VS Code, or edits that slip through).
     */
    private async applyReadonlyStarterFiles(
        rootUri: vscode.Uri,
        labFolderUri: vscode.Uri,
        starterFiles: Array<{ name: string; content: string; is_readonly?: boolean }>
    ) {
        this._readonlyFiles.clear();
        const patterns: Record<string, boolean> = {};
        // The setting's patterns are relative to the workspace, and the files are in the lab folder
        const folderPrefix = relativePathInside(rootUri.fsPath, labFolderUri.fsPath);

        for (const file of starterFiles) {
            if (!file.is_readonly) { continue; }
            const fileUri = this.resolveWorkspaceFile(labFolderUri, file.name);
            if (!fileUri) { continue; }
            this._readonlyFiles.set(fileUri.toString(), { name: file.name, content: file.content || '' });
            const name = String(file.name).replace(/\\/g, '/').replace(/^\.?\//, '');
            patterns[folderPrefix ? `${folderPrefix}/${name}` : name] = true;
        }

        if (Object.keys(patterns).length === 0) { return; }
        try {
            const config = vscode.workspace.getConfiguration('files', rootUri);
            const current = config.get<Record<string, boolean>>('readonlyInclude') || {};
            await config.update('readonlyInclude', { ...current, ...patterns }, vscode.ConfigurationTarget.Workspace);
        } catch (e) {
            // Older VS Code doesn't know the setting; the guard below still protects the files
            console.warn('CertiCode: could not set files.readonlyInclude', e);
        }
    }

    /**
     * Undo any change to a read-only starter file by restoring its original content.
     */
    private async guardReadonlyFile(event: vscode.TextDocumentChangeEvent) {
        if (this._restoringReadonly || event.contentChanges.length === 0) { return; }
        const entry = this._readonlyFiles.get(event.document.uri.toString());
        if (!entry || event.document.getText() === entry.content) { return; }

        this._restoringReadonly = true;
        try {
            const doc = event.document;
            const edit = new vscode.WorkspaceEdit();
            edit.replace(doc.uri, new vscode.Range(doc.positionAt(0), doc.positionAt(doc.getText().length)), entry.content);
            await vscode.workspace.applyEdit(edit);
            if (doc.isDirty) { await doc.save(); }
        } finally {
            this._restoringReadonly = false;
        }
        vscode.window.showWarningMessage(`CertiCode: "${entry.name}" is read-only for this lab, so your change was undone.`);
    }

    /**
     * The session that wrote each starter file in a workspace folder (file name -> session id).
     */
    private starterFileOwners(rootUri: vscode.Uri): Record<string, number> {
        return { ...this._globalState.get<Record<string, number>>(`${STARTER_OWNERS_KEY}:${rootUri.toString()}`, {}) };
    }

    private async saveStarterFileOwners(rootUri: vscode.Uri, owners: Record<string, number>) {
        await this._globalState.update(`${STARTER_OWNERS_KEY}:${rootUri.toString()}`, owners);
    }

    /**
     * Open a starter file when no folder is open, so nothing can be written to disk. It is
     * unsaved but carries the lab's file name, not "Untitled-1": the tab, the save dialog and
     * the submission all need that name. An open copy keeps the student's text.
     */
    private async openUnsavedStarterFile(file: { name: string; content?: string }) {
        const fileName = file.name.split(/[\\/]/).pop() || file.name;
        const doc = await vscode.workspace.openTextDocument(vscode.Uri.from({ scheme: 'untitled', path: fileName }));
        if (doc.getText() === '' && file.content) {
            const edit = new vscode.WorkspaceEdit();
            edit.insert(doc.uri, new vscode.Position(0, 0), file.content);
            await vscode.workspace.applyEdit(edit);
        }
        await vscode.window.showTextDocument(doc, { preview: false });
    }

    /**
     * Feature 1: Generate starter files in active workspace and open primary file.
     */
    private async provisionStarterFiles(starterFiles: Array<{ name: string; content: string; is_primary?: boolean; is_readonly?: boolean }>) {
        if (!starterFiles || starterFiles.length === 0) {
            return;
        }

        const workspaceFolders = vscode.workspace.workspaceFolders;
        if (!workspaceFolders || workspaceFolders.length === 0) {
            // Fallback: Open files directly as active editor documents in VS Code!
            for (const file of starterFiles) {
                if (file.is_primary || starterFiles.length === 1) {
                    try {
                        await this.openUnsavedStarterFile(file);
                    } catch (e) {
                        console.error('Failed to open untitled document', e);
                    }
                }
            }

            // The session sync provisions until this is set, and would keep reopening the file
            this._filesGenerated = true;

            vscode.window.showInformationMessage(
                'CertiCode Labs: Starter code opened in editor! Open a workspace folder (File > Open Folder) to save files directly to disk.',
                'Open Folder'
            ).then(selection => {
                if (selection === 'Open Folder') {
                    vscode.commands.executeCommand('vscode.openFolder');
                }
            });
            return;
        }

        // The lab's folder first, then its files inside it
        const rootUri = (await this.labFolder()) ?? workspaceFolders[0].uri;
        if (rootUri.toString() !== workspaceFolders[0].uri.toString()) {
            try {
                await vscode.workspace.fs.createDirectory(rootUri);
            } catch (e) {
                console.error('CertiCode: could not create the lab folder', e);
            }
        }
        let primaryUri: vscode.Uri | null = null;
        const enc = new TextEncoder();
        const sessionId = this._sessionId;
        // Which session wrote each starter file here, so a returning student keeps their work
        // while a new attempt of the lab in the same folder gets its own files
        const owners = this.starterFileOwners(rootUri);
        const fromElsewhere: Array<{ name: string; uri: vscode.Uri; content: string; current: string }> = [];

        for (const file of starterFiles) {
            const fileUri = this.resolveWorkspaceFile(rootUri, file.name);
            if (!fileUri) {
                if (file.name) {
                    vscode.window.showWarningMessage(`CertiCode: Skipped starter file "${file.name}" because it points outside the lab folder.`);
                }
                continue;
            }

            // Cache snapshot for diff engine (cleared when the session changes)
            this._starterFileSnapshots.set(file.name, file.content || '');

            let exists = false;
            try {
                await vscode.workspace.fs.stat(fileUri);
                exists = true;
            } catch {
                exists = false;
            }

            if (!exists) {
                await vscode.workspace.fs.writeFile(fileUri, enc.encode(file.content || ''));
                owners[file.name] = sessionId!;
            } else if (owners[file.name] !== sessionId) {
                const current = new TextDecoder().decode(await vscode.workspace.fs.readFile(fileUri));
                if (current === (file.content || '')) {
                    owners[file.name] = sessionId!;
                } else {
                    fromElsewhere.push({ name: file.name, uri: fileUri, content: file.content || '', current });
                }
            }

            if (file.is_primary) {
                primaryUri = fileUri;
            }
        }

        if (fromElsewhere.length > 0) {
            const names = fromElsewhere.map(f => f.name).join(', ');
            const backupPath = this.workspacePathOf(vscode.Uri.joinPath(rootUri, '.certicode', 'previous'));
            const choice = await this.showModalWarning(
                `This folder already has ${names} from another lab or attempt. Replace ${fromElsewhere.length === 1 ? 'it' : 'them'} with this lab's starter files? The current ${fromElsewhere.length === 1 ? 'copy is' : 'copies are'} saved in ${backupPath} first.`,
                'Replace files',
                'Keep my files'
            );
            if (choice === 'Replace files') {
                const backupRoot = vscode.Uri.joinPath(rootUri, '.certicode', 'previous', String(Date.now()));
                for (const file of fromElsewhere) {
                    const old = await vscode.workspace.fs.readFile(file.uri);
                    const backupUri = this.resolveWorkspaceFile(backupRoot, file.name);
                    if (backupUri) {
                        await vscode.workspace.fs.createDirectory(vscode.Uri.joinPath(backupUri, '..'));
                        await vscode.workspace.fs.writeFile(backupUri, old);
                    }
                    await vscode.workspace.fs.writeFile(file.uri, enc.encode(file.content));
                    owners[file.name] = sessionId!;
                }
            } else {
                if (choice === 'Keep my files') {
                    // The student chose to work on what is there; don't ask again for this session
                    fromElsewhere.forEach(f => { owners[f.name] = sessionId!; });
                }
                // Closing the dialog keeps the files too, so both tell the instructor
                await this.reportKeptFiles(fromElsewhere);
            }
        }
        await this.saveStarterFileOwners(rootUri, owners);
        await this.rememberStarterFilesOnDisk(rootUri, starterFiles);

        await this.applyReadonlyStarterFiles(workspaceFolders[0].uri, rootUri, starterFiles);

        // Fallback to first file if none marked primary
        if (!primaryUri && starterFiles.length > 0) {
            primaryUri = this.resolveWorkspaceFile(rootUri, starterFiles[0].name) ?? null;
        }

        // Auto-open primary starter file
        if (primaryUri) {
            try {
                const doc = await vscode.workspace.openTextDocument(primaryUri);
                await vscode.window.showTextDocument(doc, { preview: false });
            } catch (e) {
                console.error('Failed to open primary document', e);
            }
        }

        this._filesGenerated = true;
        await this.verifyWorkspaceFileIntegrity();
        await this.computeAndSyncDiffs();
    }

    /**
     * Tell the instructor the lab started from files already in the folder, not the starter
     * code. They may be the student's earlier attempt, so a few changed lines are not reported.
     */
    private async reportKeptFiles(kept: Array<{ name: string; content: string; current: string }>) {
        const changedLines = kept.reduce((total, file) => total + this.countChangedLines(file.content, file.current), 0);
        if (changedLines >= EXTERNAL_CHANGE_MIN_LINES) {
            await this.sendTelemetry('starter_files_kept', {
                files: kept.map(file => file.name),
                changed_lines: changedLines
            });
        }
    }

    /**
     * Lines of current that are new or changed compared with original.
     */
    private countChangedLines(original: string, current: string): number {
        const diff = this.calculateLineDiff(original, current);
        return diff.added + diff.modified;
    }

    /**
     * Note each lab file as it stands on disk now. Later changes the editor didn't make
     * are measured from here.
     */
    private async rememberStarterFilesOnDisk(rootUri: vscode.Uri, starterFiles: Array<{ name: string }>) {
        for (const file of starterFiles) {
            const fileUri = this.resolveWorkspaceFile(rootUri, file.name);
            if (!fileUri) { continue; }
            try {
                this._starterDiskTexts.set(file.name, new TextDecoder().decode(await vscode.workspace.fs.readFile(fileUri)));
            } catch {
                this._starterDiskTexts.delete(file.name);
            }
        }
    }

    private scheduleDiskCheck() {
        if (!this._sessionId || (this._starterDiskTexts.size === 0 && this._createdFiles.size === 0)) { return; }
        if (this._diskCheckTimer) {
            clearTimeout(this._diskCheckTimer);
        }
        this._diskCheckTimer = setTimeout(() => {
            this._diskCheckTimer = undefined;
            void this.reportExternalFileChanges();
        }, DISK_CHECK_DELAY_MS);
    }

    /**
     * Report lab files that changed on disk without the editor saving them: replaced in the
     * file explorer, renamed over, or written by another program. No document event says so,
     * because a reload from disk is not a paste and a closed file raises no event at all.
     * Code files that appeared in the lab folder are checked first, and watched from then on.
     */
    private async reportExternalFileChanges() {
        const folder = this._sessionId ? await this.labFolder() : undefined;
        if (!folder) { return; }

        const created = [...this._createdFiles.values()];
        this._createdFiles.clear();
        for (const uri of created) {
            await this.reportAddedFile(folder, uri);
        }

        let anyChanged = false;
        for (const [name, known] of this._starterDiskTexts) {
            const fileUri = this.resolveWorkspaceFile(folder, name);
            if (!fileUri) { continue; }

            let onDisk: string;
            try {
                onDisk = new TextDecoder().decode(await vscode.workspace.fs.readFile(fileUri));
            } catch {
                continue; // Deleted: the integrity check reports that, and it counts once it is back
            }
            if (onDisk === known) { continue; }

            this._starterDiskTexts.set(name, onDisk);
            anyChanged = true;
            const changedLines = this.countChangedLines(known, onDisk);
            if (changedLines >= EXTERNAL_CHANGE_MIN_LINES) {
                await this.sendTelemetry('external_file_change', { file: name, changed_lines: changedLines });
            }
        }

        if (anyChanged) {
            await this.computeAndSyncDiffs();
        }
    }

    /**
     * Report a code file that appeared in the lab folder with code in it: copied in from the
     * file explorer, downloaded, or written by another program. Added files are sent with the
     * lab, so a solution pasted in as a whole file would otherwise raise no flag. A file the
     * editor saved, a file a teammate shares, and a copy of the student's own lab code are
     * not reported. Later outside changes to the file are reported like a starter file's.
     */
    private async reportAddedFile(folder: vscode.Uri, uri: vscode.Uri) {
        const name = relativePathInside(folder.fsPath, uri.fsPath);
        if (name === undefined || !isStudentCodeFile(name) || this._starterDiskTexts.has(name)) { return; }
        if (this._teamSyncHost?.wroteFile(uri)) { return; }

        let onDisk: string;
        try {
            onDisk = new TextDecoder().decode(await vscode.workspace.fs.readFile(uri));
        } catch {
            return; // A folder, or already gone
        }
        // The lab files as saved, and as open with unsaved edits; not this file itself
        const ownCode = [
            ...this._starterDiskTexts.values(),
            ...vscode.workspace.textDocuments
                .filter(doc => doc.uri.toString() !== uri.toString() && relativePathInside(folder.fsPath, doc.fileName) !== undefined)
                .map(doc => doc.getText()),
        ];
        this._starterDiskTexts.set(name, onDisk);

        const lines = onDisk.split(/\r?\n/).filter(line => line.trim() !== '').length;
        const squash = (text: string) => text.replace(/\s+/g, '');
        const copied = squash(onDisk);
        if (lines < EXTERNAL_CHANGE_MIN_LINES || ownCode.some(text => squash(text).includes(copied))) { return; }

        await this.sendTelemetry('external_file_change', { file: name, changed_lines: lines, added: true });
    }

    /**
     * Feature 1: Filename integrity watcher - verify all required starter files exist.
     */
    private async verifyWorkspaceFileIntegrity() {
        if (!this._lastSessionData?.laboratory?.starter_files) { return; }

        const starterFiles: Array<{ name: string; is_readonly?: boolean }> = this._lastSessionData.laboratory.starter_files;
        const rootUri = await this.labFolder();
        if (!rootUri) { return; }

        const missing: string[] = [];

        for (const file of starterFiles) {
            const fileUri = this.resolveWorkspaceFile(rootUri, file.name);
            if (!fileUri) { continue; }
            try {
                await vscode.workspace.fs.stat(fileUri);
            } catch {
                missing.push(file.name);
            }
        }

        this._missingFiles = missing;
        this._view?.webview.postMessage({
            type: 'integrityStatus',
            valid: missing.length === 0,
            missing: missing
        });
    }

    /**
     * Feature 2: Workspace watchers for file integrity and code change diffs
     */
    private setupWorkspaceWatchers() {
        // Registered once for the provider's lifetime; resolveWebviewView can run again when the
        // view is moved or reopened, and re-registering would double-count every keystroke and paste.
        if (this._workspaceDisposables.length > 0) {
            return;
        }

        vscode.workspace.textDocuments.forEach(doc => this.rememberDocumentText(doc));

        this._fileWatcher = vscode.workspace.createFileSystemWatcher('**/*');
        this._workspaceDisposables.push(
            this._fileWatcher,
            this._fileWatcher.onDidCreate(uri => {
                this.verifyWorkspaceFileIntegrity();
                if (this._sessionId) { this._createdFiles.set(uri.toString(), uri); }
                this.scheduleDiskCheck();
            }),
            this._fileWatcher.onDidChange(() => this.scheduleDiskCheck()),
            this._fileWatcher.onDidDelete(() => this.verifyWorkspaceFileIntegrity()),
            vscode.workspace.onDidOpenTextDocument(doc => this.rememberDocumentText(doc)),
            vscode.workspace.onDidCloseTextDocument(doc => this._documentTexts.delete(doc.uri.toString())),
            // Watch document changes for live diff tracking, WPM baseline, and paste anomaly detection
            vscode.workspace.onDidChangeTextDocument(event => this.handleDocumentChange(event)),
            vscode.workspace.onDidChangeTextDocument(event => { void this.guardReadonlyFile(event); }),
            vscode.workspace.onDidSaveTextDocument(doc => {
                const sharedName = this._teamSyncHost?.nameOf(doc.uri);
                if (sharedName) { this._teamSync?.noteSaved(sharedName); }
                if (this._sessionId && this._lastSessionData && this.isStudentDocument(doc)) {
                    this.rememberSavedFile(doc);
                    this.computeAndSyncDiffs();
                }
            }),
            ...this.fileListeners(),
            ...this.transferListeners()
        );
    }

    /** Files the student creates or deletes in the lab folder reach the team when typing together. */
    private fileListeners(): vscode.Disposable[] {
        const workspace = vscode.workspace as any;
        if (typeof workspace.onDidCreateFiles !== 'function' || typeof workspace.onDidDeleteFiles !== 'function') {
            return [];
        }
        return [
            vscode.workspace.onDidCreateFiles(async event => {
                for (const uri of event.files) {
                    const name = this._teamSyncHost?.nameOf(uri);
                    if (!name || !this._teamSync) { continue; }
                    try {
                        this._teamSync.fileCreated(name, new TextDecoder().decode(await vscode.workspace.fs.readFile(uri)));
                    } catch {
                        // A folder, or already gone
                    }
                }
            }),
            ...(typeof workspace.onDidRenameFiles === 'function'
                ? [vscode.workspace.onDidRenameFiles(event => { void this.handleRenamedFiles(event.files); })]
                : []),
            vscode.workspace.onDidDeleteFiles(event => {
                for (const uri of event.files) {
                    const name = this._teamSyncHost?.nameOf(uri);
                    if (name) { this._teamSync?.fileDeleted(name); }
                }
            }),
        ];
    }

    /**
     * The starter file a path on disk belongs to, if any.
     */
    private starterFileNameFor(fileName: string): string | undefined {
        const path = fileName.replace(/\\/g, '/');
        // Once the lab folder is known, only its files count: another lab's folder can hold a
        // file of the same name
        const inLabFolder = this._labFolderUri ? relativePathInside(this._labFolderUri.fsPath, path) : undefined;
        if (this._labFolderUri && inLabFolder === undefined) {
            return undefined;
        }
        const starterFiles: Array<{ name?: unknown }> = this._lastSessionData?.laboratory?.starter_files || [];
        for (const file of starterFiles) {
            if (typeof file.name !== 'string') { continue; }
            const name = file.name.replace(/\\/g, '/').replace(/^\.\//, '');
            const matches = inLabFolder !== undefined
                ? (process.platform === 'win32' ? inLabFolder.toLowerCase() === name.toLowerCase() : inLabFolder === name)
                : path === name || path.endsWith(`/${name}`);
            if (matches) {
                return file.name;
            }
        }
        return undefined;
    }

    /**
     * What the editor just saved is the student's own work, not an outside change. A code file
     * the editor saved into the lab folder is watched from then on, like a starter file.
     */
    private rememberSavedFile(doc: vscode.TextDocument) {
        const name = this.starterFileNameFor(doc.fileName) ?? this.addedFileNameFor(doc.fileName);
        if (name !== undefined) {
            this._starterDiskTexts.set(name, doc.getText());
        }
    }

    /**
     * The name of a code file in the lab folder that is not a starter file, relative to the
     * folder. A lab with no folder of its own uses the workspace, as labFolder does.
     */
    private addedFileNameFor(fileName: string): string | undefined {
        const root = vscode.workspace.workspaceFolders?.[0]?.uri;
        const folder = this._labFolderUri ?? (labIdOf(this._lastSessionData?.laboratory) === undefined ? root : undefined);
        const name = folder ? relativePathInside(folder.fsPath, fileName) : undefined;
        return name !== undefined && isStudentCodeFile(name) ? name : undefined;
    }

    private rememberDocumentText(doc: vscode.TextDocument) {
        if (this.isStudentDocument(doc)) {
            this._documentTexts.set(doc.uri.toString(), doc.getText());
        }
    }

    /**
     * Update a document's remembered text and keep any block the change removed. Returns the
     * text from before the change. Change offsets refer to that text, even for several cursors.
     */
    private trackDocumentText(event: vscode.TextDocumentChangeEvent): string | undefined {
        const document = event.document.uri.toString();
        const textBefore = this._documentTexts.get(document);
        this.rememberDocumentText(event.document);

        if (textBefore === undefined || !this._sessionId || !this.isStudentDocument(event.document)) {
            return textBefore;
        }

        const fromLabFile = this.starterFileNameFor(event.document.fileName) !== undefined;
        for (const change of event.contentChanges) {
            if (change.rangeLength >= MIN_BLOCK_LENGTH) {
                const text = textBefore.slice(change.rangeOffset, change.rangeOffset + change.rangeLength);
                this._removedBlocks.push({ document, text, fromLabFile });
            }
        }
        this._removedBlocks = this._removedBlocks.slice(-MAX_REMOVED_BLOCKS);

        return textBefore;
    }

    /**
     * Whether a paste is the student moving or repeating their own code: it was already in this
     * document, in an open lab file, or in a block cut from either. Other files don't count, so
     * a solution dropped into the folder can't be pasted from. Whitespace is ignored because
     * pasting re-indents.
     */
    private isOwnCode(text: string, doc: vscode.TextDocument, textBefore: string | undefined): boolean {
        const squash = (value: string) => value.replace(/\s+/g, '');
        const needle = squash(text);
        const document = doc.uri.toString();

        const openLabFiles = vscode.workspace.textDocuments
            .filter(other => other.uri.toString() !== document && this.starterFileNameFor(other.fileName) !== undefined)
            .map(other => other.getText());
        const removed = this._removedBlocks
            .filter(block => block.document === document || block.fromLabFile)
            .map(block => block.text);

        return [textBefore ?? '', ...openLabFiles, ...removed].some(source => squash(source).includes(needle));
    }

    private handleDocumentChange(event: vscode.TextDocumentChangeEvent) {
        const textBefore = this.trackDocumentText(event);
        if (event.document.isDirty) { this.documentBecameDirty(event.document); }
        // A teammate's edit arriving through shared typing: not typing, a paste or a change of the student's
        if (this.isTeammateEdit(event)) {
            return;
        }
        if (this._restoringReadonly) {
            return;
        }
        if (!this._sessionId || !this._lastSessionData) { return; }
        // Output panels, logs, settings and files outside the lab are not the student typing.
        if (!this.isStudentDocument(event.document) || event.contentChanges.length === 0) { return; }
        this.recordActivity();

        const isTracked = this.starterFileNameFor(event.document.fileName) !== undefined;

        // Undo/redo re-applies text the student already had; it is neither typing nor a paste.
        const isUndoRedo = event.reason === vscode.TextDocumentChangeReason.Undo
            || event.reason === vscode.TextDocumentChangeReason.Redo;

        // Feature 4: Keystroke velocity & Paste anomaly interceptor
        const insertions = isUndoRedo ? [] : event.contentChanges.filter(change => change.text.length > 0);
        if (insertions.length > 1 && insertions.some(change => change.text.length > 1)) {
            this.handleInsertionsAtCursors(insertions, event.document, textBefore);
        } else {
            insertions.forEach(change => this.handleInsertion(change.text, event.document, textBefore));
        }

        if (isTracked) {
            if (this._diffDebounceTimer) {
                clearTimeout(this._diffDebounceTimer);
            }
            this._diffDebounceTimer = setTimeout(() => {
                this.computeAndSyncDiffs();
            }, 2000);
        }
    }

    /**
     * One inserted text that is not part of a multi-cursor edit. One character is a keystroke.
     * Anything longer may be a paste or a drop, which is flagged once the document turns dirty:
     * a reload from disk never does. A short text that is neither counts as typing. A block
     * that is neither may come from a snippet, a quick fix or a completion, so it only counts
     * toward a large insert.
     */
    private handleInsertion(text: string, document: vscode.TextDocument, textBefore: string | undefined) {
        if (text.length === 1) {
            this.recordKeystroke(1);
            return;
        }
        const isBlock = text.length >= MIN_BLOCK_LENGTH;
        // Short text from the clipboard is a paste too, such as an access code or a URL
        if (!isBlock && text.replace(/\s+/g, '').length < MIN_SHORT_PASTE_CHARS) {
            this.recordKeystroke(text.length);
            return;
        }
        if (this.isExcusedPaste(text.trim(), document, textBefore)) {
            if (!isBlock) { this.recordKeystroke(text.length); }
            return;
        }

        const key = document.uri.toString();
        const file = vscode.workspace.asRelativePath(document.uri);
        const wpm = this._currentWpm;
        this.whenDirty(document, () => {
            void this.pasteSource(key, [text]).then(source => {
                if (source) {
                    this.reportPaste(text, file, wpm, source);
                } else if (isBlock) {
                    this.addToInsertRun(key, file, text, wpm);
                } else {
                    this.recordKeystroke(text.length);
                }
            });
        });
    }

    /**
     * Text inserted at several cursors in one edit. A paste at several cursors gives each cursor
     * a line of what was pasted, or all of it, so no single change matches the clipboard: the
     * changes are checked together first. If together they are not a paste, each is handled on
     * its own, which also catches a paste that brought an import line with it.
     */
    private handleInsertionsAtCursors(changes: readonly vscode.TextDocumentContentChangeEvent[], document: vscode.TextDocument, textBefore: string | undefined) {
        const texts = [...changes].sort((a, b) => (a.rangeOffset ?? 0) - (b.rangeOffset ?? 0)).map(change => change.text);
        const combined = texts.join('\n');
        const handleEach = () => texts.forEach(text => this.handleInsertion(text, document, textBefore));

        if (combined.replace(/\s+/g, '').length < MIN_SHORT_PASTE_CHARS
            || this.isExcusedPaste(combined.trim(), document, textBefore)
            || texts.every(text => this.isExcusedPaste(text.trim(), document, textBefore))) {
            handleEach();
            return;
        }

        const key = document.uri.toString();
        const file = vscode.workspace.asRelativePath(document.uri);
        const wpm = this._currentWpm;
        this.whenDirty(document, () => {
            void this.pasteSource(key, texts).then(source => {
                if (source) {
                    this.reportPaste(combined, file, wpm, source);
                } else {
                    handleEach();
                }
            });
        });
    }

    /** Keep a chat message's text, and who wrote it, for paste suppression rule B. */
    private rememberChatText(chat: any) {
        for (const text of [chat?.message, chat?.code_snippet]) {
            if (text && typeof text === 'string') {
                this._recentChatSnippets.push({ text: text.trim(), userId: chat.user_id });
            }
        }
    }

    /**
     * Whether pasted text needs no flag. Suppression Rule A: it is starter code or the student's
     * own code being moved. Suppression Rule B: it is a teammate's chat message. The student's
     * own messages don't count, or pasting outside code into chat first would excuse it. Short
     * chat text is ignored so a one-word message cannot excuse arbitrary pastes, and a message
     * found inside a paste must be most of it, or one line would excuse the rest.
     */
    private isExcusedPaste(trimmedPaste: string, document: vscode.TextDocument, textBefore: string | undefined): boolean {
        if (this.isStarterText(trimmedPaste) || this.isOwnCode(trimmedPaste, document, textBefore)) {
            return true;
        }
        const me = this._lastSessionData?.current_user?.id;
        return this._recentChatSnippets.some(({ text, userId }) =>
            (me === undefined || me === null || String(userId) !== String(me))
            && text.length >= MIN_CHAT_SNIPPET_LENGTH
            && (text.includes(trimmedPaste)
                || (trimmedPaste.includes(text) && text.length >= trimmedPaste.length * MIN_CHAT_SHARE_OF_PASTE))
        );
    }

    private reportPaste(text: string, file: string, wpm: number, source: 'paste' | 'drop') {
        void this.sendTelemetry('paste_anomaly', {
            pasted_length: text.length,
            snippet: text.slice(0, MAX_PASTE_SNIPPET_LENGTH),
            file,
            wpm,
            source
        });
    }

    /**
     * Hear about pastes and drops before the editor applies them. A drop of text from a browser
     * or another app never touches the clipboard, and the clipboard can't be read in every
     * setup. Neither listener changes what is inserted: both return no edit of their own, so
     * the editor pastes or drops as usual. A VS Code version without one of them, such as the
     * paste listener before 1.97, leaves the clipboard check to work alone.
     */
    private transferListeners(): vscode.Disposable[] {
        const languages = (vscode as any).languages;
        const selector = [{ scheme: 'file' }, { scheme: 'untitled' }];
        const listeners: vscode.Disposable[] = [];
        // A version that refuses a listener must not stop the other watchers from starting
        const register = (method: string, provider: object, metadata: object) => {
            if (typeof languages?.[method] !== 'function') { return; }
            try {
                listeners.push(languages[method](selector, provider, metadata));
            } catch (err) {
                console.warn(`Certicode: ${method} failed`, err);
            }
        };
        register('registerDocumentDropEditProvider', {
            provideDocumentDropEdits: async (document: vscode.TextDocument, _position: unknown, dataTransfer: vscode.DataTransfer) => {
                await this.noteTransfer(document, dataTransfer, 'drop');
                return undefined;
            },
        }, { dropMimeTypes: ['text/plain'] });
        register('registerDocumentPasteEditProvider', {
            provideDocumentPasteEdits: async (document: vscode.TextDocument, _ranges: unknown, dataTransfer: vscode.DataTransfer) => {
                await this.noteTransfer(document, dataTransfer, 'paste');
                return undefined;
            },
        }, { providedPasteEditKinds: [], pasteMimeTypes: ['text/plain'] });
        return listeners;
    }

    /** Remember the text of a paste or drop into the student's code, for the change that follows. */
    private async noteTransfer(document: vscode.TextDocument, dataTransfer: vscode.DataTransfer, source: 'paste' | 'drop') {
        if (!this._sessionId || !this.isStudentDocument(document)) { return; }
        let text: string | undefined;
        try {
            text = await dataTransfer.get('text/plain')?.asString();
        } catch {
            return;
        }
        if (!text) { return; }

        const now = Date.now();
        this._pendingTransfers = this._pendingTransfers.filter(transfer => transfer.until > now);
        this._pendingTransfers.push({ document: document.uri.toString(), text, source, until: now + TRANSFER_MATCH_MS });
    }

    /**
     * Run a callback once a document has unsaved changes. The first edit of a saved document can
     * arrive before VS Code marks it dirty, so `isDirty` can't be read from the edit itself. A
     * reload from disk never makes the document dirty: its callback is dropped.
     */
    private whenDirty(document: vscode.TextDocument, callback: () => void) {
        if (document.isDirty) {
            callback();
            return;
        }

        const key = document.uri.toString();
        const waiting = this._awaitingDirty.get(key) ?? new Set<() => void>();
        this._awaitingDirty.set(key, waiting.add(callback));
        setTimeout(() => waiting.delete(callback), DIRTY_WAIT_MS);
    }

    private documentBecameDirty(document: vscode.TextDocument) {
        const key = document.uri.toString();
        const waiting = this._awaitingDirty.get(key);
        this._awaitingDirty.delete(key);
        waiting?.forEach(callback => callback());
    }

    /**
     * Add a block that was neither typed nor pasted to the current insert. The insert ends after
     * a short gap, so an answer written in parts is reported once, with all of its text.
     */
    private addToInsertRun(document: string, file: string, text: string, wpm: number) {
        if (this._insertRun && this._insertRun.document !== document) {
            void this.reportInsertRun();
        }
        if (this._insertRun) {
            this._insertRun.text += text;
        } else {
            this._insertRun = { document, file, text, wpm };
        }

        if (this._insertRunTimer) {
            clearTimeout(this._insertRunTimer);
        }
        this._insertRunTimer = setTimeout(() => { void this.reportInsertRun(); }, INSERT_RUN_GAP_MS);
    }

    /**
     * End the current insert and report it if it is large. The editor doesn't say what made a
     * change, so this reports the size and text and leaves the conclusion to the instructor.
     */
    private async reportInsertRun() {
        if (this._insertRunTimer) { clearTimeout(this._insertRunTimer); this._insertRunTimer = undefined; }
        const run = this._insertRun;
        this._insertRun = undefined;

        if (!run || !this._sessionId || run.text.replace(/\s+/g, '').length < LARGE_INSERT_MIN_CHARS) { return; }

        await this.sendTelemetry('large_insert', {
            inserted_length: run.text.length,
            snippet: run.text.slice(0, MAX_PASTE_SNIPPET_LENGTH),
            file: run.file,
            wpm: run.wpm
        });
    }

    /**
     * Whether text comes from this lab's starter files. Line endings are ignored: the server
     * sends LF, but a Windows editor reports the same text with CRLF. The session's own file
     * list is checked too, because no snapshot exists when there is no workspace folder.
     */
    private isStarterText(text: string): boolean {
        const unifyEol = (value: string) => value.replace(/\r\n?/g, '\n');
        const needle = unifyEol(text);
        const sessionFiles: Array<{ content?: unknown }> = this._lastSessionData?.laboratory?.starter_files || [];
        const starters = [
            ...this._starterFileSnapshots.values(),
            ...sessionFiles.map(file => (typeof file.content === 'string' ? file.content : '')),
        ];
        return starters.some(content => unifyEol(content).includes(needle));
    }

    /**
     * How inserted text got here, if it was pasted or dropped: a paste or drop the editor
     * announced for this document, else the clipboard. Whitespace is ignored, because pasting
     * re-indents. Text at several cursors matches when the cursors together hold what was
     * pasted, or each holds all of it.
     */
    private async pasteSource(document: string, inserted: string[]): Promise<'paste' | 'drop' | undefined> {
        const squash = (text: string) => text.replace(/\s+/g, '');
        const pieces = inserted.map(squash);
        const whole = pieces.join('');
        if (whole.length === 0) { return undefined; }
        const matches = (transferred: string) => {
            const text = squash(transferred);
            return text === whole || pieces.every(piece => piece === text);
        };

        const now = Date.now();
        const announced = this._pendingTransfers.findIndex(transfer =>
            transfer.document === document && transfer.until > now && matches(transfer.text));
        if (announced >= 0) {
            return this._pendingTransfers.splice(announced, 1)[0].source;
        }

        try {
            return matches(await vscode.env.clipboard.readText()) ? 'paste' : undefined;
        } catch {
            return undefined;
        }
    }

    /**
     * Feature 5: OS-Level Focus Loss Sensor
     */
    private setupFocusTracking() {
        if (this._windowStateListener) {
            this._windowStateListener.dispose();
        }

        this._windowStateListener = vscode.window.onDidChangeWindowState((state) => {
            if (!this._sessionId) { return; }
            if (!state.focused) {
                // Our own modal dialog took focus (a native window on Windows): the student never left
                if (this._openModalDialogs > 0 || Date.now() - this._lastModalClosedAt < MODAL_FOCUS_GRACE_MS) {
                    return;
                }
                // OS Focus lost (switched away from VS Code)
                this.sendTelemetry('focus_lost', {
                    timestamp: new Date().toISOString()
                });
            }
        });
    }

    /**
     * A modal warning dialog that is not counted as a focus loss. On Windows VS Code shows a
     * modal dialog as a native OS window, so the editor window loses OS focus while it is open.
     */
    private async showModalWarning(message: string, ...items: string[]): Promise<string | undefined> {
        this._openModalDialogs++;
        try {
            return await vscode.window.showWarningMessage(message, { modal: true }, ...items);
        } finally {
            this._openModalDialogs--;
            this._lastModalClosedAt = Date.now();
        }
    }

    /**
     * Feature 4 & 11: Record typing keystrokes and calculate overall session average WPM.
     * Idle time is not excluded from WPM calculation — overall pace is maintained across whole session.
     */
    private recordKeystroke(charsCount: number = 1) {
        this.recordActivity();
        const now = Date.now();
        this._totalKeystrokes += charsCount;

        // Overall session average: (totalKeystrokes / 5) / totalElapsedMinutes
        // Idle time is NOT excluded, giving a true picture of pace across the whole session
        const elapsedMinutes = Math.max((now - this._sessionStartTime) / 60000, 1 / 6);
        const words = this._totalKeystrokes / 5;
        this._currentWpm = Math.round(words / elapsedMinutes);

        // Debounced telemetry sync to backend
        if (!this._wpmSyncTimer) {
            this._wpmSyncTimer = setTimeout(() => {
                this._wpmSyncTimer = undefined;
                this.sendTelemetry('wpm_update', {
                    wpm: this._currentWpm,
                    keystroke_count: this._totalKeystrokes
                });
            }, 10000);
        }
    }

    /**
     * Feature 11: Record user activity to reset idle timer.
     * Activity that resets the timer: keystrokes, cursor movement/scrolling, file switching, running code, submitting, or sending a team chat message.
     */
    private recordActivity() {
        this._lastActivityTime = Date.now();
        this._lastIdleAlertMinutes = 0;
    }

    /**
     * Feature 11: Setup activity event listeners across editor and workspace.
     */
    private setupActivityListeners() {
        this.disposeActivityListeners();

        // 1. Cursor movement / selection changes
        this._cursorListener = vscode.window.onDidChangeTextEditorSelection(e => {
            if (this._sessionId && this.isStudentDocument(e.textEditor.document)) {
                this.recordActivity();
            }
        });

        // 2. Visible ranges / scrolling
        this._scrollListener = vscode.window.onDidChangeTextEditorVisibleRanges(e => {
            if (this._sessionId && this.isStudentDocument(e.textEditor.document)) {
                this.recordActivity();
            }
        });

        // 3. File switching (active text editor changed)
        this._activeEditorListener = vscode.window.onDidChangeActiveTextEditor(editor => {
            if (this._sessionId && editor && this.isStudentDocument(editor.document)) {
                this.recordActivity();
            }
        });

        // 4. Running code via tasks
        if (vscode.tasks && typeof vscode.tasks.onDidStartTask === 'function') {
            this._taskListener = vscode.tasks.onDidStartTask(() => {
                if (this._sessionId) {
                    this.recordActivity();
                }
            });
        }

        // 5. Terminal opened / executed
        this._terminalListener = vscode.window.onDidOpenTerminal(() => {
            if (this._sessionId) {
                this.recordActivity();
            }
        });
    }

    private disposeActivityListeners() {
        if (this._cursorListener) { this._cursorListener.dispose(); this._cursorListener = undefined; }
        if (this._scrollListener) { this._scrollListener.dispose(); this._scrollListener = undefined; }
        if (this._activeEditorListener) { this._activeEditorListener.dispose(); this._activeEditorListener = undefined; }
        if (this._taskListener) { this._taskListener.dispose(); this._taskListener = undefined; }
        if (this._terminalListener) { this._terminalListener.dispose(); this._terminalListener = undefined; }
    }

    /**
     * Feature 11: Periodic check for continuous idle inactivity.
     * Fires at 10 minutes of continuous inactivity, then recurs every additional 10 minutes (20, 30, ...).
     * Idle time is not excluded from WPM calculation — overall session average decays naturally.
     */
    private checkIdleState() {
        if (!this._sessionId) { return; }
        const now = Date.now();
        const idleMs = now - this._lastActivityTime;
        const idleMinutes = Math.floor(idleMs / 60000);

        // Update overall session average WPM (idle time not excluded)
        const totalMinutes = Math.max((now - this._sessionStartTime) / 60000, 1 / 6);
        const words = this._totalKeystrokes / 5;
        this._currentWpm = Math.round(words / totalMinutes);

        // Continuous inactivity threshold: 10 minutes, recurring every 10 min
        if (idleMinutes >= 10) {
            const idleBucket = Math.floor(idleMinutes / 10) * 10;
            if (idleBucket > this._lastIdleAlertMinutes) {
                this._lastIdleAlertMinutes = idleBucket;
                this.sendTelemetry('idle_timeout', {
                    idle_minutes: idleBucket,
                    timestamp: new Date().toISOString()
                });
                this._view?.webview.postMessage({
                    type: 'idleAlert',
                    idleMinutes: idleBucket
                });
            }
        }
    }

    /**
     * Helper to dispatch telemetry logs & anomalies to backend
     */
    private async sendTelemetry(eventType: string, payload: any) {
        if (!this._sessionId) { return; }
        try {
            const prefix = API_PREFIX;
            const result = await this.makeRequest('POST', `${prefix}/sessions/${this._sessionId}/telemetry`, {
                event_type: eventType,
                payload: payload
            });
            // A flag this event raised may have given a warning: say so now, not at the next sync
            if (result?.status === 200) {
                try {
                    const data = JSON.parse(result.body);
                    this.showAnomalyWarning(data.anomaly_warnings);
                    void this.applyPauseState(data.anomaly_warnings);
                    if (data.anomaly_warnings?.stopped === true) {
                        this.syncSessionState();
                    }
                } catch { /* an unreadable reply changes nothing */ }
            }
        } catch (e) {
            console.error('Failed to send telemetry', e);
        }
    }

    /**
     * Feature 5: Fetch live session leaderboard
     */
    private async fetchLeaderboard() {
        if (!this._sessionId) { return; }
        try {
            const prefix = API_PREFIX;
            const res = await this.makeRequest('GET', `${prefix}/sessions/${this._sessionId}/leaderboard`);
            if (!this._sessionId) { return; }
            if (res.status === 200) {
                const data = JSON.parse(res.body);
                this._view?.webview.postMessage({
                    type: 'leaderboardData',
                    leaderboard: data.leaderboard || [],
                    availability_mode: data.availability_mode || 'open',
                    shared_time_remaining_formatted: data.shared_time_remaining_formatted,
                    live_status: data.live_status
                });
            }
        } catch (e) {
            console.error('Failed to fetch leaderboard', e);
        }
    }

    /**
     * Feature 2: Compute line diffs and sync with backend
     */
    private async computeAndSyncDiffs() {
        if (!this._sessionId || !this._lastSessionData) { return; }

        const folder = await this.labFolder();
        if (!folder) { return; }

        const starterFiles = this._lastSessionData.laboratory?.starter_files || [];
        let totalAdded = 0;
        let totalDeleted = 0;
        let totalModified = 0;
        const filesSummary: Array<{ name: string; added: number; deleted: number; modified: number }> = [];

        // Typing together, a file holds every teammate's lines: count only the ones this student
        // wrote. Until the shared files are ready (or when they couldn't be reached), the files may
        // hold teammates' lines with nothing to tell them apart, so nothing is posted.
        if (this._lastSessionData?.team_sync?.enabled && this._lastSessionData?.status === 'in_progress' && !this._teamSyncReady) {
            return;
        }
        const shared = this._teamSync ? new Map(this._teamSync.lineStats().map(stats => [stats.name, stats])) : undefined;
        if (this._teamSync) {
            totalDeleted += this._teamSync.linesDeletedElsewhere();
            void this.rememberTeamSyncClients();
        }
        for (const [name, own] of shared ?? []) {
            totalAdded += own.added;
            totalDeleted += own.deleted;
            totalModified += own.modified;
            filesSummary.push({ name, added: own.added, deleted: own.deleted, modified: own.modified });
        }

        for (const sfile of starterFiles) {
            if (shared?.has(sfile.name)) { continue; }
            const initialContent = this._starterFileSnapshots.get(sfile.name) ?? (sfile.content || '');
            const fileUri = this.resolveWorkspaceFile(folder, sfile.name);
            if (!fileUri) { continue; }

            let currentContent = '';
            try {
                currentContent = await this.readWorkspaceText(fileUri);
            } catch {
                continue;
            }

            const diff = this.calculateLineDiff(initialContent, currentContent);
            totalAdded += diff.added;
            totalDeleted += diff.deleted;
            totalModified += diff.modified;

            filesSummary.push({
                name: sfile.name,
                added: diff.added,
                deleted: diff.deleted,
                modified: diff.modified
            });
        }

        this._lastDiffStats = {
            lines_added: totalAdded,
            lines_deleted: totalDeleted,
            lines_modified: totalModified,
            files: filesSummary
        };

        // Notify Webview with live diffs
        this._view?.webview.postMessage({
            type: 'diffUpdate',
            diffStats: this._lastDiffStats
        });

        // Transmit diff payload to backend
        try {
            const prefix = API_PREFIX;
            await this.makeRequest('POST', `${prefix}/sessions/${this._sessionId}/diff`, {
                lines_added: totalAdded,
                lines_deleted: totalDeleted,
                lines_modified: totalModified,
                files: filesSummary
            });
        } catch (e) {
            console.error('Failed to sync diff to backend', e);
        }
    }

    /**
     * Calculate line additions, deletions, and modifications relative to snapshot.
     */
    private calculateLineDiff(initial: string, current: string): { added: number; deleted: number; modified: number } {
        const initialLines = initial.split(/\r?\n/);
        const currentLines = current.split(/\r?\n/);

        const initialSet = new Set(initialLines.map(l => l.trim()));
        const currentSet = new Set(currentLines.map(l => l.trim()));

        let rawAdded = 0;
        for (const line of currentLines) {
            if (line.trim().length > 0 && !initialSet.has(line.trim())) {
                rawAdded++;
            }
        }

        let rawDeleted = 0;
        for (const line of initialLines) {
            if (line.trim().length > 0 && !currentSet.has(line.trim())) {
                rawDeleted++;
            }
        }

        const modified = Math.min(rawAdded, rawDeleted);
        return {
            added: Math.max(0, rawAdded - modified),
            deleted: Math.max(0, rawDeleted - modified),
            modified: modified
        };
    }

    /**
     * Feature 3: Fetch ephemeral chat messages
     */
    private async fetchChatMessages() {
        if (!this._sessionId || !this.isGroupLab()) { return; }
        try {
            const prefix = API_PREFIX;
            const res = await this.makeRequest('GET', `${prefix}/sessions/${this._sessionId}/chat`);
            if (!this._sessionId) { return; }
            if (res.status === 200) {
                const data = JSON.parse(res.body);
                const chats = data.chats || [];
                
                // Cache recent chat snippets for paste suppression rule B
                this._recentChatSnippets = [];
                for (const c of chats) {
                    this.rememberChatText(c);
                }

                // Unread = messages that arrived since the chat tab was last open, not the total.
                this._lastChatCount = chats.length;
                if (this._isChatTabActive) {
                    this._seenChatCount = chats.length;
                }
                this._unreadChatCount = Math.max(0, chats.length - this._seenChatCount);

                this._view?.webview.postMessage({
                    type: 'chatUpdate',
                    chats: chats,
                    unreadCount: this._unreadChatCount
                });
            }
        } catch (e) {
            console.error('Failed to fetch chat messages', e);
        }
    }

    /**
     * Feature 3: Send ephemeral chat message
     */
    private async handleSendChat(message: string, codeSnippet?: string) {
        if (!this._sessionId) { return; }
        this.recordActivity();
        try {
            const prefix = API_PREFIX;
            const res = await this.makeRequest('POST', `${prefix}/sessions/${this._sessionId}/chat`, {
                message,
                code_snippet: codeSnippet || null
            });
            if (res.status === 200) {
                await this.fetchChatMessages();
            }
        } catch (err: any) {
            vscode.window.showErrorMessage(`Send Chat Error: ${err.message}`);
        }
    }

    /**
     * Gather the files to evaluate for Check Progress and Submit. Lab starter files are read
     * from their open editors when open, so unsaved edits are what gets graded. Code files the
     * student added during the attempt go along too. They stay out of fileUris, so a compiler
     * error in an unused scratch file can't fail the automatic syntax check.
     */
    private async collectSubmissionFiles(): Promise<{
        primaryCode: string;
        primaryFileName: string;
        filesPayload: Array<{ name: string; content: string; is_primary: boolean }>;
        fileUris: vscode.Uri[];
    }> {
        const workspaceFolders = vscode.workspace.workspaceFolders;
        const labFolder = await this.labFolder();
        let primaryCode = '';
        let primaryFileName = '';
        const filesPayload: Array<{ name: string; content: string; is_primary: boolean }> = [];
        const fileUris: vscode.Uri[] = [];

        if (labFolder) {
            const starterFiles = this._lastSessionData?.laboratory?.starter_files || [];
            for (const sfile of starterFiles) {
                const fileUri = this.resolveWorkspaceFile(labFolder, sfile.name);
                if (!fileUri) { continue; }
                try {
                    const content = await this.readWorkspaceText(fileUri);
                    filesPayload.push({ name: sfile.name, content, is_primary: !!sfile.is_primary });
                    fileUris.push(fileUri);
                    if (sfile.is_primary || !primaryCode) {
                        primaryCode = content;
                        primaryFileName = sfile.name;
                    }
                } catch {}
            }
        }

        const isNonCodeDoc = (name: string): boolean => {
            return /\.(md|txt|json|env|log|lock|ya?ml)$/i.test(name) || name.includes('.git');
        };

        // Fallback to the active editor only if it is the student's own code file
        if (!primaryCode) {
            const activeEditor = vscode.window.activeTextEditor;
            if (activeEditor && this.isStudentDocument(activeEditor.document) && !isNonCodeDoc(activeEditor.document.fileName)) {
                primaryCode = activeEditor.document.getText();
                primaryFileName = vscode.workspace.asRelativePath(activeEditor.document.uri);
                filesPayload.push({ name: primaryFileName, content: primaryCode, is_primary: true });
                fileUris.push(activeEditor.document.uri);
            }
        }

        // Finally, search the workspace for source files
        if (!primaryCode && workspaceFolders && workspaceFolders.length > 0) {
            try {
                const codeFiles = await vscode.workspace.findFiles(
                    '**/*.{c,cpp,h,java,py,js,ts,go,rs,cs,php}',
                    '**/{node_modules,vendor,.git,build,out,dist}/**',
                    10
                );
                for (const uri of codeFiles) {
                    const content = await this.readWorkspaceText(uri);
                    const relPath = vscode.workspace.asRelativePath(uri);
                    filesPayload.push({ name: relPath, content, is_primary: !primaryCode });
                    fileUris.push(uri);
                    if (!primaryCode) {
                        primaryCode = content;
                        primaryFileName = relPath;
                    }
                }
            } catch {}
        }

        if (labFolder) {
            await this.addStudentFiles(labFolder, filesPayload);
        }

        return { primaryCode, primaryFileName, filesPayload, fileUris };
    }

    /**
     * Add code files in the lab folder created or changed since the attempt started, newest first. Older files are
     * left out: the folder can hold another lab's work or the student's own projects. Creation
     * time counts too, because a file copied in keeps its old modified time. Files that would
     * take the submission past the server's limits are skipped, so they can't block a submit.
     */
    private async addStudentFiles(
        folder: vscode.Uri,
        filesPayload: Array<{ name: string; content: string; is_primary: boolean }>
    ): Promise<void> {
        const since = (this._attemptStartLocalMs || this._sessionStartTime) - ATTEMPT_START_SLACK_MS;
        const alreadySent = new Set(filesPayload.map(f => f.name.replace(/\\/g, '/').replace(/^\.\//, '')));

        try {
            const found = await vscode.workspace.findFiles(
                new vscode.RelativePattern(folder, STUDENT_FILE_GLOB),
                STUDENT_FILE_EXCLUDE,
                MAX_STUDENT_FILES_SCANNED
            );

            const changed: Array<{ uri: vscode.Uri; name: string; time: number }> = [];
            for (const uri of found) {
                // Named like the starter files: relative to the lab folder
                const name = relativePathInside(folder.fsPath, uri.fsPath);
                if (name === undefined || alreadySent.has(name)) { continue; }
                try {
                    const stat = await vscode.workspace.fs.stat(uri);
                    const time = Math.max(stat.ctime, stat.mtime);
                    if (time >= since) {
                        changed.push({ uri, name, time });
                    }
                } catch {}
            }
            changed.sort((a, b) => b.time - a.time);

            let totalChars = 0;
            for (const file of changed) {
                if (filesPayload.length >= MAX_SUBMISSION_FILES) { break; }
                try {
                    const content = await this.readWorkspaceText(file.uri);
                    if (content.length > MAX_SUBMISSION_FILE_CHARS || totalChars + content.length > MAX_STUDENT_FILES_CHARS) {
                        continue;
                    }
                    filesPayload.push({ name: file.name, content, is_primary: false });
                    totalChars += content.length;
                } catch {}
            }
        } catch {}
    }

    private detectSubmissionLanguage(primaryFileName: string): string {
        if (primaryFileName) {
            return this.detectLanguage(primaryFileName);
        }
        const firstStarter = this._lastSessionData?.laboratory?.starter_files?.[0]?.name;
        return firstStarter ? this.detectLanguage(firstStarter) : 'c';
    }

    /**
     * Compiler/language-server errors for the submitted files only. Errors in other documents
     * (settings, other projects) must not count against the student's submission.
     */
    private collectDiagnostics(fileUris: vscode.Uri[]): Array<{ file: string; line: number; message: string; source: string }> {
        const collected: Array<{ file: string; line: number; message: string; source: string }> = [];
        for (const uri of fileUris) {
            for (const d of vscode.languages.getDiagnostics(uri)) {
                if (d.severity === vscode.DiagnosticSeverity.Error) {
                    collected.push({
                        file: vscode.workspace.asRelativePath(uri),
                        line: d.range.start.line + 1,
                        message: d.message,
                        source: d.source || 'compiler'
                    });
                }
            }
        }
        return collected;
    }

    /**
     * Run one grading request at a time. Grading can take a minute, and a second click used to
     * start another full grading run on the server.
     */
    private async runGrading(grade: () => Promise<void>) {
        if (this._gradingInFlight) {
            vscode.window.showInformationMessage('Your code is still being graded. The result will appear here when it is ready.');
            return;
        }
        this._gradingInFlight = true;
        try {
            await grade();
        } finally {
            this._gradingInFlight = false;
        }
    }

    /**
     * The server's explanation for a failed request: its message, else its error code.
     */
    private failureReason(body: string, fallback: string): string {
        try {
            const data = JSON.parse(body);
            return data.message || data.error || fallback;
        } catch {
            return fallback;
        }
    }

    private async handleCheckProgress() {
        return this.runGrading(() => this.checkProgress());
    }

    private async checkProgress() {
        if (!this._sessionId) {
            vscode.window.showErrorMessage('No active CertiCode lab session.');
            return;
        }
        this.recordActivity();

        const { primaryCode, primaryFileName, filesPayload, fileUris } = await this.collectSubmissionFiles();

        if (!primaryCode && filesPayload.length === 0) {
            vscode.window.showErrorMessage('No code files found in workspace. Please open or create your solution file (e.g. main.c, Solution.java) to check progress.');
            this._view?.webview.postMessage({
                type: 'checkResult',
                data: {
                    status: 'empty',
                    completed_tasks: [],
                    performance_score: 0,
                    evaluation: {
                        tasks: (this._lastSessionData?.laboratory?.tasks_definition || []).map((t: any) => ({
                            id: t.id,
                            completed: false,
                            feedback: 'No solution code file detected in workspace.'
                        })),
                        correctness_score: 0,
                        overall_feedback: 'No solution code detected in workspace. Create your code file and check progress again.',
                        code_quality_feedback: 'Workspace has no code to evaluate.'
                    }
                }
            });
            return;
        }

        const detectedLang = this.detectSubmissionLanguage(primaryFileName);
        const collectedDiagnostics = this.collectDiagnostics(fileUris);

        this._view?.webview.postMessage({ type: 'status', message: 'Analyzing code with AI evaluator...' });

        try {
            const prefix = API_PREFIX;
            const result = await this.makeRequest('POST', `${prefix}/sessions/${this._sessionId}/check-progress`, {
                code: primaryCode,
                files: filesPayload,
                language: detectedLang,
                diagnostics: collectedDiagnostics
            }, GRADING_TIMEOUT_MS);

            if (result.status === 200) {
                this._isReconnecting = false;
                const responseData = JSON.parse(result.body);
                vscode.window.showInformationMessage('Check Progress: AI evaluation completed.');
                this._view?.webview.postMessage({
                    type: 'checkResult',
                    data: responseData
                });
                this.syncSessionState();
            } else {
                const reason = this.failureReason(result.body, 'Check progress failed.');
                vscode.window.showErrorMessage(`Check Progress Failed: ${reason}`);
                this._view?.webview.postMessage({ type: 'error', message: reason });
                if (result.status === 409) {
                    this.syncSessionState();
                }
            }
        } catch (err: any) {
            vscode.window.showErrorMessage(`Check Progress Connection Error: ${err.message}`);
            this._view?.webview.postMessage({ type: 'error', message: `Connection Error: ${err.message}` });
        }
    }

    /**
     * Start shared typing when the server says it is on for this team attempt, and stop it when
     * the attempt ends, the team changes or the server turns it off.
     */
    private async updateTeamSync(data: any): Promise<void> {
        const sessionId = this._sessionId;
        // The rotation goes up when the team's channel and key were replaced (someone left)
        const wanted = sessionId && data?.team_sync?.enabled === true && data?.status === 'in_progress' && data?.team?.id
            ? `${sessionId}:${data.team.id}:${Number(data.team_sync.rotation) || 0}`
            : undefined;
        if (wanted && wanted === this._teamSyncKey) {
            return;
        }

        this.stopTeamSync();
        if (!wanted) {
            if (data?.is_group_lab && data?.status === 'in_progress') {
                this.postTeamSyncState('off', data?.team ? 'your instructor has not set it up' : 'you are not in a team');
            }
            return;
        }

        // Each start is its own: one that is overtaken (stopped, or started again) while it
        // waits never installs itself, so two can't end up running
        const generation = ++this._teamSyncGeneration;
        this._teamSyncKey = wanted;
        this.postTeamSyncState('connecting');
        const stillWanted = () => this._teamSyncGeneration === generation && this._teamSyncKey === wanted;
        let built: { sync: WorkspaceSync; host: VscodeSyncHost } | undefined;

        try {
            const result = await this.makeRequest('GET', `${API_PREFIX}/sessions/${sessionId}/team-doc`);
            const config = result.status === 200 ? JSON.parse(result.body) : null;
            if (!stillWanted()) { return; }
            if (!config?.enabled) {
                this.stopTeamSync('off', 'the server turned it off for this attempt');
                return;
            }

            // Teammates share the files inside their own lab folders, under the same names
            const root = await this.labFolder();
            if (!stillWanted()) { return; }
            if (!root) {
                this.stopTeamSync('off', 'open a folder in VS Code');
                return;
            }

            built = this.buildTeamSync(config, sessionId as number, root, stillWanted);
            const backupFolder = this.workspacePathOf(vscode.Uri.joinPath(root, '.certicode', 'before-shared-typing'));
            built.sync.onBackup(name => {
                void vscode.window.showInformationMessage(`CertiCode: your team's ${name} replaced your own copy. Yours is saved in ${backupFolder}/${name}.`);
            });
            built.sync.onUndoOthers(name => this.warnUndoOthers(name));

            // Installed before starting, so the edits that open the files are known as setup, not typing
            this._teamSync = built.sync;
            this._teamSyncHost = built.host;
            const starter = (data.laboratory?.starter_files || [])
                .filter((file: any) => !file.is_readonly && isShareableName(file.name))
                .map((file: any) => ({ name: file.name, content: file.content || '' }));
            await built.sync.start(starter);
            if (!stillWanted()) {
                if (this._teamSync === built.sync) { this.stopTeamSync(); } else { built.sync.stop(); }
                return;
            }
            this._teamSyncReady = true;
            await this.rememberTeamSyncClients();
        } catch (err: any) {
            if (stillWanted()) {
                this.stopTeamSync('off', `couldn't reach your team (${err?.message || 'unknown error'})`);
            } else if (built && this._teamSync !== built.sync) {
                built.sync.stop();
            }
        }
    }

    /** The shared typing for one team attempt: its channel, its document and the lab folder. */
    private buildTeamSync(config: any, sessionId: number, root: vscode.Uri, stillWanted: () => boolean): { sync: WorkspaceSync; host: VscodeSyncHost } {
        const transport = new SupabaseTransport(config.supabase_url, config.publishable_key, config.topic, (globalThis as any).WebSocket ?? WebSocketPolyfill);
        transport.onStatus(status => {
            if (stillWanted()) { this.postTeamSyncState(status === 'open' ? 'on' : 'connecting'); }
        });
        const doc = new TeamDoc({
            key: Buffer.from(String(config.key), 'base64'),
            transport,
            store: this.teamDocStore(sessionId),
            minSendIntervalMs: Number(config.min_send_interval_ms) || 400,
            ownClientIds: this._globalState.get<number[]>(this.teamSyncClientsKey(sessionId), []),
        });
        const host = new VscodeSyncHost(root);
        return { sync: new WorkspaceSync(host, doc), host };
    }

    /** Stop shared typing. Teammates' edits stop arriving, so nothing is mistaken for the student's typing. */
    private stopTeamSync(state?: 'off', reason?: string): void {
        const sync = this._teamSync;
        const host = this._teamSyncHost;
        this._teamSyncGeneration++;
        this._teamSync = undefined;
        this._teamSyncHost = undefined;
        this._teamSyncKey = undefined;
        this._teamSyncReady = false;

        // A teammate's edit already on its way to the editor still lands after this: when it
        // does, it must not count as the student's typing
        const inFlight = sync?.stop();
        if (host && inFlight && inFlight.size > 0) {
            this._stoppedTeamSync = { host, inFlight, until: Date.now() + 5000 };
        }

        if (state) {
            this.postTeamSyncState(state, reason);
        } else if (sync) {
            this._teamSyncState = undefined;
            this._view?.webview.postMessage({ type: 'teamSync', state: 'hidden' });
        }
    }

    /** Whether a change event is a teammate's edit (or the setup of a shared file), routed through shared typing. */
    private isTeammateEdit(event: vscode.TextDocumentChangeEvent): boolean {
        if (event.contentChanges.length === 0) {
            return false;
        }

        if (!this._teamSync) {
            // Shared typing just stopped: the edit it had on its way lands now
            const stopped = this._stoppedTeamSync;
            const name = stopped && Date.now() < stopped.until ? stopped.host.nameOf(event.document.uri) : undefined;
            if (stopped && name && stopped.inFlight.get(name) === event.document.getText()) {
                stopped.inFlight.delete(name);
                return true;
            }
            return false;
        }

        const name = this._teamSyncHost?.nameOf(event.document.uri);
        if (!name) {
            return false;
        }
        const undoRedo = event.reason === vscode.TextDocumentChangeReason.Undo || event.reason === vscode.TextDocumentChangeReason.Redo;
        return this._teamSync.handleChange(name, event.contentChanges.map(change => ({
            offset: change.rangeOffset,
            length: change.rangeLength,
            text: change.text,
        })), undoRedo);
    }

    /** VS Code's Undo also takes back teammates' edits that landed in the editor: say so, and how to put it back. */
    private warnUndoOthers(name: string): void {
        if (Date.now() - this._lastUndoWarning < 30000) {
            return;
        }
        this._lastUndoWarning = Date.now();
        void vscode.window.showWarningMessage(`CertiCode: that undo also removed a teammate's edit in ${name}, for the whole team. Press Ctrl+Y (Cmd+Shift+Z on a Mac) to bring it back.`);
    }

    /** The student renamed files in the lab folder: the team gets them under the new names. */
    private async handleRenamedFiles(files: readonly { oldUri: vscode.Uri; newUri: vscode.Uri }[]): Promise<void> {
        for (const { oldUri, newUri } of files) {
            await this.rememberRenamedFile(newUri);
            const host = this._teamSyncHost;
            const sync = this._teamSync;
            const oldName = host?.nameOf(oldUri);
            const newName = host?.nameOf(newUri);
            if (!sync || !oldName || !newName) { continue; }
            try {
                sync.fileRenamed(oldName, newName, new TextDecoder().decode(await vscode.workspace.fs.readFile(newUri)));
            } catch {
                // A folder, or already gone
            }
        }
    }

    /**
     * A file the student renamed in the editor holds what it held before: it is not a file
     * added from outside. Its text is noted before the disk check reads it. A renamed folder's
     * files are noted the same way.
     */
    private async rememberRenamedFile(uri: vscode.Uri): Promise<void> {
        if (!this._sessionId) { return; }
        try {
            if ((await vscode.workspace.fs.stat(uri)).type === vscode.FileType.Directory) {
                for (const [child] of await vscode.workspace.fs.readDirectory(uri)) {
                    await this.rememberRenamedFile(vscode.Uri.joinPath(uri, child));
                }
                return;
            }
            const name = this.starterFileNameFor(uri.fsPath) ?? this.addedFileNameFor(uri.fsPath);
            if (name !== undefined) {
                this._starterDiskTexts.set(name, new TextDecoder().decode(await vscode.workspace.fs.readFile(uri)));
            }
        } catch {
            // Already gone
        }
    }

    /** Where the team's edits are kept for teammates who join later: the server. */
    private teamDocStore(sessionId: number): DocStore {
        const path = `${API_PREFIX}/sessions/${sessionId}/team-doc/updates`;
        return {
            load: async after => {
                const result = await this.makeRequest('GET', `${path}?after=${after}`);
                if (result.status !== 200) { throw new Error(`the server answered ${result.status}`); }
                const data = JSON.parse(result.body);
                return { updates: data.updates || [], lastUpdateId: Number(data.last_update_id) || 0 };
            },
            append: async (payload, options = {}) => {
                const result = await this.makeRequest('POST', path, {
                    payload,
                    ...(options.seed ? { seed: true } : {}),
                    ...(options.replacesThrough ? { replaces_through: options.replacesThrough } : {}),
                });
                if (result.status === 201) { return { id: Number(JSON.parse(result.body).id) }; }
                let error: any = 'failed';
                let lastUpdateId: number | undefined;
                try {
                    const body = JSON.parse(result.body);
                    if (['already_seeded', 'compaction_needed', 'team_sync_off'].includes(body.error)) { error = body.error; }
                    lastUpdateId = body.last_update_id;
                } catch {
                    // Not JSON: treat as a failure to retry
                }
                return { error, lastUpdateId };
            },
        };
    }

    private teamSyncClientsKey(sessionId: number): string {
        return `certicode.teamSyncClients.${sessionId}`;
    }

    /** Remember the editor ids this window typed with, so a reload still credits the student's lines. */
    private async rememberTeamSyncClients(): Promise<void> {
        const sessionId = this._sessionId;
        const ids = this._teamSync?.clientIds();
        if (!sessionId || !ids) { return; }
        const key = this.teamSyncClientsKey(sessionId);
        const known = this._globalState.get<number[]>(key, []);
        const merged = [...new Set([...known, ...ids])];
        if (merged.length !== known.length) {
            await this._globalState.update(key, merged);
        }
    }

    private postTeamSyncState(state: 'on' | 'connecting' | 'off', reason?: string): void {
        // The session is read every few seconds; the sidebar only needs to hear about a change
        if (this._teamSyncState?.state === state && this._teamSyncState?.reason === reason) {
            return;
        }
        this._teamSyncState = { state, reason };
        this._view?.webview.postMessage({ type: 'teamSync', state, reason });
    }

    private async handleSubmit() {
        // On a group lab the team hands in one piece of work, and only its leader hands it in.
        // The server enforces this too; checking here saves collecting and sending the files.
        const team = this._lastSessionData?.team;
        if (team && !team.can_submit) {
            vscode.window.showErrorMessage(`Only your team leader, ${team.leader_name || 'a teammate'}, can submit this lab.`);
            return;
        }
        return this.runGrading(() => this.submit());
    }

    /**
     * Choose the team's leader: the leader hands over, anyone else casts a vote.
     */
    private async handleChooseLeader(candidateId: number) {
        if (!this._sessionId || !this._lastSessionData?.team) {
            return;
        }

        try {
            const result = await this.makeRequest('POST', `${API_PREFIX}/sessions/${this._sessionId}/leader`, { candidate_id: candidateId });
            if (result.status !== 200) {
                vscode.window.showErrorMessage(`CertiCode: ${this.failureReason(result.body, "Couldn't change the team leader.")}`);
                return;
            }

            const data = JSON.parse(result.body);
            this._view?.webview.postMessage({ type: 'leaderResult', changed: data.changed, leader_id: data.leader_id, votes: data.votes });
            // Brings in who can submit now, and the notice in the team chat
            this.syncSessionState();
        } catch (err: any) {
            vscode.window.showErrorMessage(`CertiCode: Couldn't change the team leader. ${err.message}`);
        }
    }

    /**
     * Bring the server up to date first: it compares the submission with these figures, and
     * the diff and typing syncs otherwise wait for a save or their timers.
     */
    private async syncActivityBeforeSubmit() {
        if (this._diskCheckTimer) { clearTimeout(this._diskCheckTimer); this._diskCheckTimer = undefined; }
        await this.reportExternalFileChanges();
        await this.reportInsertRun();

        if (this._wpmSyncTimer) { clearTimeout(this._wpmSyncTimer); this._wpmSyncTimer = undefined; }
        await Promise.all([
            this.computeAndSyncDiffs(),
            this._totalKeystrokes > 0
                ? this.sendTelemetry('wpm_update', { wpm: this._currentWpm, keystroke_count: this._totalKeystrokes })
                : Promise.resolve(),
        ]);
    }

    private async submit() {
        if (!this._sessionId) {
            vscode.window.showErrorMessage('No active CertiCode lab session.');
            return;
        }
        this.recordActivity();

        // Feature 1 Client-Side Filename Integrity Check
        if (this._missingFiles && this._missingFiles.length > 0) {
            vscode.window.showErrorMessage(`Submission blocked: Missing required file(s): ${this._missingFiles.join(', ')}. Please restore or recreate the file to submit.`);
            return;
        }

        // Typing together: teammates' last edits must be in the files that are sent
        if (this._teamSync) {
            this._view?.webview.postMessage({ type: 'status', message: "Bringing in your team's latest edits..." });
            await this._teamSync.flush();
        }

        const { primaryCode, primaryFileName, filesPayload, fileUris } = await this.collectSubmissionFiles();

        if (!primaryCode && filesPayload.length === 0) {
            vscode.window.showErrorMessage('No runnable code files found in workspace. Please create or open your solution file before submitting.');
            return;
        }

        const confirm = await this.showModalWarning(
            'Submit Lab Solution: Are you sure you want to finalize your submission? This compiles, runs test cases, evaluates competencies, and completes your session.',
            'Yes, Submit'
        );

        if (confirm !== 'Yes, Submit') {
            return;
        }

        const detectedLang = this.detectSubmissionLanguage(primaryFileName);
        const collectedDiagnostics = this.collectDiagnostics(fileUris);

        // The clock stops here, not when the grade comes back: grading isn't the student's time
        this._view?.webview.postMessage({ type: 'submitting' });
        this._view?.webview.postMessage({ type: 'status', message: 'Running final submission & compilation...' });

        try {
            await this.syncActivityBeforeSubmit();

            const prefix = API_PREFIX;
            const result = await this.makeRequest('POST', `${prefix}/sessions/${this._sessionId}/submit`, {
                code: primaryCode,
                files: filesPayload,
                language: detectedLang,
                diagnostics: collectedDiagnostics
            }, GRADING_TIMEOUT_MS);

            if (result.status === 200) {
                const responseData = JSON.parse(result.body);
                const score = responseData.performance_score ?? 0;
                
                this._view?.webview.postMessage({
                    type: 'submitResult',
                    data: responseData
                });

                this.stopSessionTimers();

                vscode.window.showInformationMessage(
                    `Lab Session Completed! Final Score: ${score}%`,
                    'Exit Lab Workspace',
                    'Stay in Editor'
                ).then(selection => {
                    if (selection === 'Exit Lab Workspace') {
                        this.handleExit(false);
                    }
                });
            } else {
                const reason = this.failureReason(result.body, 'Submission failed.');
                vscode.window.showErrorMessage(`Submission Failed: ${reason}`);
                this._view?.webview.postMessage({ type: 'error', message: reason });
                // 409: the attempt closed. 403: the team's leader changed, so someone else submits.
                if (result.status === 409 || result.status === 403) {
                    this.syncSessionState();
                }
            }
        } catch (err: any) {
            vscode.window.showErrorMessage(`Submission Connection Error: ${err.message}`);
            this._view?.webview.postMessage({ type: 'error', message: `Connection Error: ${err.message}` });
        }
    }

    private async handleExit(confirmExit: boolean = true) {
        if (confirmExit) {
            const confirm = await this.showModalWarning(
                'Are you sure you want to exit this workspace? Your attempt stays open: come back from the lab page to continue and submit before time runs out.',
                'Confirm Exit'
            );

            if (confirm !== 'Confirm Exit') {
                return;
            }
        }

        const sid = this._sessionId;
        if (sid) {
            try {
                const prefix = API_PREFIX;
                await this.makeRequest('POST', `${prefix}/sessions/${sid}/end`);
            } catch (err) {
                console.warn('Failed to notify backend on session exit:', err);
            }
        }

        this.stopSessionTimers();
        if (this._windowStateListener) { this._windowStateListener.dispose(); this._windowStateListener = undefined; }
        await this.forgetSession();

        this._sessionId = undefined;
        this._lastSessionData = null;
        this._filesGenerated = false;
        this._labFolderUri = undefined;
        this._starterFileSnapshots.clear();
        this._starterDiskTexts.clear();
        this._createdFiles.clear();
        this._pendingTransfers = [];
        this._removedBlocks = [];
        this._missingFiles = [];
        this._keystrokeTimestamps = [];
        this._totalKeystrokes = 0;
        this._currentWpm = 0;
        this._recentChatSnippets = [];
        this._lastActivityTime = Date.now();
        this._lastIdleAlertMinutes = 0;

        if (this._view) {
            this._view.webview.html = this._getHtmlForWebview(this._view.webview);
        }
        vscode.window.showInformationMessage('Exited CertiCode Labs session.');
    }

    /**
     * Native HTTP/HTTPS client requests.
     */
    private makeRequest(
        method: 'GET' | 'POST',
        path: string,
        bodyData?: any,
        timeoutMs: number = 15000
    ): Promise<{ status: number; body: string }> {
        return new Promise((resolve, reject) => {
            try {
                const targetUrl = new URL(`${this._backendUrl}${path}`);
                const headers: Record<string, string> = {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Client': 'vscode',
                    'X-Extension-Version': EXTENSION_VERSION,
                };

                if (this._apiToken) {
                    // Per-session secret from the vscode:// deep link; scoped to this session only.
                    headers['X-Session-Token'] = this._apiToken;
                }

                const options = {
                    method: method,
                    hostname: targetUrl.hostname,
                    port: targetUrl.port ? parseInt(targetUrl.port, 10) : (targetUrl.protocol === 'https:' ? 443 : 80),
                    path: targetUrl.pathname + targetUrl.search,
                    headers: headers
                };

                const handleResponse = (res: http.IncomingMessage) => {
                    let responseData = '';
                    res.on('data', (chunk: any) => {
                        responseData += chunk;
                    });
                    res.on('end', () => {
                        if (res.statusCode === 426 && responseData.includes('extension_outdated')) {
                            this.handleExtensionRejected(responseData);
                        }
                        resolve({
                            status: res.statusCode || 0,
                            body: responseData
                        });
                    });
                };

                const req = targetUrl.protocol === 'https:'
                    ? https.request(options, handleResponse)
                    : http.request(options, handleResponse);

                req.setTimeout(timeoutMs, () => {
                    req.destroy(new Error(`Request timed out after ${Math.round(timeoutMs / 1000)} seconds`));
                });

                req.on('error', (err: Error) => {
                    reject(err);
                });

                if (bodyData) {
                    req.write(JSON.stringify(bodyData));
                }
                req.end();
            } catch (err) {
                reject(err as Error);
            }
        });
    }

    private _getHtmlForWebview(webview: vscode.Webview): string {
        const faceApiScriptUri = webview.asWebviewUri(
            vscode.Uri.joinPath(this._extensionUri, 'media', 'js', 'face-api.min.js')
        );
        const modelsUri = webview.asWebviewUri(
            vscode.Uri.joinPath(this._extensionUri, 'media', 'models')
        );

        const initialSessionId = this._sessionId ? Number(this._sessionId) : 'null';
        const initialBackendUrl = JSON.stringify(this._backendUrl || '');
        const initialApiToken = JSON.stringify(this._apiToken || '');
        const initialSessionData = this._lastSessionData
            ? JSON.stringify(this._lastSessionData).replace(/<\/script/gi, '<\\/script')
            : 'null';
        const showSessionDirectly = !!this._sessionId;
        const connScreenStyle = showSessionDirectly ? 'display: none;' : '';
        const sessionScreenStyle = showSessionDirectly ? 'display: flex;' : 'display: none;';
        const initialStatusText = this._lastSessionData ? 'Connected' : (this._sessionId ? `Connecting to Session #${this._sessionId}...` : 'Connected');
        const initialStatusClass = this._lastSessionData ? 'status-connected' : 'status-reconnecting';
        const extensionVersion = String(
            vscode.extensions.getExtension('certicode.certicode-labs')?.packageJSON?.version ?? ''
        ).replace(/[^0-9A-Za-z.+-]/g, '') || 'dev';
        const nonce = crypto.randomBytes(16).toString('base64');
        const csp = [
            "default-src 'none'",
            `script-src 'nonce-${nonce}'`,
            `style-src ${webview.cspSource} 'unsafe-inline'`,
            `img-src ${webview.cspSource} data: blob:`,
            `font-src ${webview.cspSource}`,
            `connect-src ${webview.cspSource}`,
        ].join('; ');

        return `<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="Content-Security-Policy" content="${csp}">
    <title>CertiCode Labs IDE</title>
    <script nonce="${nonce}" src="${faceApiScriptUri}"></script>
    <style>
        /* Everything maps to VS Code theme tokens, so the panel follows light, dark and high-contrast themes. */
        :root {
            --fg: var(--vscode-foreground);
            --muted: var(--vscode-descriptionForeground);
            --bg: var(--vscode-sideBar-background, var(--vscode-editor-background));
            --surface: var(--vscode-editorWidget-background, var(--vscode-editor-background));
            --hover: var(--vscode-list-hoverBackground);
            --border: var(--vscode-widget-border, var(--vscode-panel-border, rgba(128, 128, 128, 0.28)));
            --hc: var(--vscode-contrastBorder, transparent);
            --focus: var(--vscode-focusBorder);
            --mono: var(--vscode-editor-font-family, ui-monospace, monospace);
            --ok: var(--vscode-charts-green, #3ecf8e);
            --danger: var(--vscode-charts-red, #f14c4c);
            --warn: var(--vscode-charts-yellow, #cca700);
            --changed: var(--vscode-gitDecoration-modifiedResourceForeground, #e2c08d);
            --ok-soft: rgba(62, 207, 142, 0.12);
            --danger-soft: rgba(241, 76, 76, 0.12);
            --warn-soft: rgba(204, 167, 0, 0.14);
            --track: rgba(128, 128, 128, 0.22);
            --r-sm: 3px;
            --r-md: 6px;
        }
        @supports (color: color-mix(in srgb, red 50%, transparent)) {
            :root {
                --ok-soft: color-mix(in srgb, var(--ok) 14%, transparent);
                --danger-soft: color-mix(in srgb, var(--danger) 14%, transparent);
                --warn-soft: color-mix(in srgb, var(--warn) 16%, transparent);
                --track: color-mix(in srgb, var(--fg) 12%, transparent);
            }
        }

        * { box-sizing: border-box; }
        html, body { height: 100%; }
        body {
            margin: 0;
            padding: 0;
            font-family: var(--vscode-font-family, system-ui, sans-serif);
            font-size: var(--vscode-font-size, 13px);
            line-height: 1.45;
            color: var(--fg);
            background: var(--bg);
        }
        [hidden] { display: none !important; }
        .muted { color: var(--muted); }
        .num { font-family: var(--mono); font-variant-numeric: tabular-nums; }
        svg.icon { width: 14px; height: 14px; flex-shrink: 0; fill: none; stroke: currentColor; stroke-width: 1.6; stroke-linecap: round; stroke-linejoin: round; }

        :focus { outline: none; }
        :focus-visible { outline: 1px solid var(--focus); outline-offset: 1px; }

        /* Screens */
        .screen { min-height: 100%; flex-direction: column; }
        #connection-screen { display: flex; padding: 20px 14px; gap: 14px; }
        #session-screen { display: flex; }

        /* Connect screen */
        .brand-mark { width: 28px; height: 28px; color: var(--ok); }
        .brand-mark svg { width: 100%; height: 100%; fill: currentColor; }
        .connect-title { margin: 2px 0 0; font-size: 1.25em; font-weight: 600; letter-spacing: -0.01em; }
        .connect-lede { margin: 0; color: var(--muted); max-width: 34em; text-wrap: pretty; }
        .steps { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 10px; }
        .steps li { display: flex; gap: 10px; align-items: flex-start; }
        .steps strong, .field-hint strong { font-weight: 600; }
        .step-num {
            width: 20px; height: 20px; flex-shrink: 0; border-radius: 50%;
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 0.85em; font-weight: 600; font-variant-numeric: tabular-nums;
            border: 1px solid var(--border); color: var(--muted);
        }
        .field-hint { font-size: 0.88em; color: var(--muted); }
        input, textarea {
            width: 100%;
            background: var(--vscode-input-background);
            color: var(--vscode-input-foreground);
            border: 1px solid var(--vscode-input-border, var(--border));
            border-radius: var(--r-sm);
            padding: 6px 8px;
            font: inherit;
        }
        input::placeholder, textarea::placeholder { color: var(--vscode-input-placeholderForeground); }
        input:focus, textarea:focus { outline: 1px solid var(--focus); outline-offset: -1px; border-color: var(--focus); }
        textarea { resize: vertical; font-family: var(--mono); font-size: 0.92em; }

        /* Buttons */
        button { font: inherit; cursor: pointer; }
        button:disabled { cursor: not-allowed; opacity: 0.5; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 6px 12px;
            border: 1px solid var(--vscode-button-border, transparent);
            border-radius: var(--r-sm);
            font-weight: 500;
            transition: background-color 120ms ease, transform 80ms ease;
        }
        .btn:active:not(:disabled) { transform: translateY(1px); }
        .btn-block { width: 100%; }
        .btn-primary { background: var(--vscode-button-background); color: var(--vscode-button-foreground); }
        .btn-primary:hover:not(:disabled) { background: var(--vscode-button-hoverBackground); }
        .btn-secondary { background: var(--vscode-button-secondaryBackground); color: var(--vscode-button-secondaryForeground); }
        .btn-secondary:hover:not(:disabled) { background: var(--vscode-button-secondaryHoverBackground); }
        .btn-ghost { background: transparent; color: var(--muted); border-color: transparent; }
        .btn-ghost:hover:not(:disabled) { background: var(--hover); color: var(--fg); }
        .icon-btn {
            display: inline-flex; align-items: center; justify-content: center;
            width: 26px; height: 26px; padding: 0;
            background: transparent; color: var(--muted);
            border: 1px solid transparent; border-radius: var(--r-sm);
        }
        .icon-btn:hover:not(:disabled), .icon-btn[aria-pressed="true"] { background: var(--vscode-toolbar-hoverBackground, var(--hover)); color: var(--fg); }
        .link-btn { background: none; border: 0; padding: 0; color: var(--vscode-textLink-foreground); text-decoration: underline; text-underline-offset: 2px; }
        .link-btn:hover { color: var(--vscode-textLink-activeForeground); }

        /* Session header */
        .session-head { padding: 10px 12px 12px; display: flex; flex-direction: column; gap: 10px; border-bottom: 1px solid var(--border); }
        .connection-status { display: flex; align-items: center; gap: 8px; font-size: 0.9em; min-height: 20px; }
        .status-left { display: inline-flex; align-items: center; gap: 6px; font-weight: 500; }
        .status-dot { width: 7px; height: 7px; border-radius: 50%; background: var(--muted); flex-shrink: 0; }
        .status-connected .status-dot { background: var(--ok); box-shadow: 0 0 0 3px var(--ok-soft); }
        .status-reconnecting .status-dot { background: var(--warn); animation: pulse 1.4s ease-in-out infinite; }
        .status-reconnecting .status-left { color: var(--warn); }
        .tag {
            display: inline-flex; align-items: center; gap: 4px;
            font-size: 0.85em; padding: 0 6px; line-height: 18px;
            border-radius: var(--r-sm);
            background: var(--vscode-badge-background); color: var(--vscode-badge-foreground);
            white-space: nowrap;
        }
        .tag-quiet { background: transparent; color: var(--muted); border: 1px solid var(--border); }
        .tag-ok { background: var(--ok-soft); color: var(--ok); }
        .diff-pill { margin-left: auto; display: inline-flex; gap: 6px; font-family: var(--mono); font-size: 0.88em; font-variant-numeric: tabular-nums; }
        .diff-added { color: var(--ok); }
        .diff-deleted { color: var(--danger); }
        .diff-modified { color: var(--changed); }

        .lab-heading { display: flex; align-items: flex-end; justify-content: space-between; gap: 12px; }
        .lab-heading-text { min-width: 0; }
        .eyebrow { display: block; font-size: 0.85em; color: var(--muted); }
        .lab-title { margin: 1px 0 0; font-size: 1.15em; font-weight: 600; letter-spacing: -0.01em; line-height: 1.3; overflow-wrap: anywhere; }
        .timer { text-align: right; flex-shrink: 0; }
        .timer-value { display: block; font-family: var(--mono); font-variant-numeric: tabular-nums; font-size: 1.55em; font-weight: 600; line-height: 1.15; letter-spacing: -0.02em; }
        .timer.timer-low .timer-value { color: var(--warn); }
        .timer.timer-done .timer-value { color: var(--muted); }

        /* Notices */
        .notices { display: flex; flex-direction: column; gap: 8px; padding: 0 12px; }
        .notices:not(:empty) { padding-top: 10px; }
        .notice {
            display: flex; gap: 8px; align-items: flex-start;
            padding: 8px 10px;
            border-radius: var(--r-md);
            border: 1px solid var(--hc);
            border-left: 3px solid var(--muted);
            background: var(--surface);
            font-size: 0.95em;
        }
        .notice .icon { margin-top: 2px; }
        .notice-body { flex: 1; min-width: 0; overflow-wrap: anywhere; }
        .notice-body strong { font-weight: 600; }
        .notice-close { margin: -3px -4px 0 0; width: 22px; height: 22px; }
        .notice[data-tone="danger"] { border-left-color: var(--danger); background: var(--danger-soft); }
        .notice[data-tone="danger"] > .icon { color: var(--danger); }
        .notice[data-tone="warn"] { border-left-color: var(--warn); background: var(--warn-soft); }
        .notice[data-tone="warn"] > .icon { color: var(--warn); }
        .notice[data-tone="ok"] { border-left-color: var(--ok); background: var(--ok-soft); }
        .notice[data-tone="ok"] > .icon { color: var(--ok); }

        /* Tabs, styled like VS Code's own panel tabs */
        .tabs-nav {
            display: flex;
            gap: 0;
            padding: 0 6px;
            border-bottom: 1px solid var(--border);
            overflow-x: auto;
            scrollbar-width: none;
            position: sticky; top: 0; z-index: 2;
            background: var(--bg);
        }
        .tabs-nav::-webkit-scrollbar { display: none; }
        .tab-btn {
            display: inline-flex; align-items: center; gap: 5px;
            padding: 8px 5px 7px;
            background: none; border: 0; border-bottom: 1px solid transparent; margin-bottom: -1px;
            color: var(--vscode-panelTitle-inactiveForeground, var(--muted));
            white-space: nowrap;
        }
        .tab-btn:hover { color: var(--fg); }
        .tab-btn.active { color: var(--vscode-panelTitle-activeForeground, var(--fg)); border-bottom-color: var(--vscode-panelTitle-activeBorder, var(--focus)); }
        .tab-badge {
            min-width: 16px; padding: 0 4px; line-height: 16px; text-align: center;
            border-radius: 8px; font-size: 0.8em; font-weight: 600;
            background: var(--vscode-activityBarBadge-background, var(--vscode-badge-background));
            color: var(--vscode-activityBarBadge-foreground, var(--vscode-badge-foreground));
        }

        .tab-content { display: none; flex-direction: column; gap: 16px; padding: 12px; flex: 1; }
        .tab-content.active { display: flex; }

        .section { display: flex; flex-direction: column; gap: 6px; }
        .section-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-height: 22px; }
        .section-title { margin: 0; font-size: 0.92em; font-weight: 600; }
        .section-note { font-size: 0.88em; color: var(--muted); }

        .lab-desc { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; color: var(--fg); max-width: 60em; }
        .lab-desc.is-clamped { max-height: 9.5em; overflow: hidden; mask-image: linear-gradient(to bottom, #000 70%, transparent); -webkit-mask-image: linear-gradient(to bottom, #000 70%, transparent); }

        /* List rows (files, diffs, leaderboard) */
        .list { display: flex; flex-direction: column; border: 1px solid var(--border); border-radius: var(--r-md); overflow: hidden; }
        .list > * + * { border-top: 1px solid var(--border); }
        .row { display: flex; align-items: center; gap: 8px; padding: 6px 10px; min-height: 30px; }
        .row-main { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .row-sub { display: block; font-size: 0.86em; color: var(--muted); overflow: hidden; text-overflow: ellipsis; }
        button.row { width: 100%; background: none; border: 0; color: inherit; text-align: left; transition: background-color 120ms ease; }
        button.row:hover { background: var(--hover); }
        button.row:focus-visible { outline-offset: -1px; }
        .file-name { font-family: var(--mono); font-size: 0.95em; }
        .empty { padding: 18px 12px; text-align: center; color: var(--muted); font-size: 0.95em; text-wrap: balance; }
        .list > .empty { border: 0; }

        /* Tasks */
        .progress { display: flex; flex-direction: column; gap: 6px; }
        .progress-label { display: flex; justify-content: space-between; font-size: 0.92em; }
        .progress-track { height: 4px; border-radius: 2px; background: var(--track); overflow: hidden; }
        .progress-fill { height: 100%; width: 0; background: var(--ok); border-radius: 2px; transition: width 300ms ease; }
        .task-list { display: flex; flex-direction: column; gap: 2px; }
        .task-item { display: flex; gap: 8px; padding: 7px 8px; border-radius: var(--r-md); }
        .task-item:hover { background: var(--hover); }
        .task-check { width: 16px; height: 16px; margin-top: 1px; color: var(--muted); flex-shrink: 0; }
        .task-check svg { width: 16px; height: 16px; fill: none; stroke: currentColor; stroke-width: 1.6; stroke-linecap: round; stroke-linejoin: round; }
        .task-check .tick { display: none; }
        .task-item.is-done .task-check { color: var(--ok); }
        .task-item.is-done .task-check .tick { display: inline; }
        .task-body { flex: 1; min-width: 0; }
        .task-title { overflow-wrap: anywhere; }
        .task-item.is-done .task-title { color: var(--muted); }
        .task-badge { font-size: 0.82em; color: var(--muted); white-space: nowrap; margin-top: 1px; }
        .badge-complete { color: var(--ok); }
        .task-feedback { margin-top: 4px; font-size: 0.92em; color: var(--muted); overflow-wrap: anywhere; }

        .feedback-box { padding: 10px 12px; border-radius: var(--r-md); background: var(--surface); border: 1px solid var(--border); display: flex; flex-direction: column; gap: 8px; }
        .score { font-size: 1.35em; font-weight: 600; font-family: var(--mono); font-variant-numeric: tabular-nums; }
        .feedback-sub { padding-top: 8px; border-top: 1px solid var(--border); font-size: 0.95em; }

        /* Leaderboard */
        .rank { width: 22px; text-align: right; font-family: var(--mono); font-variant-numeric: tabular-nums; color: var(--muted); flex-shrink: 0; }
        .rank-top { color: var(--fg); font-weight: 600; }
        .leaderboard-row.current-user { background: var(--vscode-list-inactiveSelectionBackground, var(--hover)); box-shadow: inset 2px 0 0 var(--ok); }
        .score-chip { font-family: var(--mono); font-variant-numeric: tabular-nums; font-size: 0.92em; flex-shrink: 0; }
        .live-clock { display: flex; justify-content: space-between; align-items: center; padding: 6px 10px; font-size: 0.92em; background: var(--ok-soft); }

        /* Changes */
        .stat-grid { display: grid; grid-template-columns: repeat(3, 1fr); border: 1px solid var(--border); border-radius: var(--r-md); }
        .stat { padding: 8px 10px; }
        .stat + .stat { border-left: 1px solid var(--border); }
        .summary-grid { grid-template-columns: repeat(auto-fit, minmax(64px, 1fr)); margin-bottom: 8px; }
        .stat-value { display: block; font-family: var(--mono); font-variant-numeric: tabular-nums; font-size: 1.25em; font-weight: 600; line-height: 1.25; }
        .stat-label { font-size: 0.86em; color: var(--muted); }
        .diff-bar { display: flex; width: 48px; height: 4px; border-radius: 2px; overflow: hidden; background: var(--track); flex-shrink: 0; }
        .diff-bar span { height: 100%; }
        .diff-bar .add { background: var(--ok); }
        .diff-bar .del { background: var(--danger); }
        .diff-nums { font-family: var(--mono); font-variant-numeric: tabular-nums; font-size: 0.9em; display: inline-flex; gap: 6px; flex-shrink: 0; }
        .avatar {
            width: 18px; height: 18px; border-radius: 5px; flex-shrink: 0;
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 0.72em; font-weight: 700; color: #fff; text-transform: uppercase;
        }

        /* Chat */
        #tab-chat { gap: 8px; }
        .chat-feed { flex: 1; min-height: 200px; max-height: 50vh; overflow-y: auto; display: flex; flex-direction: column; gap: 12px; padding: 4px 2px; }
        .chat-msg { display: flex; gap: 8px; }
        .chat-notice { text-align: center; color: var(--muted); font-size: 0.9em; }
        .team-tag { margin-left: 6px; font-size: 0.85em; color: var(--muted); }
        .team-tag-leader { color: var(--ok); font-weight: 600; }
        .team-choose { padding: 2px 8px; font-size: 0.9em; flex-shrink: 0; }
        .chat-body { flex: 1; min-width: 0; }
        .chat-header { display: flex; align-items: baseline; gap: 6px; font-size: 0.92em; }
        .chat-author { font-weight: 600; }
        .chat-time { color: var(--muted); font-size: 0.92em; }
        .chat-text { overflow-wrap: anywhere; white-space: pre-wrap; }
        .chat-snippet {
            margin: 4px 0 0; padding: 6px 8px;
            border-radius: var(--r-sm); border: 1px solid var(--border);
            background: var(--vscode-textCodeBlock-background, var(--surface));
            font-family: var(--mono); font-size: 0.9em;
            white-space: pre; overflow: auto; max-height: 140px;
        }
        .composer { display: flex; flex-direction: column; gap: 6px; padding-top: 8px; border-top: 1px solid var(--border); }
        .chat-input-row { display: flex; gap: 4px; align-items: center; }
        .chat-input-row input { flex: 1; min-width: 0; }
        .snippet-row { display: flex; gap: 4px; align-items: flex-end; }
        .snippet-row textarea { flex: 1; min-width: 0; }

        /* Status line and submission result */
        .loader-status { margin: 0 12px; padding: 6px 0; display: flex; align-items: center; gap: 8px; color: var(--muted); font-size: 0.95em; }
        .loader-status::before {
            content: ''; width: 12px; height: 12px; flex-shrink: 0; border-radius: 50%;
            border: 1.5px solid var(--track); border-top-color: var(--focus);
            animation: spin 800ms linear infinite;
        }
        .result-panel { margin: 0 12px 4px; padding: 12px; border-radius: var(--r-md); background: var(--ok-soft); border: 1px solid var(--hc); display: flex; flex-direction: column; gap: 10px; }
        .result-head { display: flex; justify-content: space-between; align-items: baseline; gap: 8px; }
        .result-title { font-weight: 600; display: inline-flex; align-items: center; gap: 6px; color: var(--ok); }
        .result-score { font-family: var(--mono); font-variant-numeric: tabular-nums; font-size: 1.4em; font-weight: 600; }

        /* Actions stay pinned to the bottom of the view */
        .actions {
            position: sticky; bottom: 0; z-index: 2;
            margin-top: auto;
            padding: 10px 12px 12px;
            display: grid; grid-template-columns: 1fr 1fr; gap: 6px;
            background: var(--bg);
            border-top: 1px solid var(--border);
        }
        .actions .btn-ghost { grid-column: 1 / -1; padding: 3px 8px; font-size: 0.95em; }
        @media (max-width: 220px) { .actions { grid-template-columns: 1fr; } }
        .version-tag { font-family: var(--mono); font-size: 0.8em; color: var(--muted); text-align: left; opacity: 0.8; }
        .actions .version-tag { grid-column: 1 / -1; }
        #connection-screen .version-tag { margin-top: auto; }

        /* High-contrast themes: draw every edge with the contrast border */
        body.vscode-high-contrast .list,
        body.vscode-high-contrast .stat-grid,
        body.vscode-high-contrast .feedback-box,
        body.vscode-high-contrast .notice { border-color: var(--hc); }
        body.vscode-high-contrast .tab-btn.active { border-bottom-width: 2px; }

        @keyframes pulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.35; } }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) {
            *, *::before { animation-duration: 0.01ms !important; animation-iteration-count: 1 !important; transition: none !important; }
        }
    </style>
</head>
<body>
    <div class="notices" id="update-notices" hidden>
        <div class="notice" data-tone="danger" role="alert">
            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 9v4M12 17v.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>
            <div class="notice-body">
                <strong>Update the Certicode extension to continue</strong>
                <div id="extension-outdated-text">This version is no longer supported, so your lab cannot sync.</div>
                <button type="button" id="extension-update-link" class="link-btn">Download the latest version</button>
            </div>
        </div>
    </div>

    <main id="connection-screen" class="screen" style="${connScreenStyle}">
        <div class="brand-mark" aria-hidden="true">
            <svg viewBox="0 0 256 256"><path d="M156 39.84A96 96 0 1 0 156 216.16L156 163.50A52 52 0 1 1 156 92.50Z"/><rect x="170" y="198" width="66" height="26"/></svg>
        </div>
        <div>
            <h1 class="connect-title">Start your lab in the browser</h1>
            <p class="connect-lede">Labs open from the Certicode website. This panel fills in once your lab starts.</p>
        </div>

        <ol class="steps">
            <li><span class="step-num">1</span><span>Open your lab on the Certicode website.</span></li>
            <li><span class="step-num">2</span><span>Click <strong>Start lab</strong> and finish the camera check.</span></li>
            <li><span class="step-num">3</span><span>When your browser asks, allow it to open VS Code. Your starter files appear here.</span></li>
        </ol>

        <p class="field-hint">Keep the lab tab open while you code. If VS Code doesn't connect, click <strong>Continue in VS Code</strong> on the lab page.</p>

        <div id="connect-error" class="notice" data-tone="danger" role="alert" hidden>
            <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.5v.01"/></svg>
            <div class="notice-body" id="connect-error-text"></div>
        </div>

        <div class="version-tag">v${extensionVersion}</div>
    </main>

    <div id="session-screen" class="screen" style="${sessionScreenStyle}">
        <header class="session-head">
            <div id="status-banner" class="connection-status ${initialStatusClass}" role="status">
                <span class="status-left"><span class="status-dot"></span><span id="status-text">${initialStatusText}</span></span>
                <span class="diff-pill" id="diff-counter-pill" title="Lines added and deleted since the starter files">
                    <span class="diff-added" id="pill-added">+0</span><span class="diff-deleted" id="pill-deleted">-0</span>
                </span>
            </div>

            <div class="lab-heading">
                <div class="lab-heading-text">
                    <span class="eyebrow">Lab</span>
                    <h1 class="lab-title" id="lab-title">Loading lab…</h1>
                </div>
                <div class="timer" id="timer-box">
                    <span id="timer-label" class="eyebrow">Time remaining</span>
                    <span id="timer-display" class="timer-value" role="timer">00:00</span>
                </div>
            </div>
        </header>

        <div class="notices" id="notices">
            <div id="integrity-alert" class="notice" data-tone="danger" role="alert" hidden>
                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 9v4M12 17v.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>
                <div class="notice-body">
                    <div id="integrity-text">A required starter file is missing.</div>
                    <button type="button" id="regenerate-files-link" class="link-btn">Restore missing files</button>
                </div>
            </div>

            <div id="anomaly-warning" class="notice" data-tone="warn" role="status" hidden>
                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3 2 20h20L12 3z"/><path d="M12 10v4M12 17v.01"/></svg>
                <div class="notice-body" id="anomaly-warning-text"></div>
            </div>

            <div id="live-lab-alert" class="notice" data-tone="danger" role="alert" hidden>
                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>
                <div class="notice-body" id="live-lab-alert-text">Live lab alert</div>
            </div>

            <div id="app-notice" class="notice" role="alert" hidden>
                <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.5v.01"/></svg>
                <div class="notice-body" id="app-notice-text"></div>
                <button type="button" class="icon-btn notice-close" id="app-notice-close" aria-label="Dismiss">
                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
                </button>
            </div>
        </div>

        <nav class="tabs-nav" role="tablist" aria-label="Lab sections">
            <button class="tab-btn active" role="tab" aria-selected="true" data-tab="tab-instructions">Overview</button>
            <button class="tab-btn" role="tab" aria-selected="false" data-tab="tab-tasks">Tasks <span class="tab-badge" id="tasks-count-badge" hidden></span></button>
            <button class="tab-btn" role="tab" aria-selected="false" data-tab="tab-leaderboard" id="tab-leaderboard-btn">Standings</button>
            <button class="tab-btn" role="tab" aria-selected="false" data-tab="tab-diff">Changes</button>
            <button class="tab-btn" role="tab" aria-selected="false" data-tab="tab-chat" id="tab-chat-btn" hidden>Chat <span class="tab-badge" id="chat-badge" hidden>0</span></button>
        </nav>

        <!-- Overview: brief and starter files -->
        <section id="tab-instructions" class="tab-content active" role="tabpanel">
            <div class="section">
                <div class="section-head"><h2 class="section-title">Brief</h2><button type="button" class="link-btn" id="lab-desc-toggle" hidden>Show all</button></div>
                <p class="lab-desc" id="lab-desc"></p>
            </div>

            <div class="section">
                <div class="section-head"><h2 class="section-title">Starter files</h2><span class="section-note">Click to open</span></div>
                <div class="list" id="starter-files-list">
                    <div class="empty">Starter files appear here once the lab loads.</div>
                </div>
            </div>
        </section>

        <!-- Tasks and evaluation -->
        <section id="tab-tasks" class="tab-content" role="tabpanel">
            <div class="progress">
                <div class="progress-label"><span id="task-progress-text">No tasks yet</span><span class="muted num" id="task-progress-pct"></span></div>
                <div class="progress-track"><div class="progress-fill" id="task-progress-bar"></div></div>
            </div>

            <div class="task-list" id="tasks-container"></div>

            <div id="llm-feedback-section" class="section" hidden>
                <h2 class="section-title">AI feedback</h2>
                <div class="feedback-box" id="llm-feedback-text"></div>
            </div>
        </section>

        <!-- Live leaderboard -->
        <section id="tab-leaderboard" class="tab-content" role="tabpanel">
            <div class="section">
                <div class="section-head">
                    <h2 class="section-title">Standings</h2>
                    <button type="button" id="leaderboard-refresh-btn" class="icon-btn" title="Refresh standings" aria-label="Refresh standings">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 1 0-2.34 5.66M20 4v7h-7"/></svg>
                    </button>
                </div>
                <span class="section-note">Ranked by tasks done. Ties go to whoever took less time.</span>
            </div>
            <div class="list" id="leaderboard-container">
                <div class="empty">Loading standings…</div>
            </div>
        </section>

        <!-- Code changes -->
        <section id="tab-diff" class="tab-content" role="tabpanel">
            <div class="stat-grid">
                <div class="stat"><span class="stat-value diff-added" id="diff-total-added">+0</span><span class="stat-label">Added</span></div>
                <div class="stat"><span class="stat-value diff-deleted" id="diff-total-deleted">-0</span><span class="stat-label">Deleted</span></div>
                <div class="stat"><span class="stat-value diff-modified" id="diff-total-modified">~0</span><span class="stat-label">Modified</span></div>
            </div>

            <div class="section">
                <h2 class="section-title">By file</h2>
                <div class="list" id="diff-files-container">
                    <div class="empty">No changes yet. Edits to the starter files show up here.</div>
                </div>
            </div>

            <div class="section" id="teammates-card" hidden>
                <h2 class="section-title">Team</h2>
                <p class="section-note">Only the team leader can submit the lab. Percentages are each teammate's share of the changed lines.</p>
                <p class="section-note" id="team-sync-status" role="status" hidden></p>
                <div class="list" id="teammates-breakdown"></div>
            </div>
        </section>

        <!-- Team chat -->
        <section id="tab-chat" class="tab-content" role="tabpanel">
            <div class="chat-feed" id="chat-messages-container" aria-live="polite">
                <div class="empty">Only your teammates in this session can see these messages.</div>
            </div>

            <div class="composer">
                <div id="snippet-container" class="snippet-row" hidden>
                    <textarea id="chat-snippet-input" placeholder="Paste a code snippet (Shift+Enter for a new line)" rows="3" spellcheck="false" aria-label="Code snippet"></textarea>
                    <button type="button" id="snippet-send-btn" class="icon-btn" title="Send (Enter)" aria-label="Send snippet">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                    </button>
                </div>
                <div class="chat-input-row">
                    <button type="button" id="snippet-toggle-btn" class="icon-btn" title="Attach a code snippet" aria-label="Attach a code snippet" aria-pressed="false">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 8l-4 4 4 4M15 8l4 4-4 4"/></svg>
                    </button>
                    <input type="text" id="chat-input" placeholder="Message your team" aria-label="Message">
                    <button type="button" id="chat-send-btn" class="icon-btn" title="Send (Enter)" aria-label="Send">
                        <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                    </button>
                </div>
            </div>
        </section>

        <div id="action-status" class="loader-status" role="status" hidden></div>

        <div id="submission-complete-banner" class="result-panel" hidden>
            <div class="result-head">
                <span class="result-title">
                    <svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
                    Lab submitted
                </span>
                <span class="result-score" id="submission-final-score">0%</span>
            </div>
            <div id="submission-summary" class="stat-grid summary-grid" hidden>
                <div class="stat"><span class="stat-value" id="summary-time">--:--</span><span class="stat-label">Time</span></div>
                <div class="stat"><span class="stat-value" id="summary-tasks">0/0</span><span class="stat-label">Tasks</span></div>
                <div class="stat"><span class="stat-value" id="summary-wpm">0</span><span class="stat-label">WPM</span></div>
                <div class="stat" id="summary-place-cell" hidden><span class="stat-value" id="summary-place">-</span><span class="stat-label">Place</span></div>
            </div>
            <button id="post-submit-exit-btn" class="btn btn-secondary btn-block">Close lab workspace</button>
        </div>

        <footer class="actions">
            <button id="check-progress-btn" class="btn btn-secondary" title="Have the AI grader check your work without submitting">Check progress</button>
            <button id="submit-btn" class="btn btn-primary" title="Submit your final work for grading">Submit lab</button>
            <button id="exit-btn" class="btn btn-ghost">Leave session</button>
            <div class="version-tag">v${extensionVersion}</div>
        </footer>
    </div>

    <script nonce="${nonce}">
        const vscode = acquireVsCodeApi();

        // Every server-, teammate- or AI-provided value goes through esc() before innerHTML.
        function esc(value) {
            return String(value ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
        }

        // Colors land in style attributes, so only plain hex colors are allowed.
        function safeColor(value) {
            return /^#[0-9a-fA-F]{3,8}$/.test(String(value || '')) ? value : '#2f9e6e';
        }

        function initial(name) {
            const ch = String(name || '?').trim().charAt(0);
            return esc(ch || '?');
        }

        const MODELS_BASE_PATH = "${modelsUri}";
        const INITIAL_SESSION_ID = ${initialSessionId};
        const INITIAL_BACKEND_URL = ${initialBackendUrl};
        const INITIAL_API_TOKEN = ${initialApiToken};
        const INITIAL_SESSION_DATA = ${initialSessionData};

        const $ = (id) => document.getElementById(id);
        const show = (el, visible = true) => { if (el) el.hidden = !visible; };

        const connectionScreen = $('connection-screen');
        const sessionScreen = $('session-screen');

        // Labs start from the website's deep link, so the connect screen only shows instructions and errors
        const connectError = $('connect-error');
        const connectErrorText = $('connect-error-text');

        // Session status & timer
        const statusBanner = $('status-banner');
        const statusText = $('status-text');
        const timerBox = $('timer-box');
        const timerDisplay = $('timer-display');
        const timerLabel = $('timer-label');
        const labTitle = $('lab-title');
        const labDesc = $('lab-desc');
        const labDescToggle = $('lab-desc-toggle');
        const starterFilesList = $('starter-files-list');
        const tasksContainer = $('tasks-container');
        const tasksCountBadge = $('tasks-count-badge');
        const taskProgressText = $('task-progress-text');
        const taskProgressPct = $('task-progress-pct');
        const taskProgressBar = $('task-progress-bar');
        const actionStatus = $('action-status');

        // Notices
        const integrityAlert = $('integrity-alert');
        const integrityText = $('integrity-text');
        const regenerateFilesLink = $('regenerate-files-link');
        const liveLabAlert = $('live-lab-alert');
        const liveLabAlertText = $('live-lab-alert-text');
        const anomalyWarning = $('anomaly-warning');
        const anomalyWarningText = $('anomaly-warning-text');
        const appNotice = $('app-notice');
        const appNoticeText = $('app-notice-text');

        // Diff UI
        const pillAdded = $('pill-added');
        const pillDeleted = $('pill-deleted');
        const diffTotalAdded = $('diff-total-added');
        const diffTotalDeleted = $('diff-total-deleted');
        const diffTotalModified = $('diff-total-modified');
        const diffFilesContainer = $('diff-files-container');
        const teammatesCard = $('teammates-card');
        const teammatesBreakdown = $('teammates-breakdown');

        // Team chat UI
        const chatBadge = $('chat-badge');
        const chatMessagesContainer = $('chat-messages-container');
        const chatInput = $('chat-input');
        const chatSnippetInput = $('chat-snippet-input');
        const chatSendBtn = $('chat-send-btn');
        const snippetSendBtn = $('snippet-send-btn');
        const snippetToggleBtn = $('snippet-toggle-btn');
        const snippetContainer = $('snippet-container');

        // Feedback
        const llmFeedbackSection = $('llm-feedback-section');
        const llmFeedbackText = $('llm-feedback-text');

        // Buttons
        const checkProgressBtn = $('check-progress-btn');
        const submitBtn = $('submit-btn');
        const exitBtn = $('exit-btn');
        const submissionBanner = $('submission-complete-banner');

        let timerVal = 0;
        let timerInterval = null;
        let isCountDown = true;
        let clockIsLive = false;
        // What the clock showed when a submit stopped it, until the submit is answered
        let stoppedForSubmit = null;
        let isIntegrityValid = true;
        let taskFeedbackMap = {};
        let chatHasMessages = false;

        const ICON_TICK = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path class="tick" d="M8.5 12.25l2.5 2.5 4.5-5"/></svg>';
        const ICON_FILE = '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M13.5 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8.5z"/><path d="M13.5 3v5.5H19"/></svg>';

        // Webviews block window.alert(), so errors show as an inline notice instead.
        function showNotice(text, tone = 'danger') {
            appNoticeText.textContent = text;
            appNotice.dataset.tone = tone;
            show(appNotice);
        }
        $('app-notice-close').addEventListener('click', () => show(appNotice, false));

        // Plain text only: the server's sentence about the student's anomaly warnings
        function renderAnomalyWarnings(warnings) {
            if (!anomalyWarning || !anomalyWarningText) return;
            if (!warnings || !(warnings.count > 0) || !warnings.latest) { show(anomalyWarning, false); return; }
            anomalyWarning.dataset.tone = warnings.limit_reached ? 'danger' : 'warn';
            anomalyWarningText.textContent = 'Warning ' + warnings.count + ' of ' + warnings.max + ': '
                + warnings.latest.message + ' ' + (warnings.next_step || '');
            show(anomalyWarning);
        }

        function setLiveAlert(tone, text) {
            if (!liveLabAlert || !liveLabAlertText) return;
            if (!tone) { show(liveLabAlert, false); return; }
            liveLabAlert.dataset.tone = tone;
            liveLabAlertText.textContent = text;
            show(liveLabAlert);
        }

        // Set from the 'status' message until the grade (or an error) comes back, so the
        // periodic session refresh doesn't turn the buttons back on mid-grade
        let gradingInFlight = false;
        // Set once the server refuses this build; actions stay locked until the next connect
        let extensionOutdated = false;

        function setActionsLocked(locked) {
            checkProgressBtn.disabled = locked;
            submitBtn.disabled = locked || !isIntegrityValid || !canTeamSubmit;
        }

        // On a group lab only the team's leader submits. Set at the top of each session update.
        let canTeamSubmit = true;
        let lastSession = null;

        function applyTeam(session) {
            const team = session.team || null;
            submitBtn.title = canTeamSubmit
                ? 'Submit your final work for grading'
                : 'Only your team leader' + (team.leader_name ? ', ' + team.leader_name + ',' : '') + ' can submit';
            renderTeam(session);
        }

        // The team card: who leads, who is in the lab, each share of the code, and the vote
        function renderTeam(session) {
            const team = session.team || null;
            const mates = session.teammates || [];
            if (!session.is_group_lab || mates.length === 0) {
                show(teammatesCard, false);
                return;
            }

            const myId = session.current_user ? session.current_user.id : null;
            const votes = team ? (team.votes || []) : [];
            const myVote = votes.find(v => v.voter_id === myId);
            const closed = session.status !== 'in_progress';

            teammatesBreakdown.innerHTML = '';
            mates.forEach(tm => {
                const votesFor = votes.filter(v => v.candidate_id === tm.id).length;
                // The leader hands over to anyone else; others vote for anyone but the leader
                const canChoose = team && !closed && !tm.is_leader && !(team.is_leader && tm.id === myId);
                const voted = myVote && myVote.candidate_id === tm.id;
                const row = document.createElement('div');
                row.className = 'row';
                row.innerHTML = \`
                    <span class="avatar" style="background-color: \${safeColor(tm.avatar_color)};" aria-hidden="true">\${initial(tm.name)}</span>
                    <span class="row-main">\${esc(tm.name)}\${tm.id === myId ? ' (you)' : ''}
                        \${tm.is_leader ? '<span class="team-tag team-tag-leader">Leader</span>' : ''}
                        \${team && !tm.in_lab ? '<span class="team-tag">Not in the lab</span>' : ''}
                        \${votesFor && !tm.is_leader ? \`<span class="team-tag">\${esc(votesFor)} \${votesFor === 1 ? 'vote' : 'votes'}</span>\` : ''}
                    </span>
                    \${canChoose ? \`<button type="button" class="btn btn-ghost team-choose" data-candidate="\${esc(tm.id)}" \${voted ? 'disabled' : ''}>\${team.is_leader || !team.leader_id ? 'Make leader' : (voted ? 'Voted' : 'Vote as leader')}</button>\` : ''}
                    <span class="num" title="Share of the team's changed lines">\${esc(tm.contribution_score || 0)}%</span>
                \`;
                teammatesBreakdown.appendChild(row);
            });
            show(teammatesCard);
        }

        teammatesBreakdown.addEventListener('click', event => {
            const button = event.target.closest('.team-choose');
            if (!button || button.disabled) return;
            button.disabled = true;
            vscode.postMessage({ type: 'chooseLeader', candidateId: Number(button.dataset.candidate) });
        });

        function setStatus(state, text) {
            statusBanner.className = 'connection-status ' + (state === 'connected' ? 'status-connected' : 'status-reconnecting');
            statusText.textContent = text;
        }

        function setChatBadge(count) {
            const n = Number(count) || 0;
            chatBadge.textContent = String(n);
            show(chatBadge, n > 0);
        }

        // Tabs
        const tabButtons = document.querySelectorAll('.tab-btn');
        function activateTab(btn) {
            tabButtons.forEach(b => { b.classList.remove('active'); b.setAttribute('aria-selected', 'false'); });
            document.querySelectorAll('.tab-content').forEach(c => c.classList.remove('active'));

            btn.classList.add('active');
            btn.setAttribute('aria-selected', 'true');
            const targetId = btn.getAttribute('data-tab');
            const targetEl = $(targetId);
            if (targetEl) targetEl.classList.add('active');

            // Tell the extension whether chat is on screen, so it can count unread messages
            const isChat = targetId === 'tab-chat';
            vscode.postMessage({ type: 'setChatTabActive', active: isChat });
            if (isChat) {
                setChatBadge(0);
                chatMessagesContainer.scrollTop = chatMessagesContainer.scrollHeight;
            }

            if (targetId === 'tab-leaderboard') {
                vscode.postMessage({ type: 'getLeaderboard' });
            }
        }
        tabButtons.forEach((btn) => {
            btn.addEventListener('click', () => activateTab(btn));
            btn.addEventListener('keydown', (e) => {
                if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return;
                e.preventDefault();
                // Hidden tabs (Chat in solo labs) are skipped
                const visibleTabs = Array.from(tabButtons).filter(b => !b.hidden);
                const i = visibleTabs.indexOf(btn);
                const next = visibleTabs[(i + (e.key === 'ArrowRight' ? 1 : visibleTabs.length - 1)) % visibleTabs.length];
                next.focus();
                activateTab(next);
            });
        });

        $('extension-update-link').addEventListener('click', () => {
            vscode.postMessage({ type: 'openUpdateDownload' });
        });

        $('leaderboard-refresh-btn').addEventListener('click', () => {
            vscode.postMessage({ type: 'getLeaderboard' });
        });

        regenerateFilesLink.addEventListener('click', () => {
            vscode.postMessage({ type: 'retryFileGeneration' });
        });

        labDescToggle.addEventListener('click', () => {
            const clamped = labDesc.classList.toggle('is-clamped');
            labDescToggle.textContent = clamped ? 'Show all' : 'Show less';
        });

        snippetToggleBtn.addEventListener('click', () => {
            const open = snippetContainer.hidden;
            show(snippetContainer, open);
            snippetToggleBtn.setAttribute('aria-pressed', String(open));
            if (open) chatSnippetInput.focus();
        });

        checkProgressBtn.addEventListener('click', () => {
            vscode.postMessage({ type: 'checkProgress' });
        });

        submitBtn.addEventListener('click', () => {
            if (!isIntegrityValid) {
                showNotice('You can\\'t submit yet: a required starter file is missing from your workspace.');
                return;
            }
            vscode.postMessage({ type: 'submit' });
        });

        exitBtn.addEventListener('click', () => {
            vscode.postMessage({ type: 'exit' });
        });

        $('post-submit-exit-btn').addEventListener('click', () => {
            vscode.postMessage({ type: 'exit', skipConfirm: true });
        });

        chatSendBtn.addEventListener('click', sendChatMessage);
        snippetSendBtn.addEventListener('click', sendChatMessage);
        // Enter sends from either box; Shift+Enter is a new line in the snippet box.
        // Enter that confirms an IME composition is not a send.
        function sendOnEnter(e) {
            if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                e.preventDefault();
                sendChatMessage();
            }
        }
        chatInput.addEventListener('keydown', sendOnEnter);
        chatSnippetInput.addEventListener('keydown', sendOnEnter);

        function sendChatMessage() {
            const text = chatInput.value.trim();
            const snippet = chatSnippetInput.value.trim();
            if (!text && !snippet) return;

            vscode.postMessage({
                type: 'sendChat',
                message: text || 'Code snippet shared:',
                codeSnippet: snippet || null
            });

            chatInput.value = '';
            chatSnippetInput.value = '';
            show(snippetContainer, false);
            snippetToggleBtn.setAttribute('aria-pressed', 'false');
        }

        function renderChatMessage(c) {
            const el = document.createElement('div');
            // A notice from the app (a teammate joined or left, the leader changed)
            if (c.is_system) {
                el.className = 'chat-notice';
                el.innerHTML = \`\${esc(c.message)} <span class="chat-time">\${esc(c.time)}</span>\`;
                return el;
            }
            el.className = 'chat-msg';
            el.innerHTML = \`
                <span class="avatar" style="background-color: \${safeColor(c.avatar_color)};" aria-hidden="true">\${initial(c.user_name)}</span>
                <div class="chat-body">
                    <div class="chat-header">
                        <span class="chat-author">\${esc(c.user_name)}</span>
                        <span class="chat-time">\${esc(c.time)}</span>
                    </div>
                    <div class="chat-text">\${esc(c.message)}</div>
                    \${c.code_snippet ? \`<pre class="chat-snippet">\${esc(c.code_snippet)}</pre>\` : ''}
                </div>
            \`;
            return el;
        }

        function appendChat(c) {
            if (!chatHasMessages) {
                chatMessagesContainer.innerHTML = '';
                chatHasMessages = true;
            }
            chatMessagesContainer.appendChild(renderChatMessage(c));
            chatMessagesContainer.scrollTop = chatMessagesContainer.scrollHeight;
        }

        function markTask(id, done) {
            const badgeEl = $(\`badge-task-\${id}\`);
            if (!badgeEl) return;
            badgeEl.className = 'task-badge ' + (done ? 'badge-complete' : 'badge-pending');
            badgeEl.textContent = done ? 'Done' : 'To do';
            const item = badgeEl.closest('.task-item');
            if (item) item.classList.toggle('is-done', done);
        }

        function updateTaskProgress() {
            const total = tasksContainer.querySelectorAll('.task-item').length;
            const done = tasksContainer.querySelectorAll('.task-item.is-done').length;
            const pct = total ? Math.round((done / total) * 100) : 0;
            taskProgressText.textContent = total ? \`\${done} of \${total} tasks done\` : 'This lab has no tasks';
            taskProgressPct.textContent = total ? pct + '%' : '';
            taskProgressBar.style.width = pct + '%';
            tasksCountBadge.textContent = total ? \`\${done}/\${total}\` : '';
            show(tasksCountBadge, total > 0);
        }

        // Handle incoming extension messages
        window.addEventListener('message', event => {
            const message = event.data;
            switch (message.type) {
                case 'status':
                    gradingInFlight = true;
                    actionStatus.textContent = message.message;
                    show(actionStatus);
                    checkProgressBtn.disabled = true;
                    submitBtn.disabled = true;
                    break;

                case 'submitting':
                    stopClockForSubmit();
                    break;

                case 'error':
                    gradingInFlight = false;
                    resumeClockAfterFailedSubmit();
                    show(actionStatus, false);
                    checkProgressBtn.disabled = false;
                    submitBtn.disabled = !isIntegrityValid || !canTeamSubmit;
                    if (connectionScreen.style.display !== 'none') {
                        connectErrorText.textContent = message.message;
                        show(connectError);
                    } else {
                        showNotice(message.message);
                    }
                    break;

                case 'idleAlert':
                    showNotice(\`No activity for \${Number(message.idleMinutes) || 0} minutes. Idle time is visible to your instructor.\`, 'warn');
                    break;

                case 'unreadReset':
                    setChatBadge(0);
                    break;

                case 'integrityStatus':
                    isIntegrityValid = message.valid;
                    if (message.valid) {
                        show(integrityAlert, false);
                        submitBtn.disabled = !canTeamSubmit;
                    } else {
                        integrityText.innerHTML = \`<strong>Missing \${esc(message.missing.join(', '))}.</strong> You need this file to submit.\`;
                        show(integrityAlert);
                        submitBtn.disabled = true;
                    }
                    break;

                case 'diffUpdate': {
                    const ds = message.diffStats || {};
                    const add = ds.lines_added || 0;
                    const del = ds.lines_deleted || 0;
                    const mod = ds.lines_modified || 0;

                    pillAdded.textContent = \`+\${add}\`;
                    pillDeleted.textContent = \`-\${del}\`;
                    diffTotalAdded.textContent = \`+\${add}\`;
                    diffTotalDeleted.textContent = \`-\${del}\`;
                    diffTotalModified.textContent = \`~\${mod}\`;

                    if (ds.files && ds.files.length > 0) {
                        diffFilesContainer.innerHTML = '';
                        ds.files.forEach(f => {
                            const a = Number(f.added) || 0;
                            const d = Number(f.deleted) || 0;
                            const sum = a + d;
                            const addPct = sum ? Math.round((a / sum) * 100) : 0;
                            const item = document.createElement('div');
                            item.className = 'row';
                            item.innerHTML = \`
                                <span class="row-main file-name" title="\${esc(f.name)}">\${esc(f.name)}</span>
                                <span class="diff-nums"><span class="diff-added">+\${a}</span><span class="diff-deleted">-\${d}</span></span>
                                <span class="diff-bar" aria-hidden="true"><span class="add" style="width: \${addPct}%;"></span><span class="del" style="width: \${sum ? 100 - addPct : 0}%;"></span></span>
                            \`;
                            diffFilesContainer.appendChild(item);
                        });
                    }
                    break;
                }

                case 'chatUpdate': {
                    const chats = message.chats || [];
                    if (chats.length > 0) {
                        chatMessagesContainer.innerHTML = '';
                        chatHasMessages = true;
                        chats.forEach(c => chatMessagesContainer.appendChild(renderChatMessage(c)));
                        chatMessagesContainer.scrollTop = chatMessagesContainer.scrollHeight;
                    }
                    if (message.unreadCount > 0) setChatBadge(message.unreadCount);
                    break;
                }

                case 'chatAppend':
                    if (message.chat) appendChat(message.chat);
                    if (message.unreadCount > 0) setChatBadge(message.unreadCount);
                    break;

                case 'leaderboardData': {
                    const list = message.leaderboard || [];
                    const leaderboardContainer = $('leaderboard-container');
                    if (!leaderboardContainer) break;
                    leaderboardContainer.innerHTML = '';

                    // Live labs share one clock across the class
                    if (message.availability_mode === 'live') {
                        const clock = document.createElement('div');
                        clock.className = 'live-clock';
                        clock.innerHTML = \`
                            <span>Shared live clock</span>
                            <span class="num">\${esc(message.shared_time_remaining_formatted || '00:00')} left</span>
                        \`;
                        leaderboardContainer.appendChild(clock);
                    }

                    if (list.length === 0) {
                        const emptyEl = document.createElement('div');
                        emptyEl.className = 'empty';
                        emptyEl.textContent = 'Nobody is ranked yet. Standings appear once someone finishes a task.';
                        leaderboardContainer.appendChild(emptyEl);
                    } else {
                        list.forEach(item => {
                            const row = document.createElement('div');
                            row.className = 'row leaderboard-row' + (item.is_current ? ' current-user' : '');
                            const sub = (item.is_team && item.group_name ? esc(item.group_name) + ' · ' : '') + esc(item.elapsed_time);
                            row.innerHTML = \`
                                <span class="rank\${item.rank <= 3 ? ' rank-top' : ''}">\${esc(item.rank)}</span>
                                <span class="row-main">
                                    \${esc(item.name)}\${item.is_current ? ' <span class="muted">(you)</span>' : ''}
                                    <span class="row-sub num">\${sub}</span>
                                </span>
                                <span class="score-chip" title="Tasks done">\${esc(item.tasks_completed)} done</span>
                            \`;
                            leaderboardContainer.appendChild(row);
                        });
                    }
                    break;
                }

                case 'liveLabBlocked':
                    setLiveAlert('danger', message.message || 'This live lab is closed to you right now.');
                    checkProgressBtn.disabled = true;
                    submitBtn.disabled = true;
                    stoppedForSubmit = null;
                    if (timerInterval) {
                        clearInterval(timerInterval);
                        timerInterval = null;
                    }
                    timerLabel.textContent = message.error === 'live_not_started' ? 'Not started' : 'Live lab ended';
                    timerBox.className = 'timer timer-done';
                    break;

                case 'reconnecting':
                    setStatus('reconnecting', 'Reconnecting…');
                    break;

                case 'extensionOutdated':
                    extensionOutdated = true;
                    $('extension-outdated-text').textContent = message.minVersion
                        ? 'This version is no longer supported, so your lab cannot sync. Install version ' + message.minVersion + ' or newer, then open the lab again from the website.'
                        : 'This version is no longer supported, so your lab cannot sync. Install the latest version, then open the lab again from the website.';
                    show($('update-notices'));
                    setStatus('reconnecting', 'Update required');
                    setActionsLocked(true);
                    break;

                case 'disconnected':
                    if (timerInterval) clearInterval(timerInterval);
                    timerInterval = null;
                    stoppedForSubmit = null;
                    connectionScreen.style.display = 'flex';
                    sessionScreen.style.display = 'none';
                    show(actionStatus, false);
                    checkProgressBtn.disabled = false;
                    // The next lab may be a solo one
                    canTeamSubmit = true;
                    lastSession = null;
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Submit lab';
                    show(submissionBanner, false);
                    break;

                case 'update':
                    handleSessionUpdate(message.data);
                    break;

                case 'teamSync': {
                    // Plain text only: the reason comes from the extension, but is never put in as HTML
                    const syncStatus = $('team-sync-status');
                    if (message.state === 'hidden') {
                        show(syncStatus, false);
                        break;
                    }
                    syncStatus.textContent = message.state === 'on'
                        ? 'Typing together: teammates see your edits as you type, and you see theirs.'
                        : message.state === 'connecting'
                            ? 'Connecting to your team...'
                            : 'Shared typing is off' + (message.reason ? ': ' + message.reason + '.' : '.') + ' You work in your own copy.';
                    show(syncStatus);
                    break;
                }

                case 'leaderResult':
                    // Show the new leader and votes at once; the session refresh that follows
                    // brings in who can submit
                    if (lastSession && lastSession.team) {
                        lastSession.team.leader_id = message.leader_id;
                        lastSession.team.votes = message.votes || [];
                        (lastSession.teammates || []).forEach(tm => { tm.is_leader = tm.id === message.leader_id; });
                        renderTeam(lastSession);
                    }
                    break;

                case 'checkResult':
                case 'submitResult': {
                    gradingInFlight = false;
                    show(actionStatus, false);
                    checkProgressBtn.disabled = message.type === 'submitResult';
                    submitBtn.disabled = message.type === 'submitResult' || !isIntegrityValid || !canTeamSubmit;

                    if (message.type === 'submitResult') {
                        stoppedForSubmit = null;
                        if (timerInterval) {
                            clearInterval(timerInterval);
                            timerInterval = null;
                        }
                        timerLabel.textContent = 'Submitted';
                        timerBox.className = 'timer timer-done';
                        submitBtn.textContent = 'Submitted';
                        $('submission-final-score').textContent = (message.data.performance_score || 0) + '%';
                        renderSubmissionSummary(message.data.summary);
                        show(submissionBanner);
                    }

                    const evalData = message.data.evaluation || {};

                    // Task feedback and status from the evaluation
                    if (evalData.tasks && Array.isArray(evalData.tasks)) {
                        evalData.tasks.forEach(taskEval => {
                            taskFeedbackMap[taskEval.id] = taskEval.feedback || 'Evaluated.';
                            const feedbackEl = $(\`feedback-task-\${taskEval.id}\`);
                            if (feedbackEl) {
                                feedbackEl.textContent = taskFeedbackMap[taskEval.id];
                                show(feedbackEl);
                            }
                            markTask(taskEval.id, !!taskEval.completed);
                        });
                    }

                    if (Array.isArray(message.data.completed_tasks)) {
                        message.data.completed_tasks.forEach(cid => markTask(cid, true));
                    }
                    updateTaskProgress();

                    if (evalData.overall_feedback) {
                        llmFeedbackText.innerHTML = \`
                            <div><span class="eyebrow">Correctness</span><span class="score">\${esc(evalData.correctness_score ?? 0)}%</span></div>
                            <div>\${esc(evalData.overall_feedback)}</div>
                            <div class="feedback-sub"><span class="eyebrow">Code quality</span>\${esc(evalData.code_quality_feedback || 'No notes.')}</div>
                        \`;
                        show(llmFeedbackSection);
                    }
                    break;
                }
            }
        });

        function renderSubmissionSummary(summary) {
            if (!summary) return;
            const secs = Math.max(0, summary.time_spent_seconds || 0);
            const h = Math.floor(secs / 3600);
            const m = Math.floor((secs % 3600) / 60);
            const s = secs % 60;
            const pad = n => String(n).padStart(2, '0');
            $('summary-time').textContent = h > 0 ? \`\${h}:\${pad(m)}:\${pad(s)}\` : \`\${pad(m)}:\${pad(s)}\`;
            $('summary-tasks').textContent = \`\${summary.tasks_completed || 0}/\${summary.tasks_total || 0}\`;
            $('summary-wpm').textContent = String(summary.wpm || 0);

            const hasPlace = !!summary.is_live && summary.place;
            if (hasPlace) {
                $('summary-place').textContent = \`#\${summary.place}/\${summary.participants || summary.place}\`;
            }
            show($('summary-place-cell'), !!hasPlace);
            show($('submission-summary'));
        }

        function handleSessionUpdate(session) {
            if (!session || !session.laboratory) return;
            if (connectionScreen.style.display !== 'none' && !INITIAL_SESSION_ID) return;

            // Mid-grade, keep the "grading" status and the locked buttons
            if (!gradingInFlight) {
                show(actionStatus, false);
            }
            show(connectError, false);
            const attemptClosed = session.status !== 'in_progress';
            // Paused after anomaly warnings: the server takes no grading until the instructor resumes it
            const attemptPaused = !attemptClosed && !!(session.anomaly_warnings && session.anomaly_warnings.paused === true);
            canTeamSubmit = !session.team || session.team.can_submit === true;
            setActionsLocked(gradingInFlight || attemptClosed || attemptPaused || extensionOutdated);
            renderAnomalyWarnings(session.anomaly_warnings);

            // Chat is for teammates, so solo labs have none
            const chatTabBtn = $('tab-chat-btn');
            show(chatTabBtn, session.is_group_lab === true);
            if (chatTabBtn.hidden && chatTabBtn.classList.contains('active')) {
                activateTab(tabButtons[0]);
            }

            connectionScreen.style.display = 'none';
            sessionScreen.style.display = 'flex';

            setStatus('connected', 'Connected');

            labTitle.textContent = session.laboratory.title || 'Lab';
            labDesc.textContent = session.laboratory.description || 'Your instructor did not add a brief for this lab.';
            labDesc.classList.add('is-clamped');
            labDescToggle.textContent = 'Show all';
            requestAnimationFrame(() => {
                const overflows = labDesc.scrollHeight > labDesc.clientHeight + 2;
                show(labDescToggle, overflows);
                if (!overflows) labDesc.classList.remove('is-clamped');
            });

            // Starter files
            starterFilesList.innerHTML = '';
            const starterFiles = session.laboratory.starter_files || [];
            if (starterFiles.length === 0) {
                starterFilesList.innerHTML = '<div class="empty">This lab has no starter files.</div>';
            }
            starterFiles.forEach(f => {
                const row = document.createElement('button');
                row.type = 'button';
                row.className = 'row';
                row.title = 'Open ' + f.name;
                row.onclick = () => {
                    vscode.postMessage({ type: 'openFile', name: f.name });
                };
                row.innerHTML = \`
                    \${ICON_FILE}
                    <span class="row-main file-name">\${esc(f.name)}</span>
                    \${f.is_primary ? '<span class="tag tag-ok">Main</span>' : ''}
                    \${f.is_readonly ? '<span class="tag tag-quiet">Read-only</span>' : ''}
                \`;
                starterFilesList.appendChild(row);
            });

            // The team: leader, who is in the lab, shares of the code
            lastSession = session;
            applyTeam(session);

            // Tasks
            tasksContainer.innerHTML = '';
            const tasksDef = session.laboratory.tasks_definition || [];
            const completedIds = session.completed_tasks || [];

            tasksDef.forEach(task => {
                const isCompleted = completedIds.some(id => String(id) === String(task.id));
                const taskItem = document.createElement('div');
                taskItem.className = 'task-item' + (isCompleted ? ' is-done' : '');
                const cachedFeedback = taskFeedbackMap[task.id];

                taskItem.innerHTML = \`
                    <span class="task-check">\${ICON_TICK}</span>
                    <div class="task-body">
                        <div class="task-title">\${esc(task.task)}</div>
                        <div class="task-feedback" id="feedback-task-\${esc(task.id)}" \${cachedFeedback ? '' : 'hidden'}>\${esc(cachedFeedback)}</div>
                    </div>
                    <span class="task-badge \${isCompleted ? 'badge-complete' : 'badge-pending'}" id="badge-task-\${esc(task.id)}">\${isCompleted ? 'Done' : 'To do'}</span>
                \`;
                tasksContainer.appendChild(taskItem);
            });
            updateTaskProgress();

            // Live lab state
            const isLive = session.availability_mode === 'live';
            const isLiveExpired = session.is_live_expired || (isLive && session.live_status === 'closed');
            const isLiveNotStarted = isLive && session.live_status === 'not_started';

            if (isLiveExpired) {
                setLiveAlert('danger', 'This live lab has ended. The shared clock ran out and submissions are closed.');
                setActionsLocked(true);
            } else if (isLiveNotStarted) {
                setLiveAlert('warn', 'This live lab hasn\\'t started. It unlocks when your instructor starts the clock.');
                setActionsLocked(true);
            } else {
                setLiveAlert(null);
                setActionsLocked(gradingInFlight || attemptClosed || attemptPaused || extensionOutdated);
            }

            // Timer: syncs keep arriving while a submit is graded, and must not restart it
            if (stoppedForSubmit) return;

            timerBox.className = 'timer';
            if (session.status === 'completed' || isLiveExpired) {
                if (timerInterval) {
                    clearInterval(timerInterval);
                    timerInterval = null;
                }
                if (session.time_limit_minutes > 0 || isLive) {
                    timerVal = Math.max(0, Math.floor(Number(session.time_remaining_seconds) || 0));
                } else {
                    timerVal = Math.max(0, Math.floor(Number(session.elapsed_seconds) || 0));
                }
                isCountDown = false;
                updateTimerDisplay();
                timerLabel.textContent = isLiveExpired ? 'Live lab ended' : 'Submitted';
                timerBox.className = 'timer timer-done';
            } else if (isLiveNotStarted) {
                if (timerInterval) {
                    clearInterval(timerInterval);
                    timerInterval = null;
                }
                timerVal = Math.max(0, Math.floor(Number(session.time_remaining_seconds) || (session.live_duration_minutes * 60) || 0));
                isCountDown = false;
                updateTimerDisplay();
                timerLabel.textContent = 'Not started';
                timerBox.className = 'timer timer-done';
            } else if (attemptPaused && !isLive) {
                // An open lab's clock stands still while paused; a live lab's shared one runs on
                if (timerInterval) {
                    clearInterval(timerInterval);
                    timerInterval = null;
                }
                timerVal = Math.max(0, Math.floor(Number(session.time_limit_minutes > 0 ? session.time_remaining_seconds : session.elapsed_seconds) || 0));
                isCountDown = false;
                updateTimerDisplay();
                timerLabel.textContent = 'Paused';
                timerBox.className = 'timer timer-done';
            } else {
                if (isLive || session.time_limit_minutes > 0) {
                    timerVal = Math.max(0, Math.floor(Number(session.time_remaining_seconds) || 0));
                    isCountDown = true;
                    timerLabel.textContent = timerVal > 0 ? (isLive ? 'Shared clock' : 'Time remaining') : (isLive ? 'Live lab ended' : 'Time is up');
                } else {
                    timerVal = Math.max(0, Math.floor(Number(session.elapsed_seconds) || 0));
                    isCountDown = false;
                    timerLabel.textContent = 'Elapsed';
                }
                startLocalTimer(isLive);
            }
        }

        function onCountdownEnded(isLive) {
            timerLabel.textContent = isLive ? 'Live lab ended' : 'Time is up';
            timerBox.className = 'timer timer-done';
            if (isLive) {
                setLiveAlert('danger', 'This live lab has ended. The shared clock ran out and submissions are closed.');
                checkProgressBtn.disabled = true;
                submitBtn.disabled = true;
            }
        }

        function stopClockForSubmit() {
            stoppedForSubmit = {
                at: Date.now(),
                label: timerLabel.textContent,
                boxClass: timerBox.className,
                wasRunning: !!timerInterval,
            };
            if (timerInterval) {
                clearInterval(timerInterval);
                timerInterval = null;
            }
            timerLabel.textContent = 'Submitting';
            timerBox.className = 'timer timer-done';
        }

        // A failed submit leaves the attempt open, and the time spent trying still counts
        function resumeClockAfterFailedSubmit() {
            if (!stoppedForSubmit) return;

            const { at, label, boxClass, wasRunning } = stoppedForSubmit;
            stoppedForSubmit = null;
            timerLabel.textContent = label;
            timerBox.className = boxClass;
            if (!wasRunning) return;

            const waited = Math.round((Date.now() - at) / 1000);
            timerVal = isCountDown ? Math.max(0, timerVal - waited) : timerVal + waited;
            startLocalTimer(clockIsLive);
        }

        function startLocalTimer(isLive = false) {
            clockIsLive = isLive;
            if (timerInterval) {
                clearInterval(timerInterval);
                timerInterval = null;
            }

            updateTimerDisplay();

            if (isCountDown && timerVal <= 0) {
                onCountdownEnded(isLive);
                return;
            }

            timerInterval = setInterval(() => {
                if (isCountDown) {
                    if (timerVal > 0) {
                        timerVal--;
                    } else {
                        clearInterval(timerInterval);
                        timerInterval = null;
                        onCountdownEnded(isLive);
                    }
                } else {
                    timerVal++;
                }
                updateTimerDisplay();
            }, 1000);
            updateTimerDisplay();
        }

        function updateTimerDisplay() {
            const totalSeconds = Math.max(0, Math.floor(Number(timerVal) || 0));
            const hours = Math.floor(totalSeconds / 3600);
            const minutes = Math.floor((totalSeconds % 3600) / 60);
            const seconds = totalSeconds % 60;

            const paddedSeconds = seconds.toString().padStart(2, '0');
            const paddedMinutes = minutes.toString().padStart(2, '0');

            if (hours > 0) {
                const paddedHours = hours.toString().padStart(2, '0');
                timerDisplay.textContent = \`\${paddedHours}:\${paddedMinutes}:\${paddedSeconds}\`;
            } else {
                timerDisplay.textContent = \`\${paddedMinutes}:\${paddedSeconds}\`;
            }

            // Last five minutes of a running countdown turn the clock amber
            timerBox.classList.toggle('timer-low', !!timerInterval && isCountDown && totalSeconds <= 300);
        }

        // Auto-connect and state restoration on load
        if (INITIAL_SESSION_DATA) {
            handleSessionUpdate(INITIAL_SESSION_DATA);
        } else if (INITIAL_SESSION_ID && INITIAL_BACKEND_URL) {
            connectionScreen.style.display = 'none';
            sessionScreen.style.display = 'flex';
            setStatus('reconnecting', 'Connecting…');
        }

        // Inform extension host that webview is mounted and ready for session sync
        vscode.postMessage({ type: 'webviewReady' });
    </script>
</body>
</html>
`;
    }
}
