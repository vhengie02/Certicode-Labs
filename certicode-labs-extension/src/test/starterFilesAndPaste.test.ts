import { fakeSecrets, files, memento, plainTextTransfer, shown, stubState, transferProviders, vscodeStub, watcher } from './vscodeStub';
import { SidebarProvider } from '../sidebarProvider';
// eslint-disable-next-line @typescript-eslint/no-var-requires
const { test, beforeEach } = require('node:test');
// eslint-disable-next-line @typescript-eslint/no-var-requires
const assert = require('node:assert');

const LAB1 = [{ name: 'Main.java', content: 'class Main { /* lab 1 */ }', is_primary: true }];
const LAB2 = [{ name: 'Main.java', content: 'class Main { /* lab 2 */ }', is_primary: true }];

function provider(state = memento()) {
    const p: any = new SidebarProvider({ fsPath: '/ext' } as any, state as any, fakeSecrets());
    p.verifyWorkspaceFileIntegrity = async () => undefined;
    p.computeAndSyncDiffs = async () => undefined;
    p.ensureTrustedBackend = async () => 'https://labs.example';
    p.startMonitoring = () => undefined;
    p.sendVsCodePing = async () => undefined;
    return p;
}

beforeEach(() => {
    files.clear();
    shown.length = 0;
    stubState.warningAnswer = undefined;
    stubState.clipboard = '';
});

test('resuming the same session keeps the student\'s work without asking', async () => {
    const state = memento();
    const p = provider(state);
    p._sessionId = 1;
    await p.provisionStarterFiles(LAB1);
    files.set('/workspace/Main.java', 'class Main { int myWork; }');

    const again = provider(state);
    again._sessionId = 1;
    await again.provisionStarterFiles(LAB1);

    assert.strictEqual(files.get('/workspace/Main.java'), 'class Main { int myWork; }');
    assert.ok(!shown.some(s => s.message.includes('another lab')));
});

test('a new lab in the same folder offers to replace the old lab\'s file and backs it up', async () => {
    const state = memento();
    const p = provider(state);
    p._sessionId = 1;
    await p.provisionStarterFiles(LAB1);
    files.set('/workspace/Main.java', 'class Main { int lab1Solution; }');

    stubState.warningAnswer = 'Replace files';
    const next = provider(state);
    next._sessionId = 2;
    await next.provisionStarterFiles(LAB2);

    assert.ok(shown.some(s => s.level === 'warning' && s.message.includes('Main.java')));
    assert.strictEqual(files.get('/workspace/Main.java'), LAB2[0].content);
    const backups = [...files.entries()].filter(([path]) => path.startsWith('/workspace/.certicode/previous/'));
    assert.strictEqual(backups.length, 1);
    assert.strictEqual(backups[0][1], 'class Main { int lab1Solution; }');
});

test('switching sessions forgets the previous lab\'s starter baseline', async () => {
    const p = provider();
    p._sessionId = 1;
    await p.provisionStarterFiles(LAB1);
    assert.strictEqual(p._starterFileSnapshots.get('Main.java'), LAB1[0].content);

    await p.connectToSession('https://labs.example', 2, 'token');

    assert.strictEqual(p._starterFileSnapshots.size, 0);
    assert.strictEqual(p._lastSessionData, null);
});

/**
 * Feed the provider one insertion, as VS Code reports it, and return the pastes flagged and the
 * keystrokes counted.
 */
async function insertText(text: string, { dirty = true, starterFiles = LAB1 } = {}) {
    const p = provider();
    const sent: any[] = [];
    p._sessionId = 1;
    p._lastSessionData = { laboratory: { starter_files: starterFiles } };
    p.recordActivity = () => undefined;
    p.sendTelemetry = async (type: string, payload: any) => { sent.push({ type, payload }); };
    p.handleDocumentChange({
        document: { uri: { scheme: 'file', fsPath: '/workspace/Main.java' }, fileName: '/workspace/Main.java', isDirty: dirty, getText: () => '' },
        contentChanges: [{ text }],
        reason: undefined,
    });
    await new Promise(r => setTimeout(r, 10));
    if (p._wpmSyncTimer) { clearTimeout(p._wpmSyncTimer); }
    return { flags: sent.filter(s => s.type === 'paste_anomaly'), keystrokes: p._totalKeystrokes };
}

/** Feed the provider one big insertion and return the pastes flagged. */
async function insert(text: string, options: { dirty?: boolean; starterFiles?: typeof LAB1 } = {}) {
    return (await insertText(text, options)).flags;
}

const SNIPPET = 'public static void main(String[] args) {\n        \n    }';

test('a snippet expansion or quick fix is not flagged as a paste', async () => {
    stubState.clipboard = 'something else the student copied';
    assert.strictEqual((await insert(SNIPPET)).length, 0);
});

test('a reload from disk is not flagged as a paste', async () => {
    stubState.clipboard = SNIPPET;
    assert.strictEqual((await insert(SNIPPET, { dirty: false })).length, 0);
});

