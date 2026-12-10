<?php

namespace App\Support;

/**
 * Judges a face scan from the measures of its pictures: did the student turn their head the
 * way the challenge asked, in its order, face the front, and blink, with the same face in
 * every picture? A printed photo held up to the camera can't turn or blink, and a scan saved
 * from an earlier challenge has its turns in the wrong order half the time (FaceChallenge
 * picks the order) and is refused outright when sent again (FaceScan keeps picture
 * fingerprints).
 *
 * The measures come from public/js/face-metrics.js: `yaw` from -1 to 1 (positive is the
 * student's own left), `pitch` the head's nod from 0 to 1 (higher looking down; compared only
 * with the same scan's front pictures), `ear` the eye aspect ratio (about 0.3 open, lower as the
 * eyes close).
 * The browser guides the student with stricter numbers (guide()), so a scan it sends passes
 * here even though the server measures with a different detector.
 */
final class FaceLiveness
{
    public const LEFT = 'left';

    public const RIGHT = 'right';

    public const FRONT = 'front';

    public const BLINK = 'blink';

    /** A turned head: yaw at least this. A clear turn of the head reads 0.5 or more. */
    public const MIN_TURN = 0.3;

    /** Facing the camera: yaw at most this either way. */
    public const MAX_FRONT_YAW = 0.2;

    /** A blink is looked for in pictures facing roughly front. */
    public const MAX_BLINK_YAW = 0.3;

    /**
     * ...and with the head about as level as in the front pictures: nod at most this either way
     * from theirs, about 15 degrees. Looking down or up narrows the eyes in the picture, so
     * without it a nod down and back up read as a blink.
     */
    public const MAX_BLINK_PITCH = 0.07;

    /**
     * Closed: eye openness at most this share of the open eyes in the front pictures. Webcam
     * landmarks rarely shut the eye fully, so a real blink often reads only 75-85%.
     */
    public const BLINK_EAR_RATIO = 0.85;

    /** Open again after the blink: at least this share. */
    public const REOPEN_EAR_RATIO = 0.85;

    /** Every front and open-eyed picture within this of the front pictures' average face. */
    public const SAME_PERSON_DISTANCE = 0.6;

    /** A turned head or closed eyes change the fingerprint more; still the same person. */
    public const TURNED_SAME_PERSON_DISTANCE = 0.7;

    /** How many pictures each step sends: [fewest, most]. */
    public const FRAMES_PER_STEP = [
        self::LEFT => [1, 2],
        self::RIGHT => [1, 2],
        self::FRONT => [1, 3],
        self::BLINK => [3, 4],
    ];

    /** The browser's targets: past the server's limits, so a picture it takes passes here. */
    public static function guide(): array
    {
        return [
            'min_turn' => 0.4,
            'max_front_yaw' => 0.12,
            'max_blink_yaw' => 0.2,
            'max_blink_pitch' => 0.05,
            'blink_ear_ratio' => 0.8,
            'reopen_ear_ratio' => 0.9,
        ];
    }

