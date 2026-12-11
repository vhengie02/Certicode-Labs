// Tests the face scan: the measures shared by the browser and the server
// (public/js/face-metrics.js), the browser's step tracker (public/js/face-challenge.js), and the
// face scan function (api/face-analyze.js, lib/face-verify/). Laravel's judging of the measures
// is tested in tests/Unit/FaceLivenessTest.php and tests/Feature/FaceEnrollmentTest.php.
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { test } from 'node:test';
import { descriptorDistance, eyeAspectRatio, faceMeasures, headPitch, headYaw, plainDescriptor, steadyCrops, steadyLandmarks, turnDirection } from '../../public/js/face-metrics.js';
import { createTracker, HINTS, HOLD_SAMPLES, keepPicture, livePace, OPEN_SAMPLES, LIVE_INPUT_SIZE, SAMPLE_MS } from '../../public/js/face-challenge.js';
import { analyzeJpeg, detectionPasses, mainFace, NETS } from '../../lib/face-verify/analyzer.js';
import { createAnalyzeHandler, MAX_FRAME_BYTES, MAX_FRAMES } from '../../lib/face-verify/handler.js';
import { UnreadablePicture } from '../../lib/face-count/detector.js';

const fixture = (name) => readFileSync(new URL(`../fixtures/camera/${name}.jpg`, import.meta.url));

/**
 * 68 landmark points of a face: jaw from x 100 to 300, eye corners at y 100, nose tip at
 * (noseX, noseY), chin at y chinY, eyes open by `open`.
 */
function landmarks({ noseX = 200, noseY = 180, chinY = 260, open = 10 } = {}) {
    const points = Array.from({ length: 68 }, () => ({ x: 200, y: 200 }));
    points[0] = { x: 100, y: 150 };
    points[16] = { x: 300, y: 150 };
    points[8] = { x: 200, y: chinY };
    points[30] = { x: noseX, y: noseY };
    const eye = (outerX, step) => [
        { x: outerX, y: 100 },
        { x: outerX + step, y: 100 - open / 2 },
        { x: outerX + 2 * step, y: 100 - open / 2 },
        { x: outerX + 3 * step, y: 100 },
        { x: outerX + 2 * step, y: 100 + open / 2 },
        { x: outerX + step, y: 100 + open / 2 },
    ];
    eye(130, 10).forEach((p, i) => { points[36 + i] = p; });
    eye(270, -10).forEach((p, i) => { points[42 + i] = p; });
    return points;
}

// --- Measures -----------------------------------------------------------------------------

test('head turn: 0 facing the camera, positive toward the student\'s left (right of the picture)', () => {
    assert.equal(headYaw(landmarks()), 0);
    const near = (actual, expected) => assert.ok(Math.abs(actual - expected) < 1e-9, `${actual} is not ${expected}`);
    near(headYaw(landmarks({ noseX: 260 })), 0.6);
    near(headYaw(landmarks({ noseX: 140 })), -0.6);
    assert.equal(headYaw(landmarks({ noseX: 500 })), 1, 'clamped');
    assert.equal(turnDirection(0.6, 0.3), 'left');
    assert.equal(turnDirection(-0.6, 0.3), 'right');
    assert.equal(turnDirection(0.2, 0.3), null);

    const flat = landmarks();
    flat[16] = { ...flat[0] };
    assert.equal(headYaw(flat), 0, 'a face with no width is not turned');
});

test('head nod: the nose tip\'s place between the eye corners and the chin', () => {
    // Eye corners at y 100, chin at 260: a nose tip at 180 is half way down
    assert.equal(headPitch(landmarks()), 0.5);
    assert.ok(headPitch(landmarks({ noseY: 200 })) > 0.5, 'looking down brings the nose tip toward the chin');
    assert.ok(headPitch(landmarks({ noseY: 160 })) < 0.5, 'looking up brings it toward the eyes');
    // Closing the eyes moves the lids, not the corners, the nose or the chin
    assert.equal(headPitch(landmarks({ open: 0 })), headPitch(landmarks({ open: 10 })));
    assert.equal(headPitch(landmarks({ chinY: 100 })), 0, 'a face with no height is not nodding');
    assert.equal(headPitch(landmarks({ noseY: 400 })), 1, 'clamped');
});