test('text that came from the clipboard is still flagged', async () => {
    stubState.clipboard = '  public static void main(String[] args) {\n\n  }';
    assert.strictEqual((await insert(SNIPPET)).length, 1);
});

const SHORT_PASTE = 'EXO-P4MJ-5YS5-E2MR';

test('a short paste from the clipboard is flagged, and not counted as typing', async () => {
    stubState.clipboard = SHORT_PASTE;
    const { flags, keystrokes } = await insertText(SHORT_PASTE);
    assert.strictEqual(flags.length, 1);
    assert.strictEqual(flags[0].payload.pasted_length, SHORT_PASTE.length);
    assert.strictEqual(flags[0].payload.snippet, SHORT_PASTE);
    assert.strictEqual(keystrokes, 0);
});

test('a paste of eight characters is flagged', async () => {
    stubState.clipboard = 'abcd1234';
    assert.strictEqual((await insert('abcd1234')).length, 1);
});

test('a paste under eight characters counts as typing', async () => {
    stubState.clipboard = 'count++';
    const { flags, keystrokes } = await insertText('count++');
    assert.strictEqual(flags.length, 0);
    assert.strictEqual(keystrokes, 7);
});

test('spaces do not count toward the eight characters of a short paste', async () => {
    stubState.clipboard = '  a = b + c;  ';
    assert.strictEqual((await insert('  a = b + c;  ')).length, 0);
});

test('a short completion that is not on the clipboard counts as typing', async () => {
    stubState.clipboard = 'something else the student copied';
    const { flags, keystrokes } = await insertText('System.out');
    assert.strictEqual(flags.length, 0);
    assert.strictEqual(keystrokes, 'System.out'.length);
});

test('a short reload from disk is not flagged as a paste', async () => {
    stubState.clipboard = SHORT_PASTE;
    assert.strictEqual((await insert(SHORT_PASTE, { dirty: false })).length, 0);
});

test('a short paste of starter code is not flagged', async () => {
    stubState.clipboard = '/* lab 1 */';
    assert.strictEqual((await insert('/* lab 1 */')).length, 0);
});

const MULTILINE_STARTER = [{
    name: 'Strings.java',
    content: 'public class Strings {\n    public static String reverse(String s) {\n        return s;\n    }\n}\n',
    is_primary: true,
}];

test('starter code with Windows line endings is not flagged, with no snapshot taken', async () => {
    const crlf = MULTILINE_STARTER[0].content.replace(/\n/g, '\r\n');
    stubState.clipboard = crlf;
    assert.strictEqual((await insert(crlf, { starterFiles: MULTILINE_STARTER })).length, 0);
});

test('a paste that only starts like the starter code is still flagged', async () => {
    const solution = MULTILINE_STARTER[0].content.replace('return s;', 'return new StringBuilder(s).reverse().toString();');
    stubState.clipboard = solution;
    assert.strictEqual((await insert(solution, { starterFiles: MULTILINE_STARTER })).length, 1);
});

test('a long paste reaches the instructor whole', async () => {
    const longPaste = 'int value = 1;\n'.repeat(400);
    stubState.clipboard = longPaste;
    const [flag] = await insert(longPaste);
    assert.strictEqual(flag.payload.snippet, longPaste);
});

const SOLUTION = 'class Main {\n'
    + Array.from({ length: 12 }, (_, i) => `    int value${i} = compute(${i});`).join('\n')
    + '\n}\n';

/** A provider whose telemetry is captured instead of sent. */
function recording(state = memento()) {
    const p = provider(state);
    const sent: any[] = [];
    p._sessionId = 1;
    p._lastSessionData = { laboratory: { starter_files: LAB1 } };
    p.sendTelemetry = async (type: string, payload: any) => { sent.push({ type, payload }); };
    return { p, sent };
}

const STUDENT_ID = 7;
const TEAMMATE_ID = 8;

async function pasteWithChat(paste: string, chat: string, author = TEAMMATE_ID) {
    const { p, sent } = recording();
    p.recordActivity = () => undefined;
    p._lastSessionData.current_user = { id: STUDENT_ID };
    p._recentChatSnippets = [{ text: chat, userId: author }];
    stubState.clipboard = paste;
    p.handleDocumentChange({
        document: { uri: { scheme: 'file', fsPath: '/workspace/Main.java' }, fileName: '/workspace/Main.java', isDirty: true, getText: () => '' },
        contentChanges: [{ text: paste }],
        reason: undefined,
    });
    await new Promise(r => setTimeout(r, 10));
    return sent.filter(s => s.type === 'paste_anomaly');
}

/** An open document that the tests edit the way VS Code does. */
function openDocument(path: string, text: string) {
    const doc: any = {
        uri: { scheme: 'file', fsPath: path, toString: () => `file://${path}` },
        fileName: path,
        isDirty: true,
        text,
        getText: () => doc.text,
    };
    return doc;
}

