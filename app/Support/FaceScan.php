<?php

namespace App\Support;

use App\Models\FaceEnrollment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A live face scan, checked on the server: the enrollment at sign-up and the pre-lab camera
 * check both run one.
 *
 * 1. The server hands out a challenge (issueChallenge): the head turns to make, in an order it
 *    picks, then face the front and blink. It lasts CHALLENGE_TTL_SECONDS and works once.
 * 2. The page guides the student through it and sends a few camera pictures per step.
 * 3. verify() refuses pictures already used by an earlier scan, has the face scan function
 *    measure them (FaceAnalyzer), and judges the measures (FaceLiveness). A passing scan gives
 *    the face fingerprint of its front pictures.
 *
 * What it stops: a photo held up to the camera, a picture or a scan sent again, a request
 * made by hand without a live face, and a different person (matched against the enrolled
 * face). What it can't stop: a live deepfake fed in as a virtual camera, or pictures saved
 * from the student's own scan and re-encoded so their bytes differ. The in-lab face check
 * (LabSessionController::faceMatch) is the backstop for someone taking over mid-lab.
 */
final class FaceScan
{
    public const ENROLL = 'enroll';

    /** How long the student has to finish a scan after the challenge is handed out. */
    public const CHALLENGE_TTL_SECONDS = 120;

    /** Faster than this isn't a person turning their head and blinking. */
    public const MIN_SCAN_SECONDS = 2;

    public const MAX_FRAMES = 10;

    /** How long picture fingerprints are kept to refuse a scan sent again. */
    public const FRAME_HASH_DAYS = 90;

    public const PASSED = 'passed';

    public const FAILED = 'failed';

    /** No challenge, or an old or used one: the page asks for a new one. Not the student's fault. */
    public const EXPIRED = 'expired';

    /** Pictures the scan page couldn't have taken, or used before. */
    public const INVALID = 'invalid';

    /** The face scan function couldn't answer and the browser's measures weren't accepted. */
    public const UNAVAILABLE = 'unavailable';

    public const SERVER_VERIFIED = 'verified';

    public const SERVER_UNAVAILABLE = 'unavailable';

    public static function enabled(): bool
    {
        return (bool) config('services.face_scan.enabled');
    }

    /** Students enroll and have their face matched, once the face scan is on. */
    public static function appliesTo(?User $user): bool
    {
        return self::enabled() && $user !== null && $user->role === 'student';
    }

    public static function labPurpose(int $labId): string
    {
        return "lab_{$labId}";
    }

    /**
     * Start a scan: the enrollment turns both ways, in a random order; a lab check turns one
     * random way. Replaces any challenge of the same purpose not yet used.
     *
     * @return array{challenge_id: string, steps: list<string>, expires_in: int, guide: array<string, float>, frames_per_step: array<string, array{int, int}>}
     */
    public static function issueChallenge(Request $request, string $purpose): array
    {
        $turns = Arr::shuffle([FaceLiveness::LEFT, FaceLiveness::RIGHT]);
        $steps = $purpose === self::ENROLL
            ? [...$turns, FaceLiveness::FRONT, FaceLiveness::BLINK]
            : [$turns[0], FaceLiveness::FRONT, FaceLiveness::BLINK];

        $id = Str::random(40);
        $request->session()->put(self::challengeKey($purpose), [
            'id' => $id,
            'steps' => $steps,
            'issued_at' => now()->getTimestamp(),
        ]);

        return [
            'challenge_id' => $id,
            'steps' => $steps,
            'expires_in' => self::CHALLENGE_TTL_SECONDS,
            'guide' => FaceLiveness::guide(),
            'frames_per_step' => FaceLiveness::FRAMES_PER_STEP,
        ];
    }

