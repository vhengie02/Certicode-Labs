<?php

namespace Tests\Unit;

use App\Support\FaceIdentity;
use App\Support\FaceLiveness;
use PHPUnit\Framework\TestCase;

/**
 * The rules a face scan's measured pictures must meet (App\Support\FaceLiveness), and the face
 * fingerprint comparison (App\Support\FaceIdentity). The measures are made up here; the face
 * scan function that measures real pictures is tested in tests/js/face-verify.test.js.
 */
class FaceLivenessTest extends TestCase
{
    /** A face fingerprint: 128 numbers, with the first moved by $shift (distance = $shift). */
    public static function face(float $shift = 0.0, float $base = 0.05): array
    {
        $descriptor = array_fill(0, FaceIdentity::DESCRIPTOR_LENGTH, $base);
        $descriptor[0] += $shift;

        return $descriptor;
    }

    private static function frame(string $step, float $yaw, float $ear = 0.3, ?array $descriptor = null, int $faces = 1): array
    {
        return ['step' => $step, 'measures' => [
            'face_count' => $faces,
            'yaw' => $yaw,
            'ear' => $ear,
            'descriptor' => $descriptor ?? self::face(0.01),
        ]];
    }

    /** A scan that does everything right, for the steps given. */
    private static function goodScan(array $steps): array
    {
        $frames = [];
        foreach ($steps as $step) {
            $frames = [...$frames, ...match ($step) {
                'left' => [self::frame('left', 0.6)],
                'right' => [self::frame('right', -0.6)],
                'front' => [self::frame('front', 0.02, 0.31, self::face(0.0)), self::frame('front', -0.03, 0.29, self::face(0.02))],
                'blink' => [self::frame('blink', 0.0, 0.3), self::frame('blink', 0.01, 0.12), self::frame('blink', 0.0, 0.29)],
            }];
        }

        return $frames;
    }

    private const STEPS = ['right', 'left', 'front', 'blink'];

    public function test_a_live_scan_passes_with_the_front_pictures_average_face(): void
    {
        $result = FaceLiveness::judge(self::STEPS, self::goodScan(self::STEPS));

        $this->assertTrue($result['passed']);
        $this->assertNull($result['reason']);
        $this->assertCount(128, $result['descriptor']);
        $this->assertEqualsWithDelta(0.06, $result['descriptor'][0], 1e-9);
        $this->assertEqualsWithDelta(0.05, $result['descriptor'][5], 1e-9);
    }

    public function test_the_turns_must_be_made_in_the_challenge_order(): void
    {
        // A scan recorded for the other order: the pictures say left first
        $this->assertSame('steps', FaceLiveness::judge(self::STEPS, self::goodScan(['left', 'right', 'front', 'blink']))['reason']);
        $this->assertSame('steps', FaceLiveness::judge(self::STEPS, self::goodScan(['right', 'front', 'blink']))['reason']);
    }

    public function test_each_step_sends_a_set_number_of_pictures(): void
    {
        $this->assertTrue(FaceLiveness::followsSteps(['left', 'front', 'blink'], ['left', 'front', 'blink', 'blink', 'blink']));
        $this->assertFalse(FaceLiveness::followsSteps(['left', 'front', 'blink'], ['left', 'front', 'blink', 'blink']), 'a blink needs 3 pictures');
        $this->assertFalse(FaceLiveness::followsSteps(['left', 'front', 'blink'], ['left', 'left', 'left', 'front', 'blink', 'blink', 'blink']));
        $this->assertFalse(FaceLiveness::followsSteps(['left', 'front', 'blink'], ['left', 'blink', 'blink', 'blink', 'front']));
        $this->assertFalse(FaceLiveness::followsSteps(['left', 'front', 'blink'], ['left', 'front', 'blink', 'blink', 'front', 'blink']), 'one run per step');
    }

    public function test_a_head_that_did_not_turn_far_enough_or_turned_the_wrong_way_fails(): void
    {
        $frames = self::goodScan(self::STEPS);
        $frames[0]['measures']['yaw'] = -0.2; // right, but not far enough
        $this->assertSame('turn_right', FaceLiveness::judge(self::STEPS, $frames)['reason']);

        $frames = self::goodScan(self::STEPS);
        $frames[1]['measures']['yaw'] = -0.6; // the left step turned right
        $this->assertSame('turn_left', FaceLiveness::judge(self::STEPS, $frames)['reason']);
    }

    public function test_the_front_pictures_must_face_the_camera(): void
    {
        $frames = self::goodScan(self::STEPS);
        $frames[2]['measures']['yaw'] = 0.35;

        $this->assertSame('front', FaceLiveness::judge(self::STEPS, $frames)['reason']);
    }

