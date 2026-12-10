// The HTTP side of api/face-analyze.js, kept apart from the analyzer so tests can run it with a
// stand-in. Laravel (App\Support\FaceAnalyzer) POSTs `{"frames": ["<base64 JPEG>", ...]}` with
// `Authorization: Bearer <secret>` and gets back one measure per picture, in order:
// `{"frames": [{"face_count", "low_light", "yaw", "pitch", "ear", "descriptor"}]}`.
import { isJpeg, json, refusal } from '../face-count/handler.js';

/** A scan sends up to 8 pictures (App\Support\FaceLiveness); room for a few more. */
export const MAX_FRAMES = 10;

/** Same cap as one camera-check picture (WebcamSnapshot::MAX_BYTES is 300 KB). */
export const MAX_FRAME_BYTES = 300 * 1024;

/** Under Vercel's 4.5 MB request limit, and room for MAX_FRAMES pictures in base64. */
export const MAX_BODY_BYTES = 4 * 1024 * 1024;

/**
 * @param {object} deps
 * @param {() => (string|undefined)} deps.secret The shared secret, read per request from the environment
 * @param {(jpeg: Buffer) => Promise<{faceCount: number, lowLight: boolean, yaw: number|null, pitch: number|null, ear: number|null, descriptor: number[]|null}>} deps.analyze
 * @param {Function} deps.isUnreadable Whether an error from `analyze` means a bad picture
 */
export function createAnalyzeHandler({ secret, analyze, isUnreadable = () => false }) {
    return async function handle(request) {
        const refused = refusal(request, secret());
        if (refused) {
            return refused;
        }

        if (Number(request.headers.get('content-length') || 0) > MAX_BODY_BYTES) {
            return json(413, { error: 'too_large' });
        }

        const text = await request.text();
        if (text.length > MAX_BODY_BYTES) {
            return json(413, { error: 'too_large' });
        }

        let frames;
        try {
            frames = JSON.parse(text).frames;
        } catch {
            return json(400, { error: 'bad_request' });
        }
        if (!Array.isArray(frames) || frames.length === 0 || frames.length > MAX_FRAMES || frames.some((f) => typeof f !== 'string')) {
            return json(400, { error: 'bad_request' });
        }

        const pictures = frames.map((frame) => Buffer.from(frame, 'base64'));
        if (pictures.some((bytes) => bytes.length > MAX_FRAME_BYTES)) {
            return json(413, { error: 'too_large' });
        }
        if (!pictures.every(isJpeg)) {
            return json(415, { error: 'not_jpeg' });
        }

        try {
            const measured = [];
            // One at a time: each picture holds a few tensors, and the function's memory is small
            for (const bytes of pictures) {
                const { faceCount, lowLight, yaw, pitch, ear, descriptor } = await analyze(bytes);
                measured.push({ face_count: faceCount, low_light: lowLight, yaw, pitch, ear, descriptor });
            }
            return json(200, { frames: measured });
        } catch (error) {
            if (isUnreadable(error)) {
                return json(422, { error: 'unreadable' });
            }
            console.error('face-analyze failed:', error);
            return json(500, { error: 'analysis_failed' });
        }
    };
}
