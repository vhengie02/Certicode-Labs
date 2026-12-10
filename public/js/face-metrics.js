// Head turn, eye openness and face-fingerprint distance from face-api.js results. One copy for
// both sides: the face scan pages (public/js/face-challenge.js) use it to guide the student, and
// the server analyzer (lib/face-verify/analyzer.js) uses it to measure the pictures that Laravel
// judges (App\Support\FaceLiveness). An ES module, so the browser and Node load the same file.

// Points of the 68-point landmark layout (iBUG 300-W). 0 and 16 are the ends of the jaw line,
// 8 is the chin, 30 is the tip of the nose, 36-41 and 42-47 go round each eye from its outer
// corner.
const JAW_START = 0;
const JAW_END = 16;
const CHIN = 8;
const NOSE_TIP = 30;
const EYES = [[36, 37, 38, 39, 40, 41], [42, 43, 44, 45, 46, 47]];
const EYE_CORNERS = [36, 39, 42, 45];

/** Length of a face fingerprint (face-api.js FaceRecognitionNet). */
export const DESCRIPTOR_LENGTH = 128;

const between = (a, b) => Math.hypot(a.x - b.x, a.y - b.y);

/**
 * How far the head is turned, from -1 to 1, where 0 faces the camera: the nose tip's place
 * between the two ends of the jaw line. Positive means the nose moved toward the right of the
 * picture. Camera pictures aren't mirrored, so that is the student's own left.
 *
 * @param {{x: number, y: number}[]} points The 68 landmark positions
 */
export function headYaw(points) {
    const start = points[JAW_START];
    const end = points[JAW_END];
    const nose = points[NOSE_TIP];
    const width = end.x - start.x;
    if (!(width > 0)) return 0;
    const yaw = ((nose.x - start.x) / width - 0.5) * 2;
    return Math.max(-1, Math.min(1, yaw));
}

/**
 * How far the head is nodded, from 0 to 1: the nose tip's place between the line of the eye
 * corners and the chin. Looking down brings the nose tip toward the chin (higher), looking up
 * brings it toward the eyes (lower). It means something only next to the same face's own value
 * facing the camera, about 0.3 to 0.5. The eye corners, unlike the lids, stay put in a blink.
 *
 * @param {{x: number, y: number}[]} points The 68 landmark positions
 */
export function headPitch(points) {
    const eyeLine = EYE_CORNERS.reduce((sum, i) => sum + points[i].y, 0) / EYE_CORNERS.length;
    const height = points[CHIN].y - eyeLine;
    if (!(height > 0)) return 0;
    const pitch = (points[NOSE_TIP].y - eyeLine) / height;
    return Math.max(0, Math.min(1, pitch));
}

/** 'left' or 'right' (the student's own side) once the head is turned at least minTurn. */
export function turnDirection(yaw, minTurn) {
    if (yaw >= minTurn) return 'left';
    if (yaw <= -minTurn) return 'right';
    return null;
}

/**
 * Eye aspect ratio, averaged over both eyes: the eye's height over its width. About 0.3 for an
 * open eye, falling as the eye closes. The scale of the face cancels out.
 *
 * @param {{x: number, y: number}[]} points The 68 landmark positions
 */
export function eyeAspectRatio(points) {
    const ratios = EYES.map((eye) => {
        const [outer, topOuter, topInner, inner, bottomInner, bottomOuter] = eye.map((i) => points[i]);
        const width = between(outer, inner);
        if (!(width > 0)) return 0;
        return (between(topOuter, bottomOuter) + between(topInner, bottomInner)) / (2 * width);
    });
    return (ratios[0] + ratios[1]) / 2;
}

/** Euclidean distance between two face fingerprints: under about 0.6 is the same person. */
export function descriptorDistance(a, b) {
    if (!a || !b || a.length !== b.length) return Infinity;
    let sum = 0;
    for (let i = 0; i < a.length; i++) {
        const d = a[i] - b[i];
        sum += d * d;
    }
    return Math.sqrt(sum);
}

/** A face fingerprint as a plain array of numbers rounded to 6 places, for JSON. */
export function plainDescriptor(descriptor) {
    return Array.from(descriptor, (v) => Math.round(v * 1e6) / 1e6);
}

/**
 * The measures kept for one face: where it is turned and nodded, how open its eyes are, and its
 * fingerprint when there is one.
 *
 * @param {{landmarks: {positions: {x: number, y: number}[]}, descriptor?: Float32Array}} face
 */
export function faceMeasures(face) {
    const points = face.landmarks.positions;
    return {
        yaw: Math.round(headYaw(points) * 1e4) / 1e4,
        pitch: Math.round(headPitch(points) * 1e4) / 1e4,
        ear: Math.round(eyeAspectRatio(points) * 1e4) / 1e4,
        descriptor: face.descriptor ? plainDescriptor(face.descriptor) : null,
    };
}
