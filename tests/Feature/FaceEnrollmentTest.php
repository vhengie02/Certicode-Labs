<?php

namespace Tests\Feature;

use App\Models\Anomaly;
use App\Models\FaceEnrollment;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Notifications\CameraFlagNotification;
use App\Services\AnomalyWarnings;
use App\Support\AccountDeletion;
use App\Support\FaceScan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Unit\FaceLivenessTest;

/**
 * Face enrollment at sign-up and face matching in labs (App\Support\FaceScan). The face scan
 * function (api/face-analyze.js) is faked here: it answers with measures the test chose for
 * each picture. tests/js/face-verify.test.js covers the function itself, and
 * tests/Unit/FaceLivenessTest.php the rules in detail.
 */
class FaceEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://faces.example.test/api/face-analyze';

    private User $student;

    private User $instructor;

    private Laboratory $laboratory;

    /** What the fake function measures in the pictures it is sent, in order. */
    private array $measures = [];

    private bool $serverDown = false;

    private int $pictures = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake([self::URL => fn (HttpRequest $request) => $this->serverDown
            ? Http::response(['error' => 'analysis_failed'], 500)
            : Http::response(['frames' => array_slice($this->measures, 0, count($request['frames']))])]);
        config(['services.face_scan' => [
            'enabled' => true,
            'url' => self::URL,
            'secret' => 'test-only-secret',
            'timeout' => 5,
        ]]);

        $this->student = User::create(['name' => 'Student', 'email' => 'student@example.com', 'password' => bcrypt('password'), 'role' => 'student']);
        $this->instructor = User::create(['name' => 'Prof', 'email' => 'prof@example.com', 'password' => bcrypt('password'), 'role' => 'instructor']);
        $class = SchoolClass::create(['name' => 'Java 101', 'code' => 'JAVA-101', 'instructor_id' => $this->instructor->id]);
        $class->students()->attach($this->student->id, ['status' => 'enrolled']);
        $module = Module::create(['class_id' => $class->id, 'title' => 'Module', 'content' => 'Content']);
        $this->laboratory = Laboratory::create(['module_id' => $module->id, 'title' => 'Loops', 'description' => 'Write a loop.', 'time_limit' => 45, 'is_group_lab' => false, 'tasks_definition' => []]);
    }

    /** A camera picture the lab page could have taken, never the same bytes twice. */
    private function picture(): string
    {
        $bytes = file_get_contents(base_path('tests/fixtures/camera/camera-frame.jpg'))."\0".(++$this->pictures);

        return 'data:image/jpeg;base64,'.base64_encode($bytes);
    }

    /**
     * The pictures of a scan that follows these steps, and the fake function's measures of
     * them: the same face throughout, $shift away from the enrolled one. $tweak changes the
     * measures, as (array $measures): array.
     */
    private function scan(array $steps, float $shift = 0.0, ?callable $tweak = null): array
    {
        $measures = [];
        $stepOf = [];
        foreach ($steps as $step) {
            $poses = match ($step) {
                'left' => [[0.6, 0.3]],
                'right' => [[-0.6, 0.3]],
                'front' => [[0.01, 0.3], [-0.01, 0.31]],
                'blink' => [[0.0, 0.3], [0.0, 0.12], [0.0, 0.3]],
            };
            foreach ($poses as [$yaw, $ear]) {
                $measures[] = ['face_count' => 1, 'low_light' => false, 'yaw' => $yaw, 'pitch' => 0.5, 'ear' => $ear, 'descriptor' => FaceLivenessTest::face($shift)];
                $stepOf[] = $step;
            }
        }
        $this->measures = $tweak ? $tweak($measures) : $measures;

        // The browser sends its own measures too; a lab check falls back on them
        return array_map(fn (string $step, array $m) => ['step' => $step, 'image_base64' => $this->picture(), 'measures' => $m], $stepOf, $this->measures);
    }

    private function enroll(float $shift = 0.0, ?callable $tweak = null, ?User $as = null): TestResponse
    {
        $as ??= $this->student;
        $challenge = $this->actingAs($as)->postJson(route('face-enrollment.challenge'))->assertOk()->json();
        $this->travel(5)->seconds();

        return $this->actingAs($as)->postJson(route('face-enrollment.store'), [
            'consent' => 1,
            'face_scan' => ['challenge_id' => $challenge['challenge_id'], 'frames' => $this->scan($challenge['steps'], $shift, $tweak)],
        ]);
    }

    private function enrolled(float $shift = 0.0): FaceEnrollment
    {
        $this->student->forceFill([
            'face_enrolled_before' => true,
            'biometric_consent_at' => now(),
            'biometric_consent_version' => config('legal.biometric_version'),
        ])->save();

        return FaceEnrollment::create([
            'user_id' => $this->student->id,
            'descriptor' => FaceLivenessTest::face($shift),
            'model' => FaceEnrollment::MODEL,
            'consent_version' => config('legal.biometric_version'),
            'enrolled_at' => now(),
        ]);
    }

    /** The pre-lab check with a face scan $shift away from the enrolled face. */
    private function labCheck(float $shift = 0.0, ?callable $tweak = null): TestResponse
    {
        $challenge = $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/face-challenge")->assertOk()->json();
        $this->assertTrue($challenge['required']);
        $this->travel(5)->seconds();

        return $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/verify-camera", [
            'status' => 'granted',
            'face_count' => 1,
            'image_base64' => $this->picture(),
            'face_scan' => ['challenge_id' => $challenge['challenge_id'], 'frames' => $this->scan($challenge['steps'], $shift, $tweak)],
        ]);
    }

    private function prelabLog(): TelemetryLog
    {
        return TelemetryLog::where('event_type', TelemetryLog::CAMERA_CHECK_EVENT)->sole();
    }

    // --- Who is sent to the scan ----------------------------------------------------------

    public function test_a_student_who_never_scanned_is_sent_to_the_scan_and_returns_after(): void
    {
        $this->actingAs($this->student)->get(route('dashboard'))->assertRedirect(route('face-enrollment.show'));
        $this->actingAs($this->student)->get(route('face-enrollment.show'))->assertOk()->assertSee('Scan your')->assertSee('fingerprint of my face');

        $this->enroll()->assertOk()->assertJson(['status' => 'success', 'redirect' => route('dashboard')]);

        $this->actingAs($this->student->fresh())->get(route('dashboard'))->assertOk();
    }

    public function test_the_turn_arrows_follow_the_hint_shown_not_the_step(): void
    {
        // "Move into view" during the left step must not show a left arrow
        $this->actingAs($this->student)->get(route('face-enrollment.show'))->assertOk()
            ->assertSee('x-show="hintKey === \'left\'"', false)
            ->assertSee('x-show="hintKey === \'right\'"', false)
            ->assertDontSee('x-show="step === ', false);
    }

    public function test_the_scan_shows_an_outline_where_to_put_the_face(): void
    {
        $this->actingAs($this->student)->get(route('face-enrollment.show'))->assertOk()
            ->assertSee('face-guide', false)
            ->assertSee("['starting', 'scanning'].includes(state)");
    }

    public function test_settings_data_download_and_account_deletion_stay_open_without_a_scan(): void
    {
        $this->actingAs($this->student)->get(route('settings.show'))->assertOk()->assertSee('Not enrolled');
        $this->actingAs($this->student)->get(route('settings.export'))->assertOk();
        // A page already open (JSON) is never redirected
        $this->actingAs($this->student)->getJson(route('dashboard'))->assertOk();
    }

    public function test_instructors_and_everyone_with_face_scans_off_go_straight_in(): void
    {
        $this->actingAs($this->instructor)->get(route('dashboard'))->assertOk();
        $this->actingAs($this->instructor)->get(route('face-enrollment.show'))->assertRedirect(route('dashboard'));

        config(['services.face_scan.enabled' => false]);
        $this->actingAs($this->student)->get(route('dashboard'))->assertOk();
    }

    public function test_a_lab_in_progress_carries_on_before_the_scan(): void
    {
        LabSession::create(['user_id' => $this->student->id, 'lab_id' => $this->laboratory->id, 'status' => 'in_progress']);

        $this->actingAs($this->student)->get(route('dashboard'))->assertOk();
    }

    public function test_a_student_who_deleted_their_face_data_is_not_sent_back_but_labs_stay_closed(): void
    {
        $this->enrolled();
        $this->actingAs($this->student)->delete(route('face-enrollment.destroy'))->assertSessionHas('success');

        $this->assertNull($this->student->fresh()->faceEnrollment);
        $this->actingAs($this->student)->get(route('dashboard'))->assertOk();
        $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/face-challenge")
            ->assertStatus(409)->assertJson(['error' => 'face_enrollment_required', 'url' => route('face-enrollment.show')]);
    }

    // --- Enrollment -----------------------------------------------------------------------

    public function test_the_challenge_turns_both_ways_in_a_random_order_then_front_then_blink(): void
    {
        $orders = [];
        // 15 tries under the route's limit of 20 a minute; both orders come up but for 1 in 16,000
        for ($i = 0; $i < 15; $i++) {
            $challenge = $this->actingAs($this->student)->postJson(route('face-enrollment.challenge'))->assertOk()->json();
            $this->assertSame(['front', 'blink'], array_slice($challenge['steps'], 2));
            $this->assertEqualsCanonicalizing(['left', 'right'], array_slice($challenge['steps'], 0, 2));
            $orders[implode(',', $challenge['steps'])] = true;
            $this->assertSame(FaceScan::CHALLENGE_TTL_SECONDS, $challenge['expires_in']);
            $this->assertArrayHasKey('min_turn', $challenge['guide']);
        }
        $this->assertCount(2, $orders, 'both orders come up');
    }

    public function test_a_live_scan_enrolls_the_front_face_encrypted_with_the_consent(): void
    {
        $this->enroll(0.0)->assertOk();

        Http::assertSent(fn (HttpRequest $request) => $request->url() === self::URL
            && $request->hasHeader('Authorization', 'Bearer test-only-secret')
            && count($request['frames']) === 7
            && str_starts_with(base64_decode($request['frames'][0]), "\xFF\xD8\xFF"));

        $student = $this->student->fresh();
        $enrollment = $student->currentFaceEnrollment();
        $this->assertNotNull($enrollment);
        $this->assertEqualsWithDelta(0.05, $enrollment->descriptor[0], 1e-6);
        $this->assertSame(config('legal.biometric_version'), $enrollment->consent_version);
        $this->assertTrue($student->face_enrolled_before);
        $this->assertNotNull($student->biometric_consent_at);
        $this->assertNull($student->face_review_reason);

        // Stored encrypted, never as readable numbers, and never serialized
        $raw = DB::table('face_enrollments')->value('descriptor');
        $this->assertStringNotContainsString('0.05', $raw);
        $this->assertArrayNotHasKey('descriptor', $enrollment->toArray());

        // The pictures aren't kept; only fingerprints of their bytes, to refuse them again
        $this->assertSame(7, DB::table('face_scan_frames')->where('user_id', $student->id)->count());
    }

    public function test_the_scan_needs_the_face_data_consent(): void
    {
        $challenge = $this->actingAs($this->student)->postJson(route('face-enrollment.challenge'))->json();

        $this->actingAs($this->student)->postJson(route('face-enrollment.store'), [
            'face_scan' => ['challenge_id' => $challenge['challenge_id'], 'frames' => $this->scan($challenge['steps'])],
        ])->assertStatus(422)->assertJsonValidationErrors('consent');

        Http::assertNothingSent();
        $this->assertSame(0, FaceEnrollment::count());
    }

    public function test_a_photo_that_cannot_blink_is_refused(): void
    {
        $this->enroll(0.0, fn (array $m) => array_map(fn ($f) => ['ear' => 0.3] + $f, $m))
            ->assertStatus(422)
            ->assertJson(['error' => 'face_scan_failed', 'reason' => 'blink']);

        $this->assertSame(0, FaceEnrollment::count());
    }

    public function test_a_second_person_in_a_picture_is_refused(): void
    {
        $this->enroll(0.0, function (array $m) {
            $m[3]['face_count'] = 2;

            return $m;
        })->assertStatus(422)->assertJson(['reason' => 'face_count']);
    }

    public function test_an_expired_or_used_challenge_is_refused_without_measuring(): void
    {
        $challenge = $this->actingAs($this->student)->postJson(route('face-enrollment.challenge'))->json();
        $frames = $this->scan($challenge['steps']);
        $this->travel(FaceScan::CHALLENGE_TTL_SECONDS + 1)->seconds();

        $this->actingAs($this->student)->postJson(route('face-enrollment.store'), ['consent' => 1, 'face_scan' => ['challenge_id' => $challenge['challenge_id'], 'frames' => $frames]])
            ->assertStatus(422)->assertJson(['error' => 'face_scan_expired']);

        // A challenge works once, even when the first try was refused
        $this->actingAs($this->student)->postJson(route('face-enrollment.store'), ['consent' => 1, 'face_scan' => ['challenge_id' => $challenge['challenge_id'], 'frames' => $frames]])
            ->assertStatus(422)->assertJson(['error' => 'face_scan_expired']);

        $this->actingAs($this->student)->postJson(route('face-enrollment.store'), ['consent' => 1, 'face_scan' => ['challenge_id' => 'made-up', 'frames' => $frames]])
            ->assertStatus(422)->assertJson(['error' => 'face_scan_expired']);

        Http::assertNothingSent();
    }

    public function test_a_scan_faster_than_a_person_can_move_is_refused(): void
    {
        $challenge = $this->actingAs($this->student)->postJson(route('face-enrollment.challenge'))->json();

        $this->actingAs($this->student)->postJson(route('face-enrollment.store'), ['consent' => 1, 'face_scan' => ['challenge_id' => $challenge['challenge_id'], 'frames' => $this->scan($challenge['steps'])]])
            ->assertStatus(422)->assertJson(['error' => 'face_scan_invalid']);
    }

    public function test_pictures_from_an_earlier_scan_cannot_be_sent_again(): void
    {
        $challenge = $this->actingAs($this->student)->postJson(route('face-enrollment.challenge'))->json();
        $this->travel(5)->seconds();
        $frames = $this->scan($challenge['steps']);
        $this->actingAs($this->student)->postJson(route('face-enrollment.store'), ['consent' => 1, 'face_scan' => ['challenge_id' => $challenge['challenge_id'], 'frames' => $frames]])->assertOk();

        // The same pictures, put in the next challenge's order
        $next = $this->actingAs($this->student)->postJson(route('face-enrollment.challenge'))->json();
        $this->travel(5)->seconds();
        $byStep = collect($frames)->groupBy('step');
        $replay = collect($next['steps'])->flatMap(fn ($step) => $byStep[$step])->values()->all();

        $this->actingAs($this->student)->postJson(route('face-enrollment.store'), ['consent' => 1, 'face_scan' => ['challenge_id' => $next['challenge_id'], 'frames' => $replay]])
            ->assertStatus(422)->assertJson(['error' => 'face_scan_invalid', 'reason' => 'reused']);
    }

    public function test_pictures_the_lab_page_could_not_have_taken_are_refused(): void
    {
        $challenge = $this->actingAs($this->student)->postJson(route('face-enrollment.challenge'))->json();
        $this->travel(5)->seconds();
        $frames = $this->scan($challenge['steps']);
        $frames[2]['image_base64'] = $this->cameraFrame('blank-camera-frame');

        $this->actingAs($this->student)->postJson(route('face-enrollment.store'), ['consent' => 1, 'face_scan' => ['challenge_id' => $challenge['challenge_id'], 'frames' => $frames]])
            ->assertStatus(422)->assertJson(['error' => 'face_scan_invalid', 'reason' => 'frames']);
    }

    public function test_with_the_scan_service_down_the_student_may_go_on_but_labs_stay_closed(): void
    {
        $this->serverDown = true;

        $this->enroll()->assertStatus(503)->assertJson(['error' => 'face_scan_unavailable', 'can_skip' => true]);
        $this->assertSame(0, FaceEnrollment::count());

        $this->actingAs($this->student)->get(route('face-enrollment.show'))->assertSee('Continue without a scan');
        $this->actingAs($this->student)->post(route('face-enrollment.skip'))->assertRedirect(route('dashboard'));
        $this->actingAs($this->student)->get(route('dashboard'))->assertOk();

        $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/verify-camera", ['status' => 'granted', 'face_count' => 1, 'image_base64' => $this->picture()])
            ->assertStatus(409)->assertJson(['error' => 'face_enrollment_required']);
    }

    public function test_skipping_needs_the_service_to_have_been_down(): void
    {
        $this->actingAs($this->student)->post(route('face-enrollment.skip'))->assertRedirect(route('face-enrollment.show'));
        $this->actingAs($this->student)->get(route('dashboard'))->assertRedirect(route('face-enrollment.show'));
    }

    // --- Scanning again and deleting ------------------------------------------------------

    public function test_scanning_again_with_the_same_face_tells_nobody(): void
    {
        Notification::fake();
        $this->enrolled(0.0);

        $this->enroll(0.2)->assertOk();

        Notification::assertNothingSent();
        $this->assertNull($this->student->fresh()->face_review_reason);
        $this->assertEqualsWithDelta(0.25, $this->student->fresh()->faceEnrollment->descriptor[0], 1e-6);
    }

    public function test_scanning_again_with_a_different_face_tells_the_instructor_and_flags_the_next_lab(): void
    {
        Notification::fake();
        $this->enrolled(0.0);

        $this->enroll(0.9)->assertOk();

        $this->assertSame('new_face', $this->student->fresh()->face_review_reason);
        Notification::assertSentTo($this->instructor, CameraFlagNotification::class,
            fn ($n) => str_contains($n->toArray($this->instructor)['message'], "doesn't match the face they enrolled before"));

        // The next lab, matched with the new face, carries a flag for the instructor, once
        $this->labCheck(0.9)->assertOk();
        $this->actingAs($this->student)->postJson(route('laboratories.start', $this->laboratory->id))->assertOk();

        $flag = Anomaly::where('type', 'face_reenrolled')->sole();
        $this->assertSame('medium', $flag->severity);
        $this->assertNull($this->student->fresh()->face_review_reason);
    }

    public function test_scanning_again_after_deleting_face_data_is_flagged_too(): void
    {
        Notification::fake();
        $this->enrolled();
        $this->student->fresh()->deleteFaceData();

        $this->enroll(0.0)->assertOk();

        $this->assertSame('after_deletion', $this->student->fresh()->face_review_reason);
        Notification::assertSentTo($this->instructor, CameraFlagNotification::class);
    }

    public function test_face_data_cannot_change_during_a_lab(): void
    {
        $this->enrolled();
        LabSession::create(['user_id' => $this->student->id, 'lab_id' => $this->laboratory->id, 'status' => 'in_progress']);

        $this->actingAs($this->student)->delete(route('face-enrollment.destroy'))->assertSessionHas('error');
        $this->assertNotNull($this->student->fresh()->faceEnrollment);

        $this->enroll(0.0)->assertStatus(409)->assertJson(['error' => 'lab_in_progress']);
    }

    public function test_deleting_face_data_clears_the_fingerprint_and_the_consent(): void
    {
        $this->enrolled();

        $this->actingAs($this->student)->delete(route('face-enrollment.destroy'))->assertSessionHas('success');

        $student = $this->student->fresh();
        $this->assertSame(0, FaceEnrollment::count());
        $this->assertNull($student->biometric_consent_at);
        $this->assertNull($student->biometric_consent_version);
        $this->assertTrue($student->face_enrolled_before);
    }

    public function test_a_new_face_data_consent_version_asks_for_a_new_scan(): void
    {
        $this->enrolled();
        config(['legal.biometric_version' => '2099-01-01']);

        $this->assertNull($this->student->fresh()->currentFaceEnrollment());
        $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/face-challenge")->assertStatus(409);
    }

    // --- The pre-lab check ----------------------------------------------------------------

    public function test_a_matching_scan_unlocks_the_lab_and_the_match_is_kept_with_the_check(): void
    {
        $enrollment = $this->enrolled(0.0);

        $this->labCheck(0.3)->assertOk()->assertJson(['verified' => true]);
        $this->actingAs($this->student)->postJson(route('laboratories.start', $this->laboratory->id))->assertOk();

        $payload = $this->prelabLog()->payload;
        $this->assertSame('match', $payload['face_match']['result']);
        $this->assertEqualsWithDelta(0.3, $payload['face_match']['distance'], 1e-4);
        $this->assertSame(FaceScan::SERVER_VERIFIED, $payload['face_match']['server_check']);
        $this->assertArrayNotHasKey('server_check', $payload, 'the scan counted the faces already');
        $this->assertStringStartsWith('data:image/jpeg;base64,', $payload['image_base64']);
        $this->assertSame(0, Anomaly::count());
        $this->assertNotNull($enrollment->fresh()->last_matched_at);
    }

    public function test_a_lab_check_turns_one_random_way(): void
    {
        $this->enrolled();
        $seen = [];
        for ($i = 0; $i < 15; $i++) {
            $challenge = $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/face-challenge")->assertOk()->json();
            $this->assertCount(3, $challenge['steps']);
            $this->assertSame(['front', 'blink'], array_slice($challenge['steps'], 1));
            $seen[$challenge['steps'][0]] = true;
        }
        $this->assertEqualsCanonicalizing(['left', 'right'], array_keys($seen));
    }

    public function test_a_weak_match_passes_with_a_flag_for_the_instructor(): void
    {
        $this->enrolled(0.0);

        $this->labCheck(0.55)->assertOk();
        $this->actingAs($this->student)->postJson(route('laboratories.start', $this->laboratory->id))->assertOk();

        $flag = Anomaly::sole();
        $this->assertSame('face_match_weak', $flag->type);
        $this->assertSame('medium', $flag->severity);
        $this->assertSame(Anomaly::DB_SNAPSHOT, $flag->image_path);
        $this->assertSame('weak', $flag->metadata['face_match']['result']);
    }

    public function test_another_face_fails_the_check_and_uses_up_attempts(): void
    {
        $this->enrolled(0.0);

        $this->labCheck(0.8)->assertStatus(422)->assertJson(['error' => 'face_mismatch', 'attempts_used' => 1]);
        $this->labCheck(0.8)->assertStatus(422)->assertJson(['attempts_used' => 2]);
        $this->labCheck(0.8)->assertStatus(423)->assertJson(['error' => 'camera_check_blocked']);

        $this->actingAs($this->student)->postJson(route('laboratories.start', $this->laboratory->id))->assertStatus(403);
    }

    public function test_a_scan_that_is_not_live_fails_the_check(): void
    {
        $this->enrolled(0.0);

        $this->labCheck(0.0, fn (array $m) => array_map(fn ($f) => ['ear' => 0.3] + $f, $m))
            ->assertStatus(422)->assertJson(['error' => 'face_scan_failed', 'attempts_used' => 1]);
    }

    public function test_with_the_scan_service_down_the_browser_measures_decide_and_the_attempt_is_flagged(): void
    {
        $this->enrolled(0.0);
        $this->serverDown = true;

        $this->labCheck(0.1)->assertOk();
        $this->actingAs($this->student)->postJson(route('laboratories.start', $this->laboratory->id))->assertOk();

        $this->assertSame(FaceScan::SERVER_UNAVAILABLE, $this->prelabLog()->payload['face_match']['server_check']);
        $flag = Anomaly::sole();
        $this->assertSame('face_check_unverified', $flag->type);
        $this->assertSame('low', $flag->severity);

        // The browser's word still can't pass another face
        $this->labCheck(0.8)->assertStatus(422)->assertJson(['error' => 'face_mismatch']);
    }

    public function test_an_unenrolled_student_cannot_start_a_lab_but_resumes_one_started_before(): void
    {
        $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/verify-camera", ['status' => 'granted', 'face_count' => 1, 'image_base64' => $this->picture()])
            ->assertStatus(409)->assertJson(['error' => 'face_enrollment_required']);

        $session = LabSession::create(['user_id' => $this->student->id, 'lab_id' => $this->laboratory->id, 'status' => 'in_progress']);
        $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/face-challenge")->assertOk()->assertJson(['required' => false]);
        $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/verify-camera", ['status' => 'granted', 'face_count' => 1, 'image_base64' => $this->picture()])
            ->assertOk();
    }

    public function test_resuming_a_lab_with_another_face_is_refused_and_flagged(): void
    {
        $this->enrolled(0.0);
        $session = LabSession::create(['user_id' => $this->student->id, 'lab_id' => $this->laboratory->id, 'status' => 'in_progress']);
        $challenge = $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/face-challenge")->json();
        $this->travel(5)->seconds();

        $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/verify-camera", [
            'status' => 'granted',
            'face_count' => 1,
            'image_base64' => $this->picture(),
            'face_scan' => ['challenge_id' => $challenge['challenge_id'], 'frames' => $this->scan($challenge['steps'], 0.9)],
        ])->assertStatus(422)->assertJson(['error' => 'face_mismatch']);

        $flag = Anomaly::sole();
        $this->assertSame('face_mismatch', $flag->type);
        $this->assertSame('high', $flag->severity);
        $this->assertSame($session->id, $flag->lab_session_id);
    }

    public function test_instructors_and_everyone_with_face_scans_off_keep_the_face_count_check(): void
    {
        config(['services.face_scan.enabled' => false]);

        $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/face-challenge")->assertOk()->assertJson(['required' => false]);
        $this->actingAs($this->student)->postJson("/v1/labs/{$this->laboratory->id}/verify-camera", ['status' => 'granted', 'face_count' => 1, 'image_base64' => $this->picture()])
            ->assertOk();
        Http::assertNothingSent();
    }

    // --- During the lab -------------------------------------------------------------------

    private function inLab(): LabSession
    {
        $this->enrolled(0.0);

        return LabSession::create(['user_id' => $this->student->id, 'lab_id' => $this->laboratory->id, 'status' => 'in_progress']);
    }

    public function test_a_matching_face_during_the_lab_sends_only_its_fingerprint(): void
    {
        $session = $this->inLab();

        $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/face-match", ['descriptor' => FaceLivenessTest::face(0.2)])
            ->assertOk()->assertJson(['match' => true]);

        Http::assertNothingSent();
        $this->assertSame(0, Anomaly::count());
    }

    public function test_another_face_during_the_lab_is_checked_on_the_server_then_flagged(): void
    {
        $session = $this->inLab();

        $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/face-match", ['descriptor' => FaceLivenessTest::face(0.9)])
            ->assertOk()->assertJson(['match' => false, 'send_picture' => true]);
        Http::assertNothingSent();

        $this->measures = [['face_count' => 1, 'low_light' => false, 'yaw' => 0.0, 'ear' => 0.3, 'descriptor' => FaceLivenessTest::face(0.85)]];
        $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/face-match", ['descriptor' => FaceLivenessTest::face(0.9), 'image_base64' => $this->picture()])
            ->assertOk()->assertJson(['match' => false, 'flagged' => true])
            // A confirmed change of student is a warning, shown on the lab page at once
            ->assertJsonPath('anomaly_warnings.count', 1)
            ->assertJsonPath('anomaly_warnings.latest.message', AnomalyWarnings::STUDENT_MESSAGES['face_mismatch']);

        $flag = Anomaly::sole();
        $this->assertSame('face_mismatch', $flag->type);
        $this->assertSame('high', $flag->severity);
        $this->assertSame(1, $flag->warning_number);
        $this->assertSame(Anomaly::DB_SNAPSHOT, $flag->image_path);
        $this->assertSame(FaceScan::SERVER_VERIFIED, $flag->metadata['face_match']['server_check']);
        $this->assertEqualsWithDelta(0.85, $flag->metadata['face_match']['distance'], 1e-4);
        $this->assertSame(1, $session->fresh()->anomaly_warning_count);
    }

    public function test_three_confirmed_changes_of_student_stop_a_lab_in_automatic_mode(): void
    {
        Notification::fake();
        $this->laboratory->update(['anomaly_mode' => Laboratory::ANOMALY_MODE_AUTOMATIC]);
        $session = $this->inLab();
        $this->measures = [['face_count' => 1, 'low_light' => false, 'yaw' => 0.0, 'ear' => 0.3, 'descriptor' => FaceLivenessTest::face(0.85)]];

        foreach ([1, 2, 3] as $number) {
            if ($number > 1) {
                $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
            }
            $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/face-match", ['descriptor' => FaceLivenessTest::face(0.9), 'image_base64' => $this->picture()])
                ->assertOk()->assertJsonPath('anomaly_warnings.count', $number);
        }

        $session->refresh();
        $this->assertSame('completed', $session->status);
        $this->assertSame(3, $session->anomaly_warning_count);
    }

    public function test_the_server_overrules_a_browser_that_saw_the_wrong_face(): void
    {
        $session = $this->inLab();
        $this->measures = [['face_count' => 1, 'low_light' => false, 'yaw' => 0.0, 'ear' => 0.3, 'descriptor' => FaceLivenessTest::face(0.1)]];

        $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/face-match", ['descriptor' => FaceLivenessTest::face(0.9), 'image_base64' => $this->picture()])
            ->assertOk()->assertJson(['match' => true]);
        $this->assertSame(0, Anomaly::count());
    }

    public function test_with_the_service_down_a_mismatch_is_flagged_on_the_browsers_word_at_medium(): void
    {
        $session = $this->inLab();
        $this->serverDown = true;

        $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/face-match", ['descriptor' => FaceLivenessTest::face(0.9), 'image_base64' => $this->picture()])
            ->assertOk()->assertJson(['flagged' => true])
            // The browser's word alone isn't enough to warn the student: the instructor judges it
            ->assertJsonPath('anomaly_warnings.count', 0);

        $this->assertSame('medium', Anomaly::sole()->severity);
        $this->assertNull(Anomaly::sole()->warning_number);
        $this->assertSame(0, $session->fresh()->anomaly_warning_count);
    }

    public function test_the_in_lab_check_skips_students_without_a_face_and_refuses_junk(): void
    {
        $session = LabSession::create(['user_id' => $this->student->id, 'lab_id' => $this->laboratory->id, 'status' => 'in_progress']);
        $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/face-match", ['descriptor' => FaceLivenessTest::face()])
            ->assertOk()->assertJson(['status' => 'skipped']);

        $this->enrolled();
        $this->actingAs($this->student)->postJson("/v1/sessions/{$session->id}/face-match", ['descriptor' => [1, 2, 3]])
            ->assertStatus(422);
    }

    // --- Keeping and erasing --------------------------------------------------------------

    public function test_signing_in_is_noted_and_face_data_goes_after_a_year_without_one(): void
    {
        Auth::login($this->student);
        $this->assertNotNull($this->student->fresh()->last_login_at);

        $this->enrolled();
        $other = User::create(['name' => 'Active', 'email' => 'active@example.com', 'password' => bcrypt('password'), 'role' => 'student']);
        FaceEnrollment::create(['user_id' => $other->id, 'descriptor' => FaceLivenessTest::face(), 'model' => FaceEnrollment::MODEL, 'consent_version' => config('legal.biometric_version'), 'enrolled_at' => now()->subYears(2)]);
        $other->forceFill(['last_login_at' => now()->subMonths(2)])->save();
        DB::table('face_scan_frames')->insert([
            ['user_id' => $other->id, 'sha256' => str_repeat('a', 64), 'created_at' => now()->subDays(FaceScan::FRAME_HASH_DAYS + 1)],
            ['user_id' => $other->id, 'sha256' => str_repeat('b', 64), 'created_at' => now()],
        ]);
        $this->student->forceFill(['last_login_at' => now()->subMonths(FaceEnrollment::RETENTION_MONTHS)->subDay()])->save();

        $this->artisan('certicode:prune-face-enrollments')->assertSuccessful();

        $this->assertNull($this->student->fresh()->faceEnrollment);
        $this->assertNull($this->student->fresh()->biometric_consent_at);
        $this->assertNotNull($other->fresh()->faceEnrollment, 'signed in recently');
        $this->assertSame([str_repeat('b', 64)], DB::table('face_scan_frames')->pluck('sha256')->all());
    }

    public function test_an_enrollment_with_no_sign_in_since_counts_from_when_it_was_made(): void
    {
        $this->enrolled()->forceFill(['enrolled_at' => now()->subMonths(13)])->save();
        $this->student->forceFill(['last_login_at' => null])->save();

        $this->artisan('certicode:prune-face-enrollments')->assertSuccessful();

        $this->assertSame(0, FaceEnrollment::count());
    }

    public function test_the_data_download_says_a_face_is_enrolled_without_the_fingerprint(): void
    {
        $this->enrolled();

        $export = $this->actingAs($this->student)->get(route('settings.export'))->streamedContent();
        $data = json_decode($export, true);

        $this->assertNotNull($data['face_enrollment']['enrolled_at']);
        $this->assertFalse($data['face_enrollment']['face_fingerprint_included']);
        $this->assertStringNotContainsString('descriptor', $export);
        $this->assertArrayHasKey('biometric_consent_at', $data['profile']);
    }

    public function test_deleting_an_account_erases_its_face_data_even_when_the_name_stays(): void
    {
        $this->enrolled();
        DB::table('face_scan_frames')->insert(['user_id' => $this->student->id, 'sha256' => str_repeat('c', 64), 'created_at' => now()]);
        // A group lab keeps the record (name and grades) and scrubs the rest
        LabSession::create(['user_id' => $this->student->id, 'lab_id' => $this->laboratory->id, 'status' => 'completed', 'group_id' => null]);
        $deletion = app(AccountDeletion::class);

        $deletion->delete($this->student->fresh());

        $this->assertSame(0, FaceEnrollment::count());
        $this->assertSame(0, DB::table('face_scan_frames')->count());
    }

    public function test_the_privacy_policy_terms_and_sign_up_explain_face_data(): void
    {
        $this->get(route('legal.privacy'))->assertOk()
            ->assertSee('id="face-data"', false)
            ->assertSee('Face fingerprint')
            ->assertSee(FaceEnrollment::RETENTION_MONTHS.' months after your last sign-in')
            ->assertSee('Delete face data');
        $this->get(route('legal.terms'))->assertOk()->assertSee('scan their face once');
        $this->get(route('register.show'))->assertOk()->assertSee('scan their face once');
    }
}
