// The live face scan in the browser: guides the student through the server's challenge (turn
// the head, face the front, blink) and takes the pictures the server checks
// (App\Support\FaceScan). Used by the face enrollment page and the lab page's camera check.
// Needs window.faceapi (/js/face-api.min.js) and the models in /models.
//
// The browser only guides and takes pictures. It aims past the server's limits (the `guide`
// numbers from the challenge), so the pictures it takes pass on the server, which measures
// them again with its own detector and decides.
import { descriptorDistance, eyeAspectRatio, headPitch, headYaw, plainDescriptor, steadyLandmarks, turnDirection } from './face-metrics.js';

export { descriptorDistance };

/** How often the live video is measured, in milliseconds. */
export const SAMPLE_MS = 120;

/** Samples in a row a pose must hold before a picture is taken. */
export const HOLD_SAMPLES = 2;

/** Samples in a row with the head and eyes still before they count as level and open. */
export const OPEN_SAMPLES = 3;

/** ...and before eyes narrower than in the open-eyes picture count as simply that narrow. */
const NARROW_SAMPLES = 8;

/** The longest side of a picture sent to the server. */
export const PICTURE_WIDTH = 640;

/** Instructions shown for each hint the tracker gives. */
export const HINTS = {
    no_face: 'Move into view of the camera, with your face lit.',
    many_faces: 'Only you should be in view of the camera.',
    left: 'Turn your head slowly to your left.',
    right: 'Turn your head slowly to your right.',
    front: 'Now look straight at the camera.',
    blink: 'Keep looking at the camera and blink once, slowly.',
    face_camera: 'Face the camera with your head level, then blink.',
    done: 'Checking your scan…',
};

const median = (values) => {
    const sorted = [...values].sort((a, b) => a - b);
    return sorted[Math.floor(sorted.length / 2)];
};

/**
 * Follows the student through the challenge's steps, one live sample at a time, and says when
 * to take a picture. No camera or DOM here, so it can be tested on made-up samples.
 *
 * @param {object} challenge
 * @param {string[]} challenge.steps 'left', 'right', 'front', 'blink', in order
 * @param {{min_turn: number, max_front_yaw: number, max_blink_yaw: number, max_blink_pitch: number, blink_ear_ratio: number, reopen_ear_ratio: number}} challenge.guide
 * @param {number} frontPictures Pictures to take facing the front (the server takes 1 to 3)
 */