    /**
     * Check the scan sent as `face_scan` = {challenge_id, frames: [{step, image_base64,
     * measures?}]}. The challenge is used up either way.
     *
     * With $acceptBrowserMeasures, a scan the face scan function can't measure is judged on the
     * browser's own measures instead and marked SERVER_UNAVAILABLE: a lab must not become
     * impossible to start because the function is down (see ServerFaceCount). An enrollment
     * never accepts them, since the enrolled face is what every later check trusts.
     *
     * @return array{status: string, reason: string|null, message: string|null, descriptor: list<float>|null, server_check: string|null, front_frame: CameraCheckFrame|null}
     */
    public static function verify(Request $request, User $user, string $purpose, bool $acceptBrowserMeasures = false): array
    {
        $challenge = $request->hasSession() ? $request->session()->pull(self::challengeKey($purpose)) : null;
        $scan = $request->input('face_scan');

        if (! is_array($challenge) || ! is_array($scan) || ! is_string($scan['challenge_id'] ?? null)
            || ! hash_equals($challenge['id'], $scan['challenge_id'])) {
            return self::outcome(self::EXPIRED, 'challenge', 'The face scan timed out. Start it again.');
        }

        $elapsed = now()->getTimestamp() - (int) $challenge['issued_at'];
        if ($elapsed > self::CHALLENGE_TTL_SECONDS) {
            return self::outcome(self::EXPIRED, 'challenge', 'The face scan timed out. Start it again.');
        }

        $sent = $scan['frames'] ?? null;
        if (! is_array($sent) || ! array_is_list($sent) || count($sent) > self::MAX_FRAMES) {
            return self::outcome(self::INVALID, 'frames', 'The face scan could not be read. Start it again.');
        }

        $frames = [];
        foreach ($sent as $item) {
            $frame = is_array($item) ? CameraCheckFrame::inspect($item['image_base64'] ?? null) : null;
            if (! $frame || ! $frame->passes() || ! is_string($item['step'] ?? null)) {
                return self::outcome(self::INVALID, 'frames', 'Your camera pictures could not be used. Make sure nothing covers the camera and your face is lit, then start again.');
            }
            $frames[] = ['step' => $item['step'], 'frame' => $frame, 'browser' => is_array($item['measures'] ?? null) ? $item['measures'] : null];
        }

        if (! FaceLiveness::followsSteps($challenge['steps'], array_column($frames, 'step'))) {
            return self::outcome(self::INVALID, 'steps', 'The scan was incomplete. Start it again and follow each step.');
        }

        // A scan can't be finished faster than a person turns their head and blinks
        if ($elapsed < self::MIN_SCAN_SECONDS) {
            return self::outcome(self::INVALID, 'too_fast', 'The scan was incomplete. Start it again and follow each step.');
        }

        $hashes = array_map(fn (array $f) => $f['frame']->sha256(), $frames);
        if (count(array_unique($hashes)) !== count($hashes)
            || DB::table('face_scan_frames')->where('user_id', $user->id)->whereIn('sha256', $hashes)->exists()) {
            return self::outcome(self::INVALID, 'reused', 'These camera pictures were already used for a face scan. Start it again.');
        }

        $measured = FaceAnalyzer::analyze(array_column($frames, 'frame'));
        $serverCheck = self::SERVER_VERIFIED;
        if ($measured === null) {
            if (! $acceptBrowserMeasures) {
                return self::outcome(self::UNAVAILABLE, 'unavailable', 'The face scan service is not answering right now. Try again in a few minutes.');
            }

            $measured = array_map(fn (array $f) => $f['browser'] ? FaceAnalyzer::measures($f['browser']) : null, $frames);
            if (in_array(null, $measured, true)) {
                return self::outcome(self::INVALID, 'frames', 'The face scan could not be read. Start it again.');
            }
            $serverCheck = self::SERVER_UNAVAILABLE;
        }

        self::rememberFrames($user, $hashes);

        $judged = FaceLiveness::judge($challenge['steps'], array_map(
            fn (array $f, array $m) => ['step' => $f['step'], 'measures' => $m],
            $frames,
            $measured,
        ));

        if (! $judged['passed']) {
            // Which picture lost the face, showed two or missed a limit is otherwise gone with
            // the request. Numbers only: the face fingerprint is never logged.
            Log::info('Face scan did not pass.', [
                'purpose' => $purpose,
                'reason' => $judged['reason'],
                'steps' => array_column($frames, 'step'),
                'faces' => array_column($measured, 'face_count'),
                'low_light' => array_column($measured, 'low_light'),
                'yaw' => array_column($measured, 'yaw'),
                'pitch' => array_column($measured, 'pitch'),
                'ear' => array_column($measured, 'ear'),
                'server_check' => $serverCheck,
            ]);
        }

        $front = collect($frames)->firstWhere('step', FaceLiveness::FRONT);

        return [
            'status' => $judged['passed'] ? self::PASSED : self::FAILED,
            'reason' => $judged['reason'],
            'message' => $judged['message'],
            'descriptor' => $judged['descriptor'],
            'server_check' => $serverCheck,
            'front_frame' => $front['frame'] ?? null,
        ];
    }

    /**
     * How a passed scan's face compares with the enrolled one.
     *
     * @param  list<float>  $descriptor
     * @return array{result: string, distance: float}
     */
    public static function match(FaceEnrollment $enrollment, array $descriptor): array
    {
        $distance = FaceIdentity::distance($enrollment->descriptor, $descriptor);

        return [
            'result' => FaceIdentity::verdict($distance),
            'distance' => is_finite($distance) ? round($distance, 4) : 9.9999,
        ];
    }

    private static function challengeKey(string $purpose): string
    {
        return 'face_challenge.'.$purpose;
    }

    /** @param  list<string>  $hashes */
    private static function rememberFrames(User $user, array $hashes): void
    {
        $now = now();
        DB::table('face_scan_frames')->insertOrIgnore(array_map(fn (string $hash) => [
            'user_id' => $user->id,
            'sha256' => $hash,
            'created_at' => $now,
        ], $hashes));
    }

    /** @return array{status: string, reason: string, message: string, descriptor: null, server_check: null, front_frame: null} */
    private static function outcome(string $status, string $reason, string $message): array
    {
        return [
            'status' => $status,
            'reason' => $reason,
            'message' => $message,
            'descriptor' => null,
            'server_check' => null,
            'front_frame' => null,
        ];
    }
}