test('eye aspect ratio: eye height over width, falling as the eyes close', () => {
    assert.equal(eyeAspectRatio(landmarks({ open: 10 })), 10 / 30);
    assert.equal(eyeAspectRatio(landmarks({ open: 3 })), 3 / 30);
    assert.equal(eyeAspectRatio(landmarks({ open: 0 })), 0);
});

test('fingerprints: euclidean distance, plain arrays rounded for JSON', () => {
    const a = new Float32Array(128).fill(0.05);
    const b = new Float32Array(128).fill(0.05);
    b[0] += 0.3;
    assert.ok(Math.abs(descriptorDistance(a, b) - 0.3) < 1e-6);
    assert.equal(descriptorDistance(a, new Float32Array(3)), Infinity);
    assert.equal(descriptorDistance(null, a), Infinity);

    const plain = plainDescriptor(new Float32Array([0.123456789, -1.5]));
    assert.deepEqual(plain, [0.123457, -1.5]);
    assert.ok(Array.isArray(plain));

    const measured = faceMeasures({ landmarks: { positions: landmarks({ noseX: 230 }) }, descriptor: a });
    assert.equal(measured.yaw, 0.3);
    assert.equal(measured.pitch, 0.5);
    assert.equal(measured.descriptor.length, 128);
    assert.equal(faceMeasures({ landmarks: { positions: landmarks() } }).descriptor, null);
});

test('steady landmarks look at the face again in boxes placed by its own eyes', () => {
    // Eye corners at x 130, 160, 240, 270 and y 100: the eyes are 140 apart, centred on 200, 100
    const crops = steadyCrops(landmarks(), 640, 480);
    assert.equal(crops.length, 3);
    for (const { x, y, width, height } of crops) {
        for (const value of [x, y, width, height]) assert.equal(value, Math.round(value));
        assert.ok(x >= 0 && y >= 0 && x + width <= 640 && y + height <= 480);
        assert.ok(Math.abs(x + width / 2 - 200) <= 1, 'centred on the eyes');
        assert.ok(y + height / 2 > 100, 'and below them');
    }
    // A face against the edge is cut to the picture
    for (const { x, y, width, height } of steadyCrops(landmarks(), 240, 180)) {
        assert.ok(x >= 0 && y >= 0 && x + width <= 240 && y + height <= 180);
    }
});

test('steady landmarks are the average of what each box shows, in the picture\'s own places', async () => {
    const picture = { width: 640, height: 480 };
    // Each look finds every point at its box's top left corner, a pixel further right each time
    let looks = 0;
    const faceapi = {
        Rect: class { constructor(x, y, width, height) { Object.assign(this, { x, y, width, height }); } },
        extractFaces: async (source, boxes) => { assert.equal(source, picture); return boxes; },
        nets: { faceLandmark68Net: { detectLandmarks: async (faces) => faces.map(() => ({ positions: Array(68).fill({ x: looks++ % 3, y: 0 }) })) } },
    };
    const points = landmarks();
    const crops = steadyCrops(points, 640, 480);
    const mean = (values) => values.reduce((a, b) => a + b, 0) / values.length;
    const steady = await steadyLandmarks(faceapi, picture, points, 1);
    assert.equal(steady.length, 68);
    assert.ok(Math.abs(steady[10].x - mean(crops.map((c, i) => c.x + i))) < 1e-9);
    assert.ok(Math.abs(steady[10].y - mean(crops.map((c) => c.y))) < 1e-9);
});

test('steady landmarks look as many times over as asked', async () => {
    const points = landmarks();
    const picture = { width: 640, height: 480 };
    for (const rounds of [1, 2]) {
        let looks = 0;
        // Every look finds the face where it is, so each round places the same boxes
        const faceapi = {
            Rect: class { constructor(x, y) { Object.assign(this, { x, y }); } },
            extractFaces: async (source, boxes) => boxes,
            nets: { faceLandmark68Net: { detectLandmarks: async (faces) => faces.map((box) => {
                looks++;
                return { positions: points.map(({ x, y }) => ({ x: x - box.x, y: y - box.y })) };
            }) } },
        };
        const steady = await steadyLandmarks(faceapi, picture, points, rounds);
        assert.equal(looks, 3 * rounds);
        steady.forEach((p, i) => assert.ok(Math.abs(p.x - points[i].x) < 1e-9 && Math.abs(p.y - points[i].y) < 1e-9));
    }
});

