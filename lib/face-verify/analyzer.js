// Measures the pictures of a face scan (enrollment, or the pre-lab check): how many faces each
// shows and, for the student's face, where it is turned, how open the eyes are and its face
// fingerprint. Laravel judges the scan from these numbers (App\Support\FaceLiveness); this
// side only measures. Same runtime and models folder as the face count (../face-count).
import { CONFIDENT_FACE_SCORE, countFaces } from '../face-count/count-faces.js';
import { averageLuminance, LOW_LIGHT_LUMINANCE } from '../face-count/frames.js';
import { decodeJpeg, loadNets, pictureTensor, SSD_MIN_CONFIDENCE } from '../face-count/detector.js';
import { faceMeasures } from '../../public/js/face-metrics.js';

export const NETS = ['ssdMobilenetv1', 'faceLandmark68Net', 'faceRecognitionNet'];

/** The face the measures are taken from: the one countFaces() treats as the student. */
export function mainFace(faces) {
    const sized = faces.filter((f) => f.detection?.box?.width > 0);
    if (sized.length === 0) return faces[0] ?? null;
    const area = (f) => f.detection.box.width * f.detection.box.height;
    const largest = [...sized].sort((a, b) => area(b) - area(a));
    return largest.find((f) => f.detection.score >= CONFIDENT_FACE_SCORE) ?? largest[0];
}

/**
 * @param {Buffer|Uint8Array} bytes A JPEG
 * @returns {Promise<{faceCount: number, lowLight: boolean, yaw: number|null, ear: number|null, descriptor: number[]|null}>}
 */
export async function analyzeJpeg(bytes) {
    const picture = decodeJpeg(bytes);
    const { tf, faceapi } = await loadNets(NETS);

    const tensor = pictureTensor(tf, picture);
    let faces;
    try {
        faces = await faceapi
            .detectAllFaces(tensor, new faceapi.SsdMobilenetv1Options({ minConfidence: SSD_MIN_CONFIDENCE }))
            .withFaceLandmarks()
            .withFaceDescriptors();
    } finally {
        tensor.dispose();
    }

    const faceCount = countFaces(faces, picture.width);
    const lowLight = averageLuminance(picture) < LOW_LIGHT_LUMINANCE;
    const face = faceCount > 0 ? mainFace(faces) : null;

    return {
        faceCount,
        lowLight,
        ...(face ? faceMeasures(face) : { yaw: null, ear: null, descriptor: null }),
    };
}