/** Replace part of a document, firing the change event a paste or a cut fires. */
function edit(p: any, doc: any, rangeOffset: number, rangeLength: number, text: string) {
    doc.text = doc.text.slice(0, rangeOffset) + text + doc.text.slice(rangeOffset + rangeLength);
    p.handleDocumentChange({ document: doc, contentChanges: [{ text, rangeOffset, rangeLength }], reason: undefined });
}

function pasteRecorder(labFiles: string[] = ['Main.java', 'Helper.java']) {
    const { p, sent } = recording();
    p.recordActivity = () => undefined;
    p._lastSessionData = { laboratory: { starter_files: labFiles.map(name => ({ name, content: '' })) } };
    p._starterFileSnapshots = new Map(labFiles.map(name => [name, '']));
    const flagged = async () => {
        await new Promise(r => setTimeout(r, 10));
        return sent.filter(s => s.type === 'paste_anomaly');
    };
    return { p, flagged };
}

/** Insert blocks into a lab file and return what was reported once the insert ended. */
async function insertBlocks(blocks: string[], { clipboard = 'something else', dirty = true, before = '' } = {}) {
    const { p, sent } = recording();
    p.recordActivity = () => undefined;
    stubState.clipboard = clipboard;
    const doc = openDocument('/workspace/Main.java', before);
    doc.isDirty = dirty;
    p.rememberDocumentText(doc);

    for (const block of blocks) {
        edit(p, doc, doc.text.length, 0, block);
    }
    await new Promise(r => setTimeout(r, 10));
    await p.syncActivityBeforeSubmit();

    return sent.filter(s => s.type === 'large_insert');
}

/**
 * Edit a saved document. VS Code can report the new text first and only then that the document
 * became dirty, in an event of its own without text. A reload from disk has no such event.
 */
function editSaved(p: any, doc: any, text: string, { becomesDirty = true } = {}) {
    doc.isDirty = false;
    edit(p, doc, doc.text.length, 0, text);
    if (becomesDirty) {
        doc.isDirty = true;
        p.handleDocumentChange({ document: doc, contentChanges: [], reason: undefined });
    }
}

test('a paste into a saved file is flagged, once', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', '');
    p.rememberDocumentText(doc);
    stubState.clipboard = SOLUTION;

    editSaved(p, doc, SOLUTION);
    edit(p, doc, doc.text.length, 0, 'x');

    assert.strictEqual((await flagged()).length, 1);
});

test('a paste is flagged even when auto save cleans the file again at once', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', '');
    p.rememberDocumentText(doc);
    stubState.clipboard = SOLUTION;

    editSaved(p, doc, SOLUTION);
    doc.isDirty = false;
    p.handleDocumentChange({ document: doc, contentChanges: [], reason: undefined });

    assert.strictEqual((await flagged()).length, 1);
});

test('a short paste is flagged even when auto save cleans the file again at once', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', '');
    p.rememberDocumentText(doc);
    stubState.clipboard = SHORT_PASTE;

    editSaved(p, doc, SHORT_PASTE);
    doc.isDirty = false;
    p.handleDocumentChange({ document: doc, contentChanges: [], reason: undefined });

    assert.strictEqual((await flagged()).length, 1);
});

test('a large insert into a saved file is reported', async () => {
    const { p, sent } = recording();
    p.recordActivity = () => undefined;
    stubState.clipboard = 'something else';
    const doc = openDocument('/workspace/Main.java', '');
    p.rememberDocumentText(doc);

    editSaved(p, doc, SOLUTION);
    await new Promise(r => setTimeout(r, 10));
    await p.syncActivityBeforeSubmit();

    assert.strictEqual(sent.filter(s => s.type === 'large_insert').length, 1);
});

test('typing after a reload from disk does not flag the reloaded text', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', '');
    p.rememberDocumentText(doc);
    stubState.clipboard = SOLUTION;

    editSaved(p, doc, SOLUTION, { becomesDirty: false });
    await new Promise(r => setTimeout(r, 400));
    editSaved(p, doc, 'x');

    assert.strictEqual((await flagged()).length, 0);
});

test('a change in one file does not release what waits in another', async () => {
    const { p, flagged } = pasteRecorder();
    const reloaded = openDocument('/workspace/Main.java', '');
    const typedIn = openDocument('/workspace/Helper.java', '');
    p.rememberDocumentText(reloaded);
    p.rememberDocumentText(typedIn);
    stubState.clipboard = SOLUTION;

    editSaved(p, reloaded, SOLUTION, { becomesDirty: false });
    editSaved(p, typedIn, 'x');

    assert.strictEqual((await flagged()).length, 0);
});

test('a large insert that was neither typed nor pasted is reported with its text', async () => {
    const [flag, ...others] = await insertBlocks([SOLUTION]);

    assert.strictEqual(others.length, 0);
    assert.strictEqual(flag.payload.snippet, SOLUTION);
    assert.strictEqual(flag.payload.inserted_length, SOLUTION.length);
});