test('a face too close to the edge for a second look keeps the landmarks it had', async () => {
    const points = landmarks().map(({ x, y }) => ({ x: x - 1000, y }));
    assert.equal(await steadyLandmarks({}, { width: 640, height: 480 }, points, 1), points);
});

test('the measures take the head turn from the first landmarks, the nod and eyes from the steady ones', () => {
    const measured = faceMeasures({ landmarks: { positions: landmarks({ noseX: 230, open: 3 }) } }, landmarks({ noseX: 200, noseY: 200, open: 10 }));
    assert.equal(measured.yaw, 0.3);
    assert.equal(measured.pitch, 0.625);
    assert.equal(measured.ear, 0.3333);
});

// --- The browser's step tracker ------------------------------------------------------------

const GUIDE = { min_turn: 0.4, max_front_yaw: 0.12, max_blink_yaw: 0.2, max_blink_pitch: 0.05, blink_ear_ratio: 0.85, reopen_ear_ratio: 0.93 };
const sample = (yaw, ear = 0.3, faceCount = 1, pitch = 0.5) => ({ faceCount, yaw, pitch, ear });

/** Feed samples and return the steps a picture was taken for, in order. */
function run(tracker, samples) {
    return runPictures(tracker, samples).map((picture) => picture.step);
}

/** Feed samples and keep the pictures as runChallenge does: some replace the last ones taken. */
function runPictures(tracker, samples) {
    const pictures = [];
    for (const s of samples) {
        const step = tracker.step;
        const { capture, replaces } = tracker.feed(s);
        if (capture) keepPicture(pictures, { step, ...s }, replaces);
    }
    return pictures;
}

/** Past the turn and the front pictures, at the blink step. */
function atBlink({ ear = 0.3, pitch = 0.5 } = {}) {
    const tracker = createTracker({ steps: ['left', 'front', 'blink'], guide: GUIDE }, 2);
    run(tracker, Array(HOLD_SAMPLES).fill(sample(0.6)));
    run(tracker, Array(6).fill(sample(0, ear, 1, pitch)));
    assert.equal(tracker.step, 'blink');
    return tracker;
}

test('takes one picture per turn once it is held, in the challenge order', () => {
    const tracker = createTracker({ steps: ['right', 'left', 'front', 'blink'], guide: GUIDE }, 2);

    // Turning left first does nothing: the challenge asked for right
    assert.deepEqual(run(tracker, Array(5).fill(sample(0.6))), []);
    assert.equal(tracker.step, 'right');

    // A turn has to be held HOLD_SAMPLES samples, and past the guide's turn
    assert.deepEqual(run(tracker, [sample(-0.3), sample(-0.5)]), []);
    assert.deepEqual(run(tracker, Array(HOLD_SAMPLES - 1).fill(sample(-0.5))), ['right']);
    assert.equal(tracker.step, 'left');
    assert.deepEqual(run(tracker, Array(HOLD_SAMPLES).fill(sample(0.5))), ['left']);
    assert.equal(tracker.step, 'front');
});

test('takes the front pictures a few samples apart, then a blink: open, closed, open again', () => {
    const tracker = createTracker({ steps: ['left', 'front', 'blink'], guide: GUIDE }, 3);
    run(tracker, Array(HOLD_SAMPLES).fill(sample(0.6)));

    // Held from the third sample, then every third: 3 pictures in 9 samples
    const front = run(tracker, Array(9).fill(sample(0.05, 0.3)));
    assert.deepEqual(front, ['front', 'front', 'front']);
    assert.equal(tracker.step, 'blink');

    // The open-eyes picture is taken once the head has settled
    assert.deepEqual(run(tracker, Array(OPEN_SAMPLES - 1).fill(sample(0, 0.3))), []);
    assert.deepEqual(run(tracker, [sample(0, 0.3)]), ['blink']);
    assert.equal(tracker.openEyes, 0.3);

    // Looking away pauses the blink; a squint isn't a blink
    assert.deepEqual(run(tracker, [sample(0.5, 0.1)]), []);
    assert.deepEqual(run(tracker, [sample(0, 0.27), sample(0, 0.26)]), []);
    // A light blink, as webcam landmarks see one, is enough: 85% of the open eyes
    assert.deepEqual(run(tracker, [sample(0, 0.255)]), ['blink']);
    assert.equal(tracker.done, false);
    assert.deepEqual(run(tracker, [sample(0, 0.27), sample(0, 0.28)]), ['blink']);
    assert.equal(tracker.done, true);
    assert.equal(tracker.progress, 1);
    assert.equal(tracker.feed(sample(0)).hint, 'done');
});