    public function test_a_photo_cannot_blink(): void
    {
        $frames = self::goodScan(self::STEPS);
        foreach ([4, 5, 6] as $i) {
            $frames[$i]['measures']['ear'] = 0.3;
        }
        $this->assertSame('blink', FaceLiveness::judge(self::STEPS, $frames)['reason']);

        // Eyes closing without opening again isn't a blink either
        $frames = self::goodScan(self::STEPS);
        $frames[6]['measures']['ear'] = 0.15;
        $this->assertSame('blink', FaceLiveness::judge(self::STEPS, $frames)['reason']);

        // Nor is a squint that stays above the closed line
        $frames = self::goodScan(self::STEPS);
        $frames[5]['measures']['ear'] = 0.27; // 87% of the open eyes (0.31)
        $this->assertSame('blink', FaceLiveness::judge(self::STEPS, $frames)['reason']);
    }

    public function test_a_light_blink_on_a_webcam_counts(): void
    {
        // Webcam landmarks rarely shut the eye fully: 84% of the open eyes (0.31), then 90%
        $frames = self::goodScan(self::STEPS);
        $frames[5]['measures']['ear'] = 0.26;
        $frames[6]['measures']['ear'] = 0.28;
        $this->assertTrue(FaceLiveness::judge(self::STEPS, $frames)['passed']);
    }

    public function test_the_blink_is_measured_facing_the_camera(): void
    {
        $frames = self::goodScan(self::STEPS);
        $frames[5]['measures']['yaw'] = 0.5;

        $this->assertSame('blink', FaceLiveness::judge(self::STEPS, $frames)['reason']);
    }

    public function test_every_picture_needs_exactly_one_measured_face(): void
    {
        $frames = self::goodScan(self::STEPS);
        $frames[3]['measures']['face_count'] = 2;
        $this->assertSame('face_count', FaceLiveness::judge(self::STEPS, $frames)['reason']);

        $frames = self::goodScan(self::STEPS);
        $frames[0]['measures']['descriptor'] = null;
        $this->assertSame('face_count', FaceLiveness::judge(self::STEPS, $frames)['reason']);
    }

    public function test_a_different_face_part_way_through_fails(): void
    {
        $frames = self::goodScan(self::STEPS);
        $frames[4]['measures']['descriptor'] = self::face(0.65); // open-eyed blink picture: the strict limit
        $this->assertSame('same_person', FaceLiveness::judge(self::STEPS, $frames)['reason']);

        // A turned head may differ more, but not by a whole other person
        $frames = self::goodScan(self::STEPS);
        $frames[0]['measures']['descriptor'] = self::face(0.66);
        $this->assertTrue(FaceLiveness::judge(self::STEPS, $frames)['passed']);
        $frames[0]['measures']['descriptor'] = self::face(0.8);
        $this->assertSame('same_person', FaceLiveness::judge(self::STEPS, $frames)['reason']);
    }

    public function test_every_failure_tells_the_student_what_to_do(): void
    {
        foreach (['steps', 'face_count', 'turn_left', 'turn_right', 'front', 'blink', 'same_person'] as $reason) {
            $failed = FaceLiveness::failed($reason);
            $this->assertFalse($failed['passed']);
            $this->assertNotSame('The face scan did not pass. Try again.', $failed['message'], $reason);
        }
    }

    public function test_the_browser_aims_past_every_server_limit(): void
    {
        $guide = FaceLiveness::guide();

        $this->assertGreaterThan(FaceLiveness::MIN_TURN, $guide['min_turn']);
        $this->assertLessThan(FaceLiveness::MAX_FRONT_YAW, $guide['max_front_yaw']);
        $this->assertLessThan(FaceLiveness::MAX_BLINK_YAW, $guide['max_blink_yaw']);
        $this->assertLessThan(FaceLiveness::BLINK_EAR_RATIO, $guide['blink_ear_ratio']);
        $this->assertGreaterThan(FaceLiveness::REOPEN_EAR_RATIO, $guide['reopen_ear_ratio']);
    }

    public function test_fingerprints_compare_by_distance_into_match_weak_and_mismatch(): void
    {
        $this->assertEqualsWithDelta(0.3, FaceIdentity::distance(self::face(), self::face(0.3)), 1e-9);
        $this->assertSame(INF, FaceIdentity::distance(self::face(), [0.1, 0.2]));

        $this->assertSame(FaceIdentity::MATCH, FaceIdentity::verdict(0.5));
        $this->assertSame(FaceIdentity::WEAK, FaceIdentity::verdict(0.55));
        $this->assertSame(FaceIdentity::WEAK, FaceIdentity::verdict(0.6));
        $this->assertSame(FaceIdentity::MISMATCH, FaceIdentity::verdict(0.61));
    }

    public function test_only_128_finite_numbers_make_a_fingerprint(): void
    {
        $this->assertTrue(FaceIdentity::isDescriptor(self::face()));
        $this->assertFalse(FaceIdentity::isDescriptor(array_slice(self::face(), 1)));
        $this->assertFalse(FaceIdentity::isDescriptor([...array_slice(self::face(), 1), 'x']));
        $this->assertFalse(FaceIdentity::isDescriptor([...array_slice(self::face(), 1), NAN]));
        $this->assertFalse(FaceIdentity::isDescriptor([...array_slice(self::face(), 1), 1e9]));
        $this->assertFalse(FaceIdentity::isDescriptor(['a' => 1]));
        $this->assertFalse(FaceIdentity::isDescriptor('0.1,0.2'));
    }
}