test('an answer written in parts is reported once, with all of its text', async () => {
    const parts = SOLUTION.match(/[^\n]*\n/g) ?? [];
    const flags = await insertBlocks(parts.filter(part => part.length >= 25));

    assert.strictEqual(flags.length, 1);
    assert.ok(flags[0].payload.snippet.includes('compute(11)'));
});

test('an answer made of one-line edits is reported, even with few spaces in each', async () => {
    // An AI tool swaps single expressions, which have too few words to look like prose
    const flags = await insertBlocks([
        'new StringBuilder(s).reverse().toString()',
        's.toLowerCase().replaceAll("\\\\s+","").equals(reverse(s.toLowerCase().replaceAll("\\\\s+","")))',
    ]);

    assert.strictEqual(flags.length, 1);
    assert.ok(flags[0].payload.snippet.includes('new StringBuilder(s)'));
});

test('one long autocompleted name is too small to report as a large insert', async () => {
    assert.strictEqual((await insertBlocks(['calculateMonthlyAccountBalance()'])).length, 0);
});

test('a snippet expansion is too small to report as a large insert', async () => {
    assert.strictEqual((await insertBlocks([SNIPPET])).length, 0);
});

test('a paste is not reported as a large insert as well', async () => {
    assert.strictEqual((await insertBlocks([SOLUTION], { clipboard: SOLUTION })).length, 0);
});

test('a reload from disk is not reported as a large insert', async () => {
    assert.strictEqual((await insertBlocks([SOLUTION], { dirty: false })).length, 0);
});

test('moving the student\'s own code is not reported as a large insert', async () => {
    assert.strictEqual((await insertBlocks([SOLUTION], { before: SOLUTION })).length, 0);
});

const OWN_METHOD = 'int total(int a, int b) {\n    return a + b;\n}\n';

test('cutting a method and pasting it lower in the same file is not flagged', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', `class Main {\n${OWN_METHOD}int other;\n}\n`);
    p.rememberDocumentText(doc);
    stubState.clipboard = OWN_METHOD;

    edit(p, doc, 'class Main {\n'.length, OWN_METHOD.length, '');
    edit(p, doc, doc.text.indexOf('}'), 0, OWN_METHOD);

    assert.strictEqual((await flagged()).length, 0);
});

test('copying a method within a file is not flagged, even re-indented', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', `class Main {\n${OWN_METHOD}}\n`);
    p.rememberDocumentText(doc);
    const indented = OWN_METHOD.replace(/^/gm, '        ');
    stubState.clipboard = indented;

    edit(p, doc, doc.text.lastIndexOf('}'), 0, indented);

    assert.strictEqual((await flagged()).length, 0);
});

test('moving a method from one lab file to another is not flagged', async () => {
    const { p, flagged } = pasteRecorder();
    const main = openDocument('/workspace/Main.java', `class Main {\n${OWN_METHOD}}\n`);
    const helper = openDocument('/workspace/Helper.java', 'class Helper {\n}\n');
    p.rememberDocumentText(main);
    p.rememberDocumentText(helper);
    stubState.clipboard = OWN_METHOD;

    edit(p, main, 'class Main {\n'.length, OWN_METHOD.length, '');
    edit(p, helper, 'class Helper {\n'.length, 0, OWN_METHOD);

    assert.strictEqual((await flagged()).length, 0);
});

test('code from a file dropped into the folder is still flagged', async () => {
    const { p, flagged } = pasteRecorder(['Main.java']);
    const main = openDocument('/workspace/Main.java', 'class Main {\n}\n');
    const dropped = openDocument('/workspace/Solution.java', `class Solution {\n${OWN_METHOD}}\n`);
    p.rememberDocumentText(main);
    p.rememberDocumentText(dropped);
    vscodeStub.workspace.textDocuments.push(main, dropped);
    stubState.clipboard = OWN_METHOD;

    edit(p, dropped, 'class Solution {\n'.length, OWN_METHOD.length, '');
    edit(p, main, 'class Main {\n'.length, 0, OWN_METHOD);
    vscodeStub.workspace.textDocuments.length = 0;

    assert.strictEqual((await flagged()).length, 1);
});

test('code from outside is flagged the first time, and moving it afterwards is not', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', 'class Main {\n}\n');
    p.rememberDocumentText(doc);
    stubState.clipboard = OWN_METHOD;

    edit(p, doc, 'class Main {\n'.length, 0, OWN_METHOD);
    assert.strictEqual((await flagged()).length, 1);

    edit(p, doc, doc.text.lastIndexOf('}'), 0, OWN_METHOD);
    assert.strictEqual((await flagged()).length, 1);
});

test('a block cut in one attempt does not excuse a paste in the next', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', `class Main {\n${OWN_METHOD}}\n`);
    p.rememberDocumentText(doc);
    stubState.clipboard = OWN_METHOD;
    edit(p, doc, 'class Main {\n'.length, OWN_METHOD.length, '');

    p._removedBlocks = [];
    edit(p, doc, 'class Main {\n'.length, 0, OWN_METHOD);

    assert.strictEqual((await flagged()).length, 1);
});