test('a head that settles after the front pictures can still blink', () => {
    // A real scan: the front pictures were taken as the head came back from the turn (nod 0.32),
    // and it settled at 0.25. Measured against the front pictures, every blink was ignored.
    const tracker = atBlink({ ear: 0.32, pitch: 0.32 });
    const settled = (ear) => sample(0.02, ear, 1, 0.25);
    const pictures = runPictures(tracker, [...Array(6).fill(settled(0.3)), settled(0.24), settled(0.3)]);
    assert.deepEqual(pictures.map((p) => [p.ear, p.pitch]), [[0.3, 0.25], [0.24, 0.25], [0.3, 0.25]]);
    assert.equal(tracker.done, true);
});

test('a head that moves to a new place and stays there takes the open-eyes picture again', () => {
    const tracker = atBlink();
    const pictures = runPictures(tracker, [
        ...Array(OPEN_SAMPLES).fill(sample(0, 0.3, 1, 0.5)),
        ...Array(OPEN_SAMPLES).fill(sample(0, 0.31, 1, 0.4)),
        sample(0, 0.2, 1, 0.4), sample(0, 0.31, 1, 0.4),
    ]);
    // Three pictures, all with the head where it ended up: the first one was replaced
    assert.deepEqual(pictures.map((p) => [p.ear, p.pitch]), [[0.31, 0.4], [0.2, 0.4], [0.31, 0.4]]);
    assert.equal(tracker.done, true);
});

test('an open-eyes picture taken mid-blink is taken again once the eyes are open', () => {
    const tracker = atBlink();
    const pictures = runPictures(tracker, [
        ...Array(OPEN_SAMPLES).fill(sample(0, 0.22)), // eyes shut as the step began
        ...Array(OPEN_SAMPLES).fill(sample(0, 0.3)),
        sample(0, 0.22), sample(0, 0.3),
    ]);
    assert.deepEqual(pictures.map((p) => p.ear), [0.3, 0.22, 0.3]);
    assert.equal(tracker.done, true);
});

test('the closed-eyes picture is the one with the eyes most shut', () => {
    const tracker = atBlink();
    const pictures = runPictures(tracker, [
        ...Array(OPEN_SAMPLES).fill(sample(0, 0.3)),
        sample(0, 0.25), sample(0, 0.21), sample(0, 0.24), sample(0, 0.3),
    ]);
    assert.deepEqual(pictures.map((p) => p.ear), [0.3, 0.21, 0.3]);
});

test('looking down and back up is not a blink: the head must stay as level as with the eyes open', () => {
    const tracker = atBlink();
    assert.deepEqual(run(tracker, Array(OPEN_SAMPLES).fill(sample(0, 0.3))), ['blink'], 'the open-eyes picture');
    assert.equal(tracker.openPitch, 0.5);

    // Nodding down, then up: the eyes read narrower, but the head moved, so no picture
    for (const pitch of [0.58, 0.42]) {
        assert.deepEqual(tracker.feed(sample(0, 0.15, 1, pitch)), { capture: false, hint: 'face_camera' });
    }
    run(tracker, Array(5).fill(sample(0, 0.3)));
    assert.equal(tracker.done, false);

    // A blink with the head level still counts, within the guide's small allowance
    assert.deepEqual(run(tracker, [sample(0, 0.15, 1, 0.53), sample(0, 0.3, 1, 0.48)]), ['blink', 'blink']);
    assert.equal(tracker.done, true);
});

test('a nod while the eyes are shut starts the blink over', () => {
    const tracker = atBlink();
    run(tracker, Array(OPEN_SAMPLES).fill(sample(0, 0.3)));
    run(tracker, [sample(0, 0.2)]);
    run(tracker, [sample(0, 0.15, 1, 0.6)]);
    // The eyes open again after the nod: that is not the end of a blink
    run(tracker, [sample(0, 0.3)]);
    assert.equal(tracker.done, false);
});

test('the blink step looks as often as the detector can, so a short blink is not missed', () => {
    for (const step of ['left', 'right', 'front']) {
        assert.deepEqual(livePace(step), { inputSize: LIVE_INPUT_SIZE, waitMs: SAMPLE_MS }, step);
    }
    const blink = livePace('blink');
    assert.equal(blink.waitMs, 0);
    assert.ok(blink.inputSize < LIVE_INPUT_SIZE, 'a front-facing face needs no large detector input');
    assert.equal(blink.inputSize % 32, 0, 'the tiny detector takes multiples of 32');
});

