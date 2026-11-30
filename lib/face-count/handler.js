// The HTTP side of api/face-count.js, kept apart from the detector so tests can run it with a
// stand-in. Laravel POSTs the camera-check JPEG as the raw body with
// `Authorization: Bearer <FACE_COUNT_SECRET>` and gets back `{"face_count": n, "low_light": b}`.
import { createHash, timingSafeEqual } from 'node:crypto';

/** Larger than any picture the server keeps (WebcamSnapshot::MAX_BYTES is 300 KB). */
export const MAX_BODY_BYTES = 512 * 1024;

export const json = (status, body) => new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' },
});

/** Compare secrets in constant time; hashing first makes the lengths equal. */
function sameSecret(given, expected) {
    const a = createHash('sha256').update(given).digest();
    const b = createHash('sha256').update(expected).digest();
    return timingSafeEqual(a, b);
}

/** Whether bytes start like a JPEG. */
export const isJpeg = (bytes) => bytes.length >= 3 && bytes[0] === 0xFF && bytes[1] === 0xD8 && bytes[2] === 0xFF;

/**
 * The refusal for a request that isn't a POST from a caller with the shared secret, or null
 * when it may go ahead. Also used by the face scan function (lib/face-verify/handler.js).
 *
 * @param {Request} request
 * @param {string|undefined} expected The shared secret
 */
export function refusal(request, expected) {
    if (request.method !== 'POST') {
        return json(405, { error: 'method_not_allowed' });
    }

    // No secret configured means nobody may call it, never that everybody may
    if (!expected) {
        return json(503, { error: 'not_configured' });
    }

    const header = request.headers.get('authorization') || '';
    const given = header.startsWith('Bearer ') ? header.slice(7) : '';
    if (!given || !sameSecret(given, expected)) {
        return json(401, { error: 'unauthorized' });
    }

    return null;
}

/**
 * @param {object} deps
 * @param {() => (string|undefined)} deps.secret The shared secret, read per request from the environment
 * @param {(jpeg: Buffer) => Promise<{faceCount: number, lowLight: boolean}>} deps.count
 * @param {Function} deps.isUnreadable Whether an error from `count` means a bad picture
 */
export function createHandler({ secret, count, isUnreadable = () => false }) {
    return async function handle(request) {
        const refused = refusal(request, secret());
        if (refused) {
            return refused;
        }

        const declared = Number(request.headers.get('content-length') || 0);
        if (declared > MAX_BODY_BYTES) {
            return json(413, { error: 'too_large' });
        }

        const body = Buffer.from(await request.arrayBuffer());
        if (body.length > MAX_BODY_BYTES) {
            return json(413, { error: 'too_large' });
        }
        if (!isJpeg(body)) {
            return json(415, { error: 'not_jpeg' });
        }

        try {
            const { faceCount, lowLight } = await count(body);
            return json(200, { face_count: faceCount, low_light: lowLight });
        } catch (error) {
            if (isUnreadable(error)) {
                return json(422, { error: 'unreadable' });
            }
            console.error('face-count failed:', error);
            return json(500, { error: 'detection_failed' });
        }
    };
}