test('one chat line does not excuse a whole paste that contains it', async () => {
    assert.strictEqual((await pasteWithChat(SOLUTION, '    int value3 = compute(3);'.trim())).length, 1);
});

test('pasting a teammate\'s snippet from chat is not flagged', async () => {
    assert.strictEqual((await pasteWithChat(SOLUTION, SOLUTION.trim())).length, 0);
});

test('a short paste from a teammate\'s chat message is not flagged', async () => {
    assert.strictEqual((await pasteWithChat(SHORT_PASTE, `use the key ${SHORT_PASTE} for this`)).length, 0);
});

test('a short paste of the student\'s own code is not flagged', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', `class Main { String key = "${SHORT_PASTE}"; }`);
    p.rememberDocumentText(doc);
    stubState.clipboard = SHORT_PASTE;

    edit(p, doc, doc.text.lastIndexOf('}'), 0, SHORT_PASTE);

    assert.strictEqual((await flagged()).length, 0);
});

test('code the student put in chat themself is still flagged when pasted', async () => {
    assert.strictEqual((await pasteWithChat(SOLUTION, SOLUTION.trim(), STUDENT_ID)).length, 1);
});

test('chat messages from the server reach paste checks with their author', async () => {
    const { p } = recording();
    p.handleIncomingWsChat({ user_id: TEAMMATE_ID, message: 'look at this', code_snippet: SOLUTION });
    assert.deepStrictEqual(p._recentChatSnippets.map((s: any) => s.userId), [TEAMMATE_ID, TEAMMATE_ID]);
});

/** Fire one change event holding several changes, as several cursors make. */
function editAtCursors(p: any, doc: any, changes: { rangeOffset: number; text: string }[]) {
    // VS Code lists the changes from the end of the document back, so earlier offsets stay true
    const ordered = [...changes].sort((a, b) => b.rangeOffset - a.rangeOffset);
    for (const change of ordered) {
        doc.text = doc.text.slice(0, change.rangeOffset) + change.text + doc.text.slice(change.rangeOffset);
    }
    p.handleDocumentChange({
        document: doc,
        contentChanges: ordered.map(change => ({ ...change, rangeLength: 0 })),
        reason: undefined,
    });
}

const THREE_LINES = ['int total = 0;', 'total += price;', 'return total;'];

test('a paste spread over several cursors, a line each, is flagged once', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', '\n\n\n');
    p.rememberDocumentText(doc);
    stubState.clipboard = THREE_LINES.join('\r\n');

    editAtCursors(p, doc, THREE_LINES.map((text, line) => ({ rangeOffset: line, text })));

    const flags = await flagged();
    assert.strictEqual(flags.length, 1);
    assert.strictEqual(p._totalKeystrokes, 0);
    assert.ok(THREE_LINES.every(line => flags[0].payload.snippet.includes(line)));
});

test('the same paste at several cursors is flagged once', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', '\n\n');
    p.rememberDocumentText(doc);
    stubState.clipboard = SOLUTION;

    editAtCursors(p, doc, [0, 1, 2].map(rangeOffset => ({ rangeOffset, text: SOLUTION })));

    assert.strictEqual((await flagged()).length, 1);
});

test('typing at several cursors is counted as typing, not flagged', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', '\n\n\n\n\n\n\n\n\n');
    p.rememberDocumentText(doc);
    stubState.clipboard = 'xxxxxxxxxx';

    editAtCursors(p, doc, Array.from({ length: 10 }, (_, line) => ({ rangeOffset: line, text: 'x' })));

    assert.strictEqual((await flagged()).length, 0);
    assert.strictEqual(p._totalKeystrokes, 10);
});

test('a paste that brings an import with it is still flagged', async () => {
    const { p, flagged } = pasteRecorder();
    const doc = openDocument('/workspace/Main.java', 'class Main {\n}\n');
    p.rememberDocumentText(doc);
    stubState.clipboard = SOLUTION;

    editAtCursors(p, doc, [
        { rangeOffset: 0, text: 'import java.util.List;\n' },
        { rangeOffset: 'class Main {\n'.length, text: SOLUTION },
    ]);

    assert.strictEqual((await flagged()).length, 1);
});

test('starter code pasted at several cursors is not flagged', async () => {
    const { p, flagged } = pasteRecorder();
    const starter = 'public int add(int a, int b) { return a + b; }';
    p._lastSessionData.laboratory.starter_files = [{ name: 'Main.java', content: starter }];
    const doc = openDocument('/workspace/Main.java', '\n');
    p.rememberDocumentText(doc);
    stubState.clipboard = starter;

    editAtCursors(p, doc, [0, 1].map(rangeOffset => ({ rangeOffset, text: starter })));

    assert.strictEqual((await flagged()).length, 0);
});

/** A provider listening for drops and pastes, as it does once the sidebar opens. */
function transferRecorder() {
    const recorded = pasteRecorder();
    recorded.p.setupWorkspaceWatchers();
    return recorded;
}