test('a held-up photo never blinks, so the scan never finishes', () => {
    const tracker = createTracker({ steps: ['left', 'front', 'blink'], guide: GUIDE }, 2);
    run(tracker, Array(HOLD_SAMPLES).fill(sample(0.6)));
    run(tracker, Array(6).fill(sample(0, 0.3)));
    assert.equal(tracker.step, 'blink');

    // The landmarks wobble a few percent on a still picture
    const wobble = [0, 0.012, -0.01, 0.006, -0.012, 0.003, -0.007];
    const still = runPictures(tracker, Array.from({ length: 200 }, (_, i) => sample(0, 0.3 + wobble[i % 7], 1, 0.5 + wobble[(i * 3) % 7])));
    assert.ok(still.every((p) => p.step === 'blink') && still.length <= 1);
    assert.equal(tracker.done, false);

    const taken = run(tracker, Array(200).fill(sample(0, 0.3)));
    assert.ok(taken.length <= 1, 'no more than the open-eyes picture');
    assert.equal(tracker.done, false);
});

test('nobody or two people in view stops the scan and says why', () => {
    const tracker = createTracker({ steps: ['left', 'front', 'blink'], guide: GUIDE }, 2);
    assert.deepEqual(tracker.feed(sample(0.6, 0.3, 0)), { capture: false, hint: 'no_face' });
    assert.deepEqual(tracker.feed(sample(0.6, 0.3, 2)), { capture: false, hint: 'many_faces' });
    // A held turn interrupted by a second face starts over
    tracker.feed(sample(0.6));
    tracker.feed(sample(0.6, 0.3, 2));
    assert.equal(tracker.feed(sample(0.6)).capture, false);
    assert.equal(tracker.feed(sample(0.6)).capture, true);

    for (const hint of ['no_face', 'many_faces', 'left', 'right', 'front', 'blink', 'face_camera', 'done']) {
        assert.ok(HINTS[hint], hint);
    }
});

test('takes as many pictures per step as the server accepts (App\\Support\\FaceLiveness::FRAMES_PER_STEP)', () => {
    const php = readFileSync(new URL('../../app/Support/FaceLiveness.php', import.meta.url), 'utf8');
    const limits = Object.fromEntries([...php.matchAll(/self::(LEFT|RIGHT|FRONT|BLINK) => \[(\d+), (\d+)\]/g)]
        .map((m) => [m[1].toLowerCase(), [Number(m[2]), Number(m[3])]]));
    assert.deepEqual(Object.keys(limits).sort(), ['blink', 'front', 'left', 'right']);

    for (const frontPictures of [2, 3]) { // the lab page takes 2, the enrollment page 3
        const tracker = createTracker({ steps: ['right', 'left', 'front', 'blink'], guide: GUIDE }, frontPictures);
        const taken = run(tracker, [
            ...Array(HOLD_SAMPLES).fill(sample(-0.6)),
            ...Array(HOLD_SAMPLES).fill(sample(0.6)),
            ...Array(15 + OPEN_SAMPLES).fill(sample(0, 0.3)),
            sample(0, 0.1), sample(0, 0.3),
        ]);
        const counts = taken.reduce((c, step) => ({ ...c, [step]: (c[step] ?? 0) + 1 }), {});
        for (const [step, count] of Object.entries(counts)) {
            assert.ok(count >= limits[step][0] && count <= limits[step][1], `${step}: ${count} pictures`);
        }
        assert.equal(tracker.done, true);
    }

    // The browser's targets come from the server (FaceLiveness::guide) and must be past its limits
    const constant = (name) => Number(php.match(new RegExp(`const ${name} = ([\\d.]+);`))[1]);
    assert.ok(GUIDE.min_turn > constant('MIN_TURN'));
    assert.ok(GUIDE.max_front_yaw < constant('MAX_FRONT_YAW'));
    assert.ok(GUIDE.max_blink_pitch < constant('MAX_BLINK_PITCH'));
});

// --- The HTTP handler ----------------------------------------------------------------------

const JPEG = Buffer.from([0xFF, 0xD8, 0xFF, 0xE0, 0, 0]);
const MEASURES = { faceCount: 1, lowLight: false, yaw: 0.1, pitch: 0.5, ear: 0.3, descriptor: Array(128).fill(0.05) };