export function createTracker(challenge, frontPictures = 2) {
    const { steps, guide } = challenge;
    let index = 0;
    let streak = 0;
    let taken = 0;
    let sinceLast = Infinity;
    let openEyes = null;
    let openPitch = null;
    let lowestEar = null;
    let recent = []; // the blink step's last samples facing the camera
    let blinkPhase = 'open'; // open -> waiting -> closed

    /** The middle of the last samples, when there are enough and they hold still. */
    const settled = (samples) => {
        if (recent.length < samples) return null;
        const ears = recent.slice(-samples).map((s) => s.ear);
        const pitches = recent.slice(-samples).map((s) => s.pitch);
        const still = Math.max(...pitches) - Math.min(...pitches) <= guide.max_blink_pitch
            && Math.min(...ears) >= Math.max(...ears) * guide.reopen_ear_ratio;
        return still ? { ear: median(ears), pitch: median(pitches) } : null;
    };

    /** Whether the open-eyes picture no longer shows the head and eyes as they are at rest. */
    const outdated = () => {
        const now = settled(OPEN_SAMPLES);
        if (now && (Math.abs(now.pitch - openPitch) > guide.max_blink_pitch || now.ear * guide.reopen_ear_ratio > openEyes)) return true;
        const narrow = settled(NARROW_SAMPLES);
        return Boolean(narrow) && narrow.ear > openEyes * guide.blink_ear_ratio && narrow.ear < openEyes * guide.reopen_ear_ratio;
    };

    /**
     * Blink: eyes open, then closed, then open again, facing the camera. Looking down or up
     * narrows the eyes in the picture too, so the head must stay as level as in the open-eyes
     * picture. That picture is this step's own, taken with the head at rest: the front ones come
     * straight after a turn, before the head has settled.
     */
    const feedBlink = (sample) => {
        if (Math.abs(sample.yaw) > guide.max_blink_yaw) {
            recent = [];
            if (blinkPhase === 'closed') blinkPhase = 'waiting';
            return { capture: false, hint: 'face_camera' };
        }
        recent = [...recent, sample].slice(-NARROW_SAMPLES);

        if (blinkPhase === 'open' || outdated()) {
            const open = settled(OPEN_SAMPLES);
            if (!open) return { capture: false, hint: 'blink' };
            const replaces = taken;
            openEyes = open.ear;
            openPitch = open.pitch;
            blinkPhase = 'waiting';
            taken = 1;
            return { capture: true, hint: 'blink', replaces };
        }

        if (Math.abs(sample.pitch - openPitch) > guide.max_blink_pitch) {
            if (blinkPhase === 'closed') blinkPhase = 'waiting';
            return { capture: false, hint: 'face_camera' };
        }

        const closed = sample.ear <= openEyes * guide.blink_ear_ratio;
        if (closed && (blinkPhase === 'waiting' || sample.ear < lowestEar)) {
            const replaces = taken - 1;
            blinkPhase = 'closed';
            lowestEar = sample.ear;
            taken = 2;
            return { capture: true, hint: 'blink', replaces };
        }
        if (blinkPhase === 'closed' && sample.ear >= openEyes * guide.reopen_ear_ratio) {
            advance();
            return { capture: true, hint: 'done', replaces: 0 };
        }
        return { capture: false, hint: 'blink' };
    };

    const advance = () => {
        index++;
        streak = 0;
        taken = 0;
        sinceLast = Infinity;
    };

    return {
        get step() { return steps[index] ?? null; },
        get done() { return index >= steps.length; },
        get openEyes() { return openEyes; },
        get openPitch() { return openPitch; },
        /** Share of the steps finished, from 0 to 1. */
        get progress() { return Math.min(1, index / steps.length); },

        /**
         * @param {{faceCount: number, yaw: number, pitch: number, ear: number}} sample
         * @returns {{capture: boolean, hint: string, replaces?: number}} Whether to take a picture
         *   of this very frame, and how many of the last pictures it replaces (keepPicture)
         */
        feed(sample) {
            const step = steps[index];
            if (!step) return { capture: false, hint: 'done' };

            sinceLast++;
            if (sample.faceCount !== 1) {
                streak = 0;
                return { capture: false, hint: sample.faceCount === 0 ? 'no_face' : 'many_faces' };
            }

            if (step === 'left' || step === 'right') {
                streak = turnDirection(sample.yaw, guide.min_turn) === step ? streak + 1 : 0;
                if (streak >= HOLD_SAMPLES) {
                    advance();
                    return { capture: true, hint: step };
                }
                return { capture: false, hint: step };
            }

            if (step === 'front') {
                streak = Math.abs(sample.yaw) <= guide.max_front_yaw ? streak + 1 : 0;
                // Pictures a few samples apart, so they aren't the same instant
                if (streak >= HOLD_SAMPLES + 1 && sinceLast >= 3) {
                    taken++;
                    sinceLast = 0;
                    if (taken >= frontPictures) advance();
                    return { capture: true, hint: 'front' };
                }
                return { capture: false, hint: 'front' };
            }

            return feedBlink(sample);
        },
    };
}

/** Add a picture to the ones taken, in place of the last `replaces` of them. */
export function keepPicture(pictures, picture, replaces = 0) {
    pictures.splice(pictures.length - replaces, replaces, picture);
}

/** Load the models a scan needs; the fingerprint model too when the page matches faces itself. */
export async function loadModels({ descriptors = false } = {}) {
    const nets = window.faceapi.nets;
    const wanted = [nets.tinyFaceDetector, nets.faceLandmark68Net];
    if (descriptors) wanted.push(nets.ssdMobilenetv1, nets.faceRecognitionNet);
    await Promise.all(wanted.filter((net) => !net.isLoaded).map((net) => net.loadFromUri('/models')));
}

/** The student's face among detections: the largest confident one, else the largest. */
function mainFace(faces) {
    const area = (f) => f.detection.box.width * f.detection.box.height;
    const sorted = [...faces].sort((a, b) => area(b) - area(a));
    return sorted.find((f) => f.detection.score >= 0.5) ?? sorted[0];
}

/** Faces a detector this sure of, or the student's own: a second unsure box isn't a person. */
function faceCount(faces) {
    if (faces.length <= 1) return faces.length;
    return Math.max(1, faces.filter((f) => f.detection.score >= 0.5).length);
}

/** Draw the current video frame on a canvas at most PICTURE_WIDTH wide. */
export function drawFrame(video, canvas) {
    const width = video.videoWidth || PICTURE_WIDTH;
    const height = video.videoHeight || Math.round(PICTURE_WIDTH * 0.75);
    const scale = Math.min(1, PICTURE_WIDTH / width);
    canvas.width = Math.round(width * scale);
    canvas.height = Math.round(height * scale);
    canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
    return canvas;
}

// The fast detector, set loose enough to keep a turned head: on face-api's sample faces it
// found 19 of 21 at these settings and 16 of 21 at 320 px / 0.4, missing mostly turned ones.
// A loose second box doesn't count as a person (faceCount).
export const LIVE_INPUT_SIZE = 416;
export const LIVE_SCORE_THRESHOLD = 0.2;