test('code dragged in from a browser is flagged, though it never touched the clipboard', async () => {
    const { p, flagged } = transferRecorder();
    const doc = openDocument('/workspace/Main.java', '');
    p.rememberDocumentText(doc);
    stubState.clipboard = 'something else';

    await transferProviders.drop.provideDocumentDropEdits(doc, {}, plainTextTransfer(SOLUTION), {});
    edit(p, doc, 0, 0, SOLUTION);

    const flags = await flagged();
    assert.strictEqual(flags.length, 1);
    assert.strictEqual(flags[0].payload.source, 'drop');
});

test('a short drop is flagged too, and not counted as typing', async () => {
    const { p, flagged } = transferRecorder();
    const doc = openDocument('/workspace/Main.java', '');
    p.rememberDocumentText(doc);

    await transferProviders.drop.provideDocumentDropEdits(doc, {}, plainTextTransfer(SHORT_PASTE), {});
    edit(p, doc, 0, 0, SHORT_PASTE);

    assert.strictEqual((await flagged()).length, 1);
    assert.strictEqual(p._totalKeystrokes, 0);
});

test('a drop leaves the editor to insert the text', async () => {
    transferRecorder();
    const doc = openDocument('/workspace/Main.java', '');
    assert.strictEqual(await transferProviders.drop.provideDocumentDropEdits(doc, {}, plainTextTransfer(SOLUTION), {}), undefined);
    assert.strictEqual(await transferProviders.paste.provideDocumentPasteEdits(doc, [], plainTextTransfer(SOLUTION), {}, {}), undefined);
});

test('a VS Code that refuses the paste listener still watches the lab folder', async () => {
    const languages = vscodeStub.languages;
    vscodeStub.languages = { ...languages, registerDocumentPasteEditProvider: () => { throw new Error('not supported'); } };
    try {
        const { p } = pasteRecorder();
        watcher.onDidCreate = undefined;
        p.setupWorkspaceWatchers();
        assert.ok(watcher.onDidCreate);
        assert.ok(p._workspaceDisposables.length > 0);
    } finally {
        vscodeStub.languages = languages;
    }
});

test('a paste is flagged when the clipboard cannot be read', async () => {
    const { p, flagged } = transferRecorder();
    const doc = openDocument('/workspace/Main.java', '');
    p.rememberDocumentText(doc);
    stubState.clipboard = undefined;

    await transferProviders.paste.provideDocumentPasteEdits(doc, [], plainTextTransfer(SOLUTION), {}, {});
    edit(p, doc, 0, 0, SOLUTION);

    const flags = await flagged();
    assert.strictEqual(flags.length, 1);
    assert.strictEqual(flags[0].payload.source, 'paste');
});

test('a drop of the student\'s own code is not flagged', async () => {
    const { p, flagged } = transferRecorder();
    const doc = openDocument('/workspace/Main.java', `class Main {\n${OWN_METHOD}}\n`);
    p.rememberDocumentText(doc);

    await transferProviders.drop.provideDocumentDropEdits(doc, {}, plainTextTransfer(OWN_METHOD), {});
    edit(p, doc, doc.text.lastIndexOf('}'), 0, OWN_METHOD);

    assert.strictEqual((await flagged()).length, 0);
});

test('a drop into another file does not flag what is typed here', async () => {
    const { p, flagged } = transferRecorder();
    const other = openDocument('/workspace/Helper.java', '');
    const doc = openDocument('/workspace/Main.java', '');
    p.rememberDocumentText(doc);
    stubState.clipboard = 'something else';

    await transferProviders.drop.provideDocumentDropEdits(other, {}, plainTextTransfer(SHORT_PASTE), {});
    edit(p, doc, 0, 0, SHORT_PASTE);

    assert.strictEqual((await flagged()).length, 0);
});

test('keeping files that differ from the starter code tells the instructor', async () => {
    const { p, sent } = recording();
    files.set('/workspace/Main.java', SOLUTION);
    stubState.warningAnswer = 'Keep my files';

    await p.provisionStarterFiles(LAB1);

    assert.strictEqual(files.get('/workspace/Main.java'), SOLUTION);
    const [kept] = sent.filter(s => s.type === 'starter_files_kept');
    assert.deepStrictEqual(kept.payload.files, ['Main.java']);
    assert.ok(kept.payload.changed_lines >= 12);
});

test('closing the dialog keeps the files too, so it also tells the instructor', async () => {
    const { p, sent } = recording();
    files.set('/workspace/Main.java', SOLUTION);
    stubState.warningAnswer = undefined;

    await p.provisionStarterFiles(LAB1);

    assert.strictEqual(sent.filter(s => s.type === 'starter_files_kept').length, 1);
});

test('keeping a file with only a small difference is not reported', async () => {
    const { p, sent } = recording();
    files.set('/workspace/Main.java', 'class Main { /* lab 1, edited */ }');
    stubState.warningAnswer = 'Keep my files';

    await p.provisionStarterFiles(LAB1);

    assert.strictEqual(sent.filter(s => s.type === 'starter_files_kept').length, 0);
});