function call(options = {}) {
    const { method = 'POST', auth = 'Bearer s3cret', body = { frames: [JPEG.toString('base64')] }, analyze } = options;
    const secret = 'secret' in options ? options.secret : 's3cret';
    const calls = [];
    const handle = createAnalyzeHandler({
        secret: () => secret,
        analyze: analyze ?? (async (bytes) => { calls.push(bytes); return MEASURES; }),
        isUnreadable: (error) => error instanceof UnreadablePicture,
    });
    const request = new Request('https://example.test/api/face-analyze', {
        method,
        headers: { ...(auth ? { Authorization: auth } : {}), 'Content-Type': 'application/json' },
        body: method === 'POST' ? (typeof body === 'string' ? body : JSON.stringify(body)) : undefined,
    });
    return handle(request).then(async (response) => ({ status: response.status, body: await response.json(), calls }));
}

test('measures each picture in order for a caller with the secret', async () => {
    const result = await call({ body: { frames: [JPEG.toString('base64'), Buffer.concat([JPEG, Buffer.from([1])]).toString('base64')] } });
    assert.equal(result.status, 200);
    assert.equal(result.body.frames.length, 2);
    assert.deepEqual(result.body.frames[0], { face_count: 1, low_light: false, yaw: 0.1, pitch: 0.5, ear: 0.3, descriptor: MEASURES.descriptor });
    assert.deepEqual([...result.calls[1]], [...JPEG, 1]);
});

test('refuses callers without the secret, and everyone while none is set', async () => {
    for (const auth of [null, 'Bearer wrong', 's3cret']) {
        const result = await call({ auth });
        assert.equal(result.status, 401, String(auth));
        assert.equal(result.calls.length, 0);
    }
    assert.equal((await call({ secret: undefined, auth: 'Bearer ' })).status, 503);
    assert.equal((await call({ method: 'GET' })).status, 405);
});

test('accepts only a list of a few JPEGs of camera-picture size', async () => {
    assert.equal((await call({ body: 'not json' })).status, 400);
    assert.equal((await call({ body: { frames: [] } })).status, 400);
    assert.equal((await call({ body: { frames: [1] } })).status, 400);
    assert.equal((await call({ body: { pictures: [JPEG.toString('base64')] } })).status, 400);
    assert.equal((await call({ body: { frames: Array(MAX_FRAMES + 1).fill(JPEG.toString('base64')) } })).status, 400);
    assert.equal((await call({ body: { frames: [Buffer.from('GIF89a').toString('base64')] } })).status, 415);
    assert.equal((await call({ body: { frames: [Buffer.concat([JPEG, Buffer.alloc(MAX_FRAME_BYTES)]).toString('base64')] } })).status, 413);
});

test('reports an undecodable picture and an analyzer failure apart', async () => {
    assert.equal((await call({ analyze: async () => { throw new UnreadablePicture('bad'); } })).status, 422);

    const original = console.error;
    console.error = () => {};
    try {
        const failed = await call({ analyze: async () => { throw new Error('wasm crashed'); } });
        assert.equal(failed.status, 500);
        assert.deepEqual(failed.body, { error: 'analysis_failed' });
    } finally {
        console.error = original;
    }
});

test('the face scan function ships with its models and route, and the face count keeps its own', () => {
    const vercel = JSON.parse(readFileSync(new URL('../../vercel.json', import.meta.url), 'utf8'));
    const analyze = vercel.functions['api/face-analyze.js'].includeFiles;
    for (const file of ['ssd_mobilenetv1_', 'face_landmark_68_model', 'face_recognition_model', 'public/js/face-metrics.js', 'tfjs-backend-wasm']) {
        assert.ok(analyze.includes(file), file);
    }
    const count = vercel.functions['api/face-count.js'].includeFiles;
    assert.ok(count.includes('ssd_mobilenetv1_') && count.includes('tiny_face_detector_'));
    assert.ok(vercel.routes.some((r) => r.src === '/api/face-analyze' && r.dest === '/api/face-analyze'));

    for (const model of ['face_landmark_68_model', 'face_recognition_model']) {
        const manifest = JSON.parse(readFileSync(new URL(`../../public/models/${model}-weights_manifest.json`, import.meta.url), 'utf8'));
        for (const path of manifest.flatMap((group) => group.paths)) {
            assert.ok(readFileSync(new URL(`../../public/models/${path}`, import.meta.url)).length > 0, path);
        }
    }
});