    /** Whether a list of pictures' steps follows the challenge: each step in order, in one run. */
    public static function followsSteps(array $steps, array $frameSteps): bool
    {
        $runs = [];
        foreach ($frameSteps as $step) {
            if ($runs === [] || end($runs)['step'] !== $step) {
                $runs[] = ['step' => $step, 'count' => 0];
            }
            $runs[count($runs) - 1]['count']++;
        }

        if (array_column($runs, 'step') !== array_values($steps)) {
            return false;
        }

        foreach ($runs as $run) {
            [$fewest, $most] = self::FRAMES_PER_STEP[$run['step']] ?? [1, 0];
            if ($run['count'] < $fewest || $run['count'] > $most) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $steps  The challenge's steps, in order
     * @param  list<array{step: string, measures: array{face_count: int, yaw: float|null, pitch: float|null, ear: float|null, descriptor: list<float>|null}}>  $frames
     * @return array{passed: bool, reason: string|null, message: string|null, descriptor: list<float>|null}
     */
    public static function judge(array $steps, array $frames): array
    {
        if (! self::followsSteps($steps, array_column($frames, 'step'))) {
            return self::failed('steps');
        }

        foreach ($frames as $frame) {
            $m = $frame['measures'];
            if ($m['face_count'] > 1) {
                return self::failed('face_count');
            }
            if ($m['face_count'] !== 1 || $m['yaw'] === null || ($m['pitch'] ?? null) === null || $m['ear'] === null || $m['descriptor'] === null) {
                return self::failed('no_face');
            }
        }

        $byStep = [];
        foreach ($frames as $frame) {
            $byStep[$frame['step']][] = $frame['measures'];
        }

        foreach ([self::LEFT, self::RIGHT] as $side) {
            foreach ($byStep[$side] ?? [] as $m) {
                $turned = $side === self::LEFT ? $m['yaw'] >= self::MIN_TURN : $m['yaw'] <= -self::MIN_TURN;
                if (! $turned) {
                    return self::failed('turn_'.$side);
                }
            }
        }

        $front = $byStep[self::FRONT];
        foreach ($front as $m) {
            if (abs($m['yaw']) > self::MAX_FRONT_YAW) {
                return self::failed('front');
            }
        }

        $descriptor = FaceIdentity::mean(array_column($front, 'descriptor'));

        $baseline = self::median(array_column($front, 'ear'));
        if (! self::blinked($byStep[self::BLINK], $baseline, self::median(array_column($front, 'pitch')))) {
            return self::failed('blink');
        }

        foreach ($frames as $frame) {
            $m = $frame['measures'];
            $strict = $frame['step'] === self::FRONT
                || ($frame['step'] === self::BLINK && $m['ear'] >= $baseline * self::BLINK_EAR_RATIO);
            $limit = $strict ? self::SAME_PERSON_DISTANCE : self::TURNED_SAME_PERSON_DISTANCE;
            if (FaceIdentity::distance($m['descriptor'], $descriptor) > $limit) {
                return self::failed('same_person');
            }
        }

        return ['passed' => true, 'reason' => null, 'message' => null, 'descriptor' => $descriptor];
    }

    /** The middle value; the upper one of the two middle values for an even count. */
    private static function median(array $values): float
    {
        sort($values);

        return (float) $values[intdiv(count($values), 2)];
    }

    /**
     * A picture with the eyes closed, then a later one with them open again, facing front with
     * the head as level as in the front pictures.
     */
    private static function blinked(array $pictures, float $openEyes, float $level): bool
    {
        if ($openEyes <= 0) {
            return false;
        }

        $closedAt = null;
        foreach ($pictures as $i => $m) {
            if (abs($m['yaw']) > self::MAX_BLINK_YAW || abs($m['pitch'] - $level) > self::MAX_BLINK_PITCH) {
                return false;
            }
            if ($closedAt === null && $m['ear'] <= $openEyes * self::BLINK_EAR_RATIO) {
                $closedAt = $i;
            } elseif ($closedAt !== null && $m['ear'] >= $openEyes * self::REOPEN_EAR_RATIO) {
                return true;
            }
        }

        return false;
    }

    /** @return array{passed: false, reason: string, message: string, descriptor: null} */
    public static function failed(string $reason): array
    {
        $message = match ($reason) {
            'steps' => 'The scan was incomplete. Start it again and follow each step.',
            'no_face' => 'We lost sight of your face during the scan. Light your face from the front, keep it in view, and start again.',
            'face_count' => 'Keep your face in view, with nobody else in the picture, for the whole scan.',
            'turn_left' => "We couldn't see your head turn to your left. Turn further, then come back to the front.",
            'turn_right' => "We couldn't see your head turn to your right. Turn further, then come back to the front.",
            'front' => 'Look straight at the camera when asked to face the front.',
            'blink' => "We couldn't see you blink. Face the camera and blink once, slowly.",
            'same_person' => "The scan didn't show the same face all the way through. Only you should be in front of the camera.",
            default => 'The face scan did not pass. Try again.',
        };

        return ['passed' => false, 'reason' => $reason, 'message' => $message, 'descriptor' => null];
    }
}
