import { fakeSecrets, memento, shown, vscodeStub } from './vscodeStub';
import { SidebarProvider } from '../sidebarProvider';
// eslint-disable-next-line @typescript-eslint/no-var-requires
const { test, beforeEach, afterEach } = require('node:test');
// eslint-disable-next-line @typescript-eslint/no-var-requires
const assert = require('node:assert');

const LAB = { id: 12, title: 'Java OOP Basics', starter_files: [] };
const LOCK = 'java-oop-basics-lab12/**/*.{c,cc,cpp,cxx,h,hpp,java,kt,py,js,jsx,ts,tsx,go,rs,cs,php,rb,swift,sh,html,css,sql}';

const realGetConfiguration = vscodeStub.workspace.getConfiguration;
let setting: Record<string, boolean> | undefined;
let updates: number;

/** What the server sends about a paused attempt (AnomalyWarnings::forStudent). */
function paused(extra: Record<string, unknown> = {}) {
    return {
        count: 3,
        max: 3,
        mode: 'pause',
        limit_reached: true,
        stopped: false,
        paused: true,
        deduction: null,
        latest: { number: 3, message: 'Code pasted from outside the lab was detected.', at: '2026-12-15T10:03:00+00:00' },
        next_step: 'Your attempt is paused after 3 warnings. Your instructor will resume or stop it.',
        ...extra,
    };
}

const resumed = { count: 0, max: 3, mode: 'pause', limit_reached: false, stopped: false, paused: false, deduction: null, latest: null, next_step: '' };

function provider(state = memento(), sessionId = 7) {
    const p: any = new SidebarProvider({ fsPath: '/ext' } as any, state as any, fakeSecrets());
    p._sessionId = sessionId;
    p._lastSessionData = { laboratory: LAB };
    return p;
}

beforeEach(() => {
    shown.length = 0;
    setting = { 'java-oop-basics-lab12/Data.java': true };
    updates = 0;
    vscodeStub.workspace.workspaceFolders = [{ uri: vscodeStub.Uri.file('/workspace') }];
    vscodeStub.workspace.getConfiguration = () => ({
        get: () => setting,
        update: async (_key: string, value: any) => { updates++; setting = value; },
    });
});

afterEach(() => {
    vscodeStub.workspace.getConfiguration = realGetConfiguration;
});

test('a paused attempt makes the lab code files read-only and says so once', async () => {
    const p = provider();

    await p.applyPauseState(paused());
    await p.applyPauseState(paused());

    assert.deepStrictEqual(setting, { 'java-oop-basics-lab12/Data.java': true, [LOCK]: true });
    assert.strictEqual(updates, 1);
    assert.strictEqual(shown.length, 1);
    assert.strictEqual(shown[0].level, 'error');
    assert.match(shown[0].message, /^CertiCode: your attempt is paused\. Your attempt is paused after 3 warnings\. .*read-only/);
});

test('resuming makes the files editable again and keeps the read-only starter files', async () => {
    const p = provider();
    await p.applyPauseState(paused());

    await p.applyPauseState(resumed);

    assert.deepStrictEqual(setting, { 'java-oop-basics-lab12/Data.java': true });
    assert.strictEqual(shown[1].level, 'info');
    assert.match(shown[1].message, /resumed/);
});

test('a resume while VS Code was closed is caught after a reload', async () => {
    const state = memento();
    await provider(state).applyPauseState(paused());

    await provider(state).applyPauseState(resumed);

    assert.deepStrictEqual(setting, { 'java-oop-basics-lab12/Data.java': true });
});

test('an attempt stopped while paused unlocks the files without saying it resumed', async () => {
    const p = provider();
    await p.applyPauseState(paused());

    await p.applyPauseState({ ...resumed, count: 3, stopped: true });

    assert.deepStrictEqual(setting, { 'java-oop-basics-lab12/Data.java': true });
    assert.strictEqual(shown.length, 1);
});

test('an attempt never paused changes no setting', async () => {
    const p = provider();

    await p.applyPauseState(resumed);
    await p.applyPauseState(undefined);

    assert.strictEqual(updates, 0);
    assert.strictEqual(shown.length, 0);
});

test('a lab opened as the workspace itself locks its code files there', async () => {
    vscodeStub.workspace.workspaceFolders = [{ uri: vscodeStub.Uri.file('/workspace/java-oop-basics-lab12') }];
    setting = {};
    const p = provider();

    await p.applyPauseState(paused());

    assert.deepStrictEqual(setting, { [LOCK.replace('java-oop-basics-lab12/', '')]: true });
});