// --- The analyzer on real JPEGs -------------------------------------------------------------

test('picks the student\'s face the way countFaces() does', () => {
    const face = (width, score) => ({ detection: { box: { width, height: width }, score } });
    const big = face(200, 0.3);
    const sure = face(120, 0.9);
    assert.equal(mainFace([face(50, 0.9), sure, big]), sure, 'the largest confident face');
    assert.equal(mainFace([face(50, 0.2), big]), big, 'else the largest');
    assert.equal(mainFace([]), null);
    assert.deepEqual(NETS, ['ssdMobilenetv1', 'faceLandmark68Net', 'faceRecognitionNet']);
});

test('measures no face in the faceless test pictures', { timeout: 120_000 }, async () => {
    for (const name of ['camera-frame', 'blank-camera-frame']) {
        const measured = await analyzeJpeg(fixture(name));
        assert.deepEqual(measured, { faceCount: 0, lowLight: false, yaw: null, pitch: null, ear: null, descriptor: null }, name);
    }
    await assert.rejects(analyzeJpeg(Buffer.from([0xFF, 0xD8, 0xFF, 0x00])), UnreadablePicture);
});

test('a face the plain picture misses is looked for again in a lifted picture, and a brightened one in a dim room', () => {
    const picture = { width: 2, height: 1, data: new Uint8ClampedArray([90, 90, 90, 255, 110, 110, 110, 255]) };
    const names = (lowLight) => detectionPasses(picture, lowLight).map((pass) => pass.name);
    assert.deepEqual(names(false), ['plain', 'enhanced']);
    assert.deepEqual(names(true), ['plain', 'enhanced', 'brightened']);

    // The same passes and thresholds as the lab's server face count (lib/face-count/detector.js)
    const passes = Object.fromEntries(detectionPasses(picture, true).map((pass) => [pass.name, pass]));
    assert.equal(passes.plain.picture(), picture);
    assert.equal(passes.plain.minConfidence, 0.15);
    assert.equal(passes.enhanced.minConfidence, 0.2);
    assert.equal(passes.brightened.minConfidence, 0.4);
    for (const name of ['enhanced', 'brightened']) {
        const lifted = passes[name].picture();
        assert.equal(lifted.width, 2);
        assert.notDeepEqual([...lifted.data], [...picture.data], `${name} is a changed copy`);
        assert.deepEqual([...picture.data], [90, 90, 90, 255, 110, 110, 110, 255], 'the plain picture is left as it was');
    }
});

// The repository holds no photos of people. To check the measures on real faces, point
// FACE_VERIFY_SAMPLES at a folder of single-face JPEGs named like `left-*.jpg`, `right-*.jpg`,
// `front-*.jpg` and `closed-*.jpg` (eyes shut), all of one person, and run `npm test`.
test('measures turns, blinks and one person in sample photos, when a folder of them is given', { timeout: 300_000, skip: !process.env.FACE_VERIFY_SAMPLES }, async () => {
    const dir = process.env.FACE_VERIFY_SAMPLES;
    const measured = [];
    for (const name of readdirSync(dir).filter((n) => /^(left|right|front|closed)-.*\.jpe?g$/i.test(n))) {
        const m = await analyzeJpeg(readFileSync(join(dir, name)));
        assert.equal(m.faceCount, 1, name);
        measured.push({ kind: name.split('-')[0].toLowerCase(), name, ...m });
    }
    const fronts = measured.filter((m) => m.kind === 'front');
    const openEyes = fronts.reduce((sum, m) => sum + m.ear, 0) / fronts.length;
    for (const m of measured) {
        if (m.kind === 'left') assert.ok(m.yaw >= 0.3, `${m.name}: ${m.yaw}`);
        if (m.kind === 'right') assert.ok(m.yaw <= -0.3, `${m.name}: ${m.yaw}`);
        if (m.kind === 'front') assert.ok(Math.abs(m.yaw) <= 0.2, `${m.name}: ${m.yaw}`);
        if (m.kind === 'closed') assert.ok(m.ear <= openEyes * 0.88, `${m.name}: ${m.ear} vs ${openEyes}`);
        assert.ok(descriptorDistance(m.descriptor, fronts[0].descriptor) <= 0.7, `${m.name} is the same person`);
    }
});