/** A provider that has provisioned the lab, so it knows what is on disk. */
async function provisioned() {
    const recorded = recording();
    await recorded.p.provisionStarterFiles(LAB1);
    return recorded;
}

test('a lab file replaced on disk is reported', async () => {
    const { p, sent } = await provisioned();

    files.set('/workspace/Main.java', SOLUTION);
    await p.reportExternalFileChanges();

    const [change] = sent.filter(s => s.type === 'external_file_change');
    assert.strictEqual(change.payload.file, 'Main.java');
    assert.ok(change.payload.changed_lines >= 12);
});

test('the same outside change is reported once', async () => {
    const { p, sent } = await provisioned();

    files.set('/workspace/Main.java', SOLUTION);
    await p.reportExternalFileChanges();
    await p.reportExternalFileChanges();

    assert.strictEqual(sent.filter(s => s.type === 'external_file_change').length, 1);
});

test('saving from the editor is not an outside change', async () => {
    const { p, sent } = await provisioned();

    files.set('/workspace/Main.java', SOLUTION);
    p.rememberSavedFile({ fileName: '/workspace/Main.java', getText: () => SOLUTION });
    await p.reportExternalFileChanges();

    assert.strictEqual(sent.filter(s => s.type === 'external_file_change').length, 0);
});

test('saving a different file with a similar name leaves the lab file alone', async () => {
    const { p } = await provisioned();

    p.rememberSavedFile({ fileName: '/workspace/NotMain.java', getText: () => SOLUTION });

    assert.strictEqual(p._starterDiskTexts.get('Main.java'), LAB1[0].content);
});

test('a small outside change is not reported', async () => {
    const { p, sent } = await provisioned();

    files.set('/workspace/Main.java', 'class Main { /* lab 1, edited */ }');
    await p.reportExternalFileChanges();

    assert.strictEqual(sent.filter(s => s.type === 'external_file_change').length, 0);
});

/** Put a file in the lab folder from outside the editor, and fire the watcher as VS Code would. */
function addOnDisk(path: string, content: string) {
    files.set(path, content);
    watcher.onDidCreate?.(vscodeStub.Uri.file(path));
}

/** A provisioned provider that is watching the lab folder. */
async function watching() {
    const recorded = await provisioned();
    recorded.p.setupWorkspaceWatchers();
    // The disk check runs on a timer; the tests run it themselves
    recorded.p.scheduleDiskCheck = () => undefined;
    return recorded;
}

const externalChanges = (sent: any[]) => sent.filter(s => s.type === 'external_file_change');

test('a code file copied into the lab folder is reported', async () => {
    const { p, sent } = await watching();

    addOnDisk('/workspace/Solution.java', SOLUTION);
    await p.reportExternalFileChanges();

    const [change] = externalChanges(sent);
    assert.strictEqual(change.payload.file, 'Solution.java');
    assert.strictEqual(change.payload.added, true);
    assert.ok(change.payload.changed_lines >= 12);
});

test('a copied file is reported once', async () => {
    const { p, sent } = await watching();

    addOnDisk('/workspace/Solution.java', SOLUTION);
    await p.reportExternalFileChanges();
    await p.reportExternalFileChanges();

    assert.strictEqual(externalChanges(sent).length, 1);
});

test('a new empty file is not reported, but code written into it from outside is', async () => {
    const { p, sent } = await watching();

    addOnDisk('/workspace/Helper.java', '');
    await p.reportExternalFileChanges();
    assert.strictEqual(externalChanges(sent).length, 0);

    files.set('/workspace/Helper.java', SOLUTION);
    await p.reportExternalFileChanges();
    assert.strictEqual(externalChanges(sent).length, 1);
});

test('a file the editor saved into the lab folder is not reported', async () => {
    const { p, sent } = await watching();

    p.rememberSavedFile({ fileName: '/workspace/Helper.java', getText: () => SOLUTION });
    addOnDisk('/workspace/Helper.java', SOLUTION);
    await p.reportExternalFileChanges();

    assert.strictEqual(externalChanges(sent).length, 0);
});

test('a copy of the student\'s own lab file is not reported', async () => {
    const { p, sent } = await watching();
    files.set('/workspace/Main.java', SOLUTION);
    p.rememberSavedFile({ fileName: '/workspace/Main.java', getText: () => SOLUTION });

    addOnDisk('/workspace/Main copy.java', SOLUTION);
    await p.reportExternalFileChanges();

    assert.strictEqual(externalChanges(sent).length, 0);
});

test('a file a teammate shares is not reported', async () => {
    const { p, sent } = await watching();
    p._teamSyncHost = { wroteFile: (uri: any) => uri.fsPath === '/workspace/Shared.java', nameOf: () => undefined };

    addOnDisk('/workspace/Shared.java', SOLUTION);
    await p.reportExternalFileChanges();

    assert.strictEqual(externalChanges(sent).length, 0);
});