// A blink lasts 100-400 ms, shorter than one look at 416 px on a slow laptop. The blink step
// faces the front, where a smaller input still finds the face, so it looks faster and without
// waiting between looks.
export const BLINK_INPUT_SIZE = 320;

/** How the live video is looked at during a step: detector input size and wait between looks. */
export function livePace(step) {
    return step === 'blink'
        ? { inputSize: BLINK_INPUT_SIZE, waitMs: 0 }
        : { inputSize: LIVE_INPUT_SIZE, waitMs: SAMPLE_MS };
}

async function measure(canvas, inputSize, step) {
    const faceapi = window.faceapi;
    const faces = await faceapi
        .detectAllFaces(canvas, new faceapi.TinyFaceDetectorOptions({ inputSize, scoreThreshold: LIVE_SCORE_THRESHOLD }))
        .withFaceLandmarks();
    if (faces.length === 0) return { faceCount: 0, yaw: 0, pitch: 0, ear: 0 };
    const points = mainFace(faces).landmarks.positions;
    const steady = step === 'blink' ? await steadyLandmarks(faceapi, canvas, points, 1) : points;
    return { faceCount: faceCount(faces), yaw: headYaw(points), pitch: headPitch(steady), ear: eyeAspectRatio(steady) };
}

/** The fingerprint of the one face in a picture, or null. */
export async function pictureDescriptor(source) {
    const faceapi = window.faceapi;
    const face = await faceapi
        .detectSingleFace(source, new faceapi.SsdMobilenetv1Options({ minConfidence: 0.3 }))
        .withFaceLandmarks()
        .withFaceDescriptor();
    return face ? plainDescriptor(face.descriptor) : null;
}

const loadImage = (src) => new Promise((resolve, reject) => {
    const image = new Image();
    image.onload = () => resolve(image);
    image.onerror = reject;
    image.src = src;
});

/**
 * Run a challenge on the live video. Resolves with the pictures to send as
 * `face_scan.frames`, or rejects with an Error whose `code` is 'timeout' or 'cancelled'.
 *
 * @param {object} options
 * @param {HTMLVideoElement} options.video A playing camera stream
 * @param {object} options.challenge From the server's challenge endpoint
 * @param {number} [options.frontPictures]
 * @param {boolean} [options.withDescriptors] Add the browser's own fingerprints (the lab check
 *   falls back on them when the server can't measure); needs loadModels({descriptors: true})
 * @param {(hint: string, step: string|null, progress: number) => void} [options.onHint]
 * @param {AbortSignal} [options.signal]
 */
export async function runChallenge({ video, challenge, frontPictures = 2, withDescriptors = false, onHint = () => {}, signal }) {
    const tracker = createTracker(challenge, frontPictures);
    const canvas = document.createElement('canvas');
    const frames = [];
    // Leave the server time to receive the pictures before the challenge runs out
    const deadline = Date.now() + Math.max(10, challenge.expires_in - 15) * 1000;

    while (!tracker.done) {
        if (signal?.aborted) throw Object.assign(new Error('Scan cancelled.'), { code: 'cancelled' });
        if (Date.now() > deadline) throw Object.assign(new Error('The face scan timed out.'), { code: 'timeout' });

        const started = Date.now();
        const step = tracker.step;
        const pace = livePace(step);
        drawFrame(video, canvas);
        const sample = await measure(canvas, pace.inputSize, step);
        const { capture, hint, replaces } = tracker.feed(sample);
        if (capture) {
            keepPicture(frames, {
                step,
                image_base64: canvas.toDataURL('image/jpeg', 0.8),
                measures: { face_count: 1, yaw: round(sample.yaw), pitch: round(sample.pitch), ear: round(sample.ear), descriptor: null },
            }, replaces);
        }
        onHint(hint, tracker.step, tracker.progress);

        await new Promise((resolve) => setTimeout(resolve, Math.max(0, pace.waitMs - (Date.now() - started))));
    }

    if (withDescriptors) {
        for (const frame of frames) {
            frame.measures.descriptor = await pictureDescriptor(await loadImage(frame.image_base64));
        }
    }

    return frames;
}

/**
 * One look at the live video for the in-lab face check: how many faces, and the fingerprint
 * and picture of the student's when there is exactly one.
 */
export async function liveFace(video) {
    const canvas = drawFrame(video, document.createElement('canvas'));
    const faceapi = window.faceapi;
    const faces = await faceapi
        .detectAllFaces(canvas, new faceapi.SsdMobilenetv1Options({ minConfidence: 0.3 }))
        .withFaceLandmarks()
        .withFaceDescriptors();
    if (faces.length !== 1) return { faceCount: faces.length, descriptor: null, image_base64: null };
    return {
        faceCount: 1,
        descriptor: plainDescriptor(faces[0].descriptor),
        image_base64: canvas.toDataURL('image/jpeg', 0.7),
    };
}

const round = (value) => Math.round(value * 1e4) / 1e4;
