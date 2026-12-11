// Measures the pictures of a face scan (enrollment, or the pre-lab check): how many faces each
// shows and, for the student's face, where it is turned and nodded, how open the eyes are and
// its face fingerprint. Laravel judges the scan from these numbers (App\Support\FaceLiveness);
// this side only measures. Same runtime and models folder as the face count (../face-count).
import { CONFIDENT_FACE_SCORE, countFaces } from '../face-count/count-faces.js';
import { averageLuminance, brightened, enhanced, LOW_LIGHT_LUMINANCE } from '../face-count/frames.js';
import {
    BOOSTED_SSD_MIN_CONFIDENCE,
    BRIGHTENED_SSD_MIN_CONFIDENCE,
    decodeJpeg,
    loadNets,
    pictureTensor,
    SSD_MIN_CONFIDENCE,
} from '../face-count/detector.js';
import { faceMeasures, steadyLandmarks } from '../../public/js/face-metrics.js';

export const NETS = ['ssdMobilenetv1', 'faceLandmark68Net', 'faceRecognitionNet'];

/** A still picture can be looked at twice, where the live video has to keep up with a blink. */
const STEADY_ROUNDS = 2;

/** The face the measures are taken from: the one countFaces() treats as the student. */
export function mainFace(faces) {
    const sized = faces.filter((f) => f.detection?.box?.width > 0);
    if (sized.length === 0) return faces[0] ?? null;
    const area = (f) => f.detection.box.width * f.detection.box.height;
    const largest = [...sized].sort((a, b) => area(b) - area(a));
    return largest.find((f) => f.detection.score >= CONFIDENT_FACE_SCORE) ?? largest[0];
}

/**
 * The pictures to look for a face in, in order, each tried only when the ones before found
 * nobody: the picture itself, then lifted, then (in a dim room) brightened. In a dim room a
 * face in the plain picture can score just under the detector's line, and more so with the eyes
 * shut, so a blink picture lost its face and the scan failed. Lightening changes the pixels, not
 * where the landmarks sit, so the head turn, nod and eye openness read the same. The same
 * passes and thresholds as the lab's server face count (countFacesInJpeg).
 *
 * @param {{width: number, height: number, data: Uint8Array|Uint8ClampedArray}} picture RGBA
 * @param {boolean} lowLight
 * @returns {{name: string, picture: () => object, minConfidence: number}[]}
 */
export function detectionPasses(picture, lowLight) {
    const passes = [
        { name: 'plain', picture: () => picture, minConfidence: SSD_MIN_CONFIDENCE },
        { name: 'enhanced', picture: () => enhanced(picture), minConfidence: BOOSTED_SSD_MIN_CONFIDENCE },
    ];
    if (lowLight) {
        passes.push({ name: 'brightened', picture: () => brightened(picture), minConfidence: BRIGHTENED_SSD_MIN_CONFIDENCE });
    }
    return passes;
}

/**
 * @param {Buffer|Uint8Array} bytes A JPEG
 * @returns {Promise<{faceCount: number, lowLight: boolean, yaw: number|null, pitch: number|null, ear: number|null, descriptor: number[]|null}>}
 */
export async function analyzeJpeg(bytes) {
    const picture = decodeJpeg(bytes);
    const { tf, faceapi } = await loadNets(NETS);
    const lowLight = averageLuminance(picture) < LOW_LIGHT_LUMINANCE;

    for (const pass of detectionPasses(picture, lowLight)) {
        const tensor = pictureTensor(tf, pass.picture());
        try {
            const faces = await faceapi
                .detectAllFaces(tensor, new faceapi.SsdMobilenetv1Options({ minConfidence: pass.minConfidence }))
                .withFaceLandmarks()
                .withFaceDescriptors();

            const faceCount = countFaces(faces, picture.width);
            if (faceCount > 0) {
                const face = mainFace(faces);
                const steady = await steadyLandmarks(faceapi, tensor, face.landmarks.positions, STEADY_ROUNDS);
                return { faceCount, lowLight, ...faceMeasures(face, steady) };
            }
        } finally {
            tensor.dispose();
        }
    }

    return { faceCount: 0, lowLight, yaw: null, pitch: null, ear: null, descriptor: null };
}