test('notes, backups and files outside the lab folder are not reported', async () => {
    const { p, sent } = await watching();

    addOnDisk('/workspace/notes.txt', SOLUTION);
    addOnDisk('/workspace/.certicode/previous/Main.java', SOLUTION);
    addOnDisk('/workspace/build/Main.java', SOLUTION);
    addOnDisk('/elsewhere/Main.java', SOLUTION);
    await p.reportExternalFileChanges();

    assert.strictEqual(externalChanges(sent).length, 0);
});

test('a file renamed in the editor is not reported as added', async () => {
    const { p, sent } = await watching();
    files.set('/workspace/Helper.java', SOLUTION);

    files.delete('/workspace/Helper.java');
    addOnDisk('/workspace/Utils.java', SOLUTION);
    await p.handleRenamedFiles([{ oldUri: vscodeStub.Uri.file('/workspace/Helper.java'), newUri: vscodeStub.Uri.file('/workspace/Utils.java') }]);
    await p.reportExternalFileChanges();

    assert.strictEqual(externalChanges(sent).length, 0);
});

test('submitting sends pending typing figures and the latest diff first', async () => {
    const { p, sent } = await provisioned();
    const order: string[] = [];
    p.computeAndSyncDiffs = async () => { order.push('diff'); };
    p._totalKeystrokes = 250;
    p._currentWpm = 30;
    p._wpmSyncTimer = setTimeout(() => assert.fail('the pending sync should have been cancelled'), 5);

    await p.syncActivityBeforeSubmit();
    await new Promise(r => setTimeout(r, 10));

    assert.deepStrictEqual(order, ['diff']);
    const [typing] = sent.filter(s => s.type === 'wpm_update');
    assert.strictEqual(typing.payload.keystroke_count, 250);
});

test('a reload carries on from the server\'s keystroke count', async () => {
    const p = provider();
    p._sessionId = 1;
    p._filesGenerated = true;
    p.warnIfOutdated = () => undefined;
    p.makeRequest = async () => ({ status: 200, body: JSON.stringify({ keystroke_count: 800 }) });

    await p.syncSessionState();
    assert.strictEqual(p._totalKeystrokes, 800);

    p._totalKeystrokes = 900;
    await p.syncSessionState();
    assert.strictEqual(p._totalKeystrokes, 900);
});

/** A window with no folder open, where opened documents live in `docs` by URI. */
function withNoFolder() {
    const docs = new Map<string, { uri: any; text: string; getText(): string }>();
    const opened: any[] = [];
    const { workspace, window } = vscodeStub;
    const saved = {
        workspaceFolders: workspace.workspaceFolders,
        openTextDocument: workspace.openTextDocument,
        applyEdit: workspace.applyEdit,
        showTextDocument: window.showTextDocument,
    };
    workspace.workspaceFolders = undefined;
    workspace.openTextDocument = async (uri: any) => {
        const key = uri.toString();
        if (!docs.has(key)) {
            docs.set(key, { uri, text: '', getText() { return this.text; } });
        }
        return docs.get(key);
    };
    workspace.applyEdit = async (edit: any) => {
        for (const { uri, text } of edit.inserts) {
            docs.get(uri.toString())!.text += text;
        }
        return true;
    };
    window.showTextDocument = async (doc: any) => { opened.push(doc); };
    return {
        docs,
        opened,
        restore() {
            workspace.workspaceFolders = saved.workspaceFolders;
            workspace.openTextDocument = saved.openTextDocument;
            workspace.applyEdit = saved.applyEdit;
            window.showTextDocument = saved.showTextDocument;
        },
    };
}

const STRINGS = [{ name: 'src/Strings.java', content: 'public class Strings {}\n', is_primary: true }];

test('with no folder open the starter file opens under its own name, not as Untitled-1', async () => {
    const editor = withNoFolder();
    try {
        const p = provider();
        p._sessionId = 1;
        await p.provisionStarterFiles(STRINGS);

        const [doc] = editor.opened;
        assert.strictEqual(doc.uri.scheme, 'untitled');
        assert.strictEqual(doc.uri.fsPath, 'Strings.java');
        assert.strictEqual(doc.getText(), STRINGS[0].content);
    } finally {
        editor.restore();
    }
});

test('with no folder open the session sync does not reopen the starter file', async () => {
    const editor = withNoFolder();
    try {
        const p = provider();
        p._sessionId = 1;
        await p.provisionStarterFiles(STRINGS);

        assert.strictEqual(p._filesGenerated, true);
    } finally {
        editor.restore();
    }
});

test('opening the starter file again keeps what the student wrote', async () => {
    const editor = withNoFolder();
    try {
        const p = provider();
        p._sessionId = 1;
        await p.provisionStarterFiles(STRINGS);
        editor.opened[0].text = 'public class Strings { int myWork; }';

        await p.openUnsavedStarterFile(STRINGS[0]);

        assert.strictEqual(editor.docs.size, 1);
        assert.strictEqual(editor.opened[1].getText(), 'public class Strings { int myWork; }');
    } finally {
        editor.restore();
    }
});
