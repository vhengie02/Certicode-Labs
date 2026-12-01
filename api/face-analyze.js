// Vercel Node function: measures the pictures of a face scan (enrollment at sign-up, or the
// pre-lab check), so Laravel can check the scan was live and match the face
// (App\Support\FaceAnalyzer, App\Support\FaceLiveness). Laravel runs on the PHP runtime, which
// can't decode images; this runs beside it, like api/face-count.js. Callers need
// FACE_ANALYZE_SECRET (or FACE_COUNT_SECRET when that isn't set); without one, every call is refused.
import { UnreadablePicture } from '../lib/face-count/detector.js';
import { analyzeJpeg } from '../lib/face-verify/analyzer.js';
import { createAnalyzeHandler } from '../lib/face-verify/handler.js';

const handle = createAnalyzeHandler({
    secret: () => process.env.FACE_ANALYZE_SECRET || process.env.FACE_COUNT_SECRET,
    analyze: analyzeJpeg,
    isUnreadable: (error) => error instanceof UnreadablePicture,
});

export default {
    fetch: handle,
};
