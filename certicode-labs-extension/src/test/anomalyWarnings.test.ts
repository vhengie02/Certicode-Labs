import { fakeSecrets, memento, shown } from './vscodeStub';
import { SidebarProvider } from '../sidebarProvider';
// eslint-disable-next-line @typescript-eslint/no-var-requires
const { test, beforeEach } = require('node:test');
// eslint-disable-next-line @typescript-eslint/no-var-requires
const assert = require('node:assert');

/** What the server sends about the student's anomaly warnings (AnomalyWarnings::forStudent). */
function warnings(number: number, extra: Record<string, unknown> = {}) {
    return {
        count: number,
        max: 3,
        mode: 'manual',
        limit_reached: number >= 3,
        stopped: false,
        deduction: null,
        latest: { number, message: 'Code pasted from outside the lab was detected.', at: `2026-11-30T10:0${number}:00+00:00` },
        next_step: 'After 3 warnings your instructor is alerted and may stop or pause your attempt, or deduct points.',
        ...extra,
    };
}

function provider(state = memento()) {
    const p: any = new SidebarProvider({ fsPath: '/ext' } as any, state as any, fakeSecrets());
    p._sessionId = 7;
    return p;
}

beforeEach(() => {
    shown.length = 0;
});

test('a new anomaly warning is shown once, as a toast that does not take focus', () => {
    const p = provider();

    p.showAnomalyWarning(warnings(1));
    p.showAnomalyWarning(warnings(1));

    assert.strictEqual(shown.length, 1);
    assert.strictEqual(shown[0].level, 'warning');
    assert.match(shown[0].message, /^CertiCode warning 1 of 3: Code pasted from outside the lab was detected\. After 3 warnings/);
});

test('each further warning is shown, and a window reload does not show the last one again', () => {
    const state = memento();
    provider(state).showAnomalyWarning(warnings(1));
    provider(state).showAnomalyWarning(warnings(1));
    provider(state).showAnomalyWarning(warnings(2));

    assert.deepStrictEqual(shown.map(s => s.message.slice(0, 22)), ['CertiCode warning 1 of', 'CertiCode warning 2 of']);
});

test('a reopened attempt shows its new first warning', () => {
    const p = provider();
    p.showAnomalyWarning(warnings(3));
    p.showAnomalyWarning(warnings(1, { latest: { number: 1, message: 'The camera could not see your face.', at: '2026-11-30T11:00:00+00:00' } }));

    assert.strictEqual(shown.length, 2);
    assert.match(shown[1].message, /warning 1 of 3: The camera could not see your face\./);
});

test('the warning that stopped the attempt is an error', () => {
    const p = provider();

    p.showAnomalyWarning(warnings(3, { stopped: true, mode: 'automatic', next_step: 'Your attempt was stopped and submitted after 3 warnings.' }));

    assert.strictEqual(shown[0].level, 'error');
    assert.match(shown[0].message, /stopped and submitted/);
});

test('no warning yet, or no session, shows nothing', () => {
    const p = provider();
    p.showAnomalyWarning({ count: 0, max: 3, latest: null });
    p.showAnomalyWarning(undefined);
    p._sessionId = undefined;
    p.showAnomalyWarning(warnings(1));

    assert.strictEqual(shown.length, 0);
});

test('a telemetry reply that carries a warning shows it at once', async () => {
    const p = provider();
    p.makeRequest = async () => ({ status: 200, body: JSON.stringify({ status: 'success', anomaly_warnings: warnings(1) }) });

    await p.sendTelemetry('paste_anomaly', { pasted_length: 120 });

    assert.strictEqual(shown.length, 1);
    assert.match(shown[0].message, /warning 1 of 3/);
});

test('a telemetry reply that says the attempt was stopped syncs the session at once', async () => {
    const p = provider();
    let synced = 0;
    p.syncSessionState = async () => { synced++; };
    p.makeRequest = async () => ({ status: 200, body: JSON.stringify({ anomaly_warnings: warnings(3, { stopped: true }) }) });

    await p.sendTelemetry('paste_anomaly', {});

    assert.strictEqual(synced, 1);
});
