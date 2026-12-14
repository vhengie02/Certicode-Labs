<?php

namespace Tests\Feature;

use App\Models\Anomaly;
use App\Models\Competency;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\LabSessionChat;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\StudentCompetency;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Notifications\ClassActivityNotification;
use App\Services\AnomalyWarnings;
use App\Support\ClassGradebook;
use App\Support\FaceScan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Three warnings, then an anomaly action the instructor picks: automatic mode stops and
 * submits the attempt, manual mode alerts the instructor, who stops it or deducts points.
 */
class AnomalyWarningsTest extends TestCase
{
    use RefreshDatabase;

    private User $instructor;

    private User $student;

    private Laboratory $lab;

    private LabSession $session;

    private int $pasteCount = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instructor = User::create(['name' => 'Prof Reyes', 'email' => 'prof@example.com', 'password' => bcrypt('password'), 'role' => 'instructor']);
        $this->student = User::create(['name' => 'Alice Walker', 'email' => 'alice@example.com', 'password' => bcrypt('password'), 'role' => 'student']);

        $class = SchoolClass::create(['name' => 'CS 101', 'code' => 'CS101-W', 'instructor_id' => $this->instructor->id, 'passing_threshold' => 75]);
        $class->students()->attach($this->student->id, ['status' => 'enrolled']);
        $module = Module::create(['class_id' => $class->id, 'title' => 'Module 1', 'content' => 'x', 'order_index' => 0]);

        $this->lab = Laboratory::create([
            'module_id' => $module->id,
            'title' => 'Lab 1: Trees',
            'description' => 'Trees',
            'time_limit' => 60,
            'tasks_definition' => [['id' => 1, 'task' => 'One'], ['id' => 2, 'task' => 'Two']],
        ]);

        $this->session = LabSession::create([
            'lab_id' => $this->lab->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now()->subMinutes(5),
            'completed_tasks' => [1],
        ]);
    }

    private function asExtension(): static
    {
        return $this->withHeaders(['X-Session-Token' => $this->session->issueExtensionToken()]);
    }

    /** Post a distinct suspicious paste, as the extension reports one. */
    private function paste()
    {
        $this->pasteCount++;

        return $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/telemetry", [
            'event_type' => 'paste_anomaly',
            'payload' => [
                'pasted_length' => 150,
                'snippet' => "int copied{$this->pasteCount}() { return {$this->pasteCount}; } // from somewhere else",
                'file' => 'Tree.java',
                'wpm' => 40,
            ],
        ])->assertOk();
    }

    /** Three warnings, each after the cooldown so every one counts. */
    private function threeWarnings()
    {
        $this->paste();
        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->paste();
        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();

        return $this->paste();
    }

    public function test_new_labs_default_to_manual_mode()
    {
        $this->assertSame(Laboratory::ANOMALY_MODE_MANUAL, $this->lab->fresh()->anomaly_mode);
    }

    public function test_a_counted_flag_gives_the_student_a_warning_they_can_read_without_the_details()
    {
        $response = $this->paste();

        $response->assertJsonPath('anomaly_warnings.count', 1)
            ->assertJsonPath('anomaly_warnings.max', 3)
            ->assertJsonPath('anomaly_warnings.latest.number', 1)
            ->assertJsonPath('anomaly_warnings.latest.message', AnomalyWarnings::STUDENT_MESSAGES['paste_anomaly']);
        // The student is never told the flag's details, only that something was seen
        $this->assertStringNotContainsString('copied1', json_encode($response->json('anomaly_warnings')));

        $this->assertSame(1, $this->session->fresh()->anomaly_warning_count);
        $this->assertSame(1, Anomaly::where('lab_session_id', $this->session->id)->value('warning_number'));

        // The extension's session sync and the lab page's ping carry the same warning
        $this->asExtension()->getJson("/api/v1/sessions/{$this->session->id}")
            ->assertJsonPath('anomaly_warnings.count', 1)
            ->assertJsonPath('anomaly_warnings.latest.number', 1);
        $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/ping", ['source' => 'vscode'])
            ->assertJsonPath('anomaly_warnings.count', 1);
    }

    public function test_flags_within_the_cooldown_are_recorded_but_give_no_new_warning()
    {
        $this->paste();
        $this->travel(30)->seconds();
        $this->paste()->assertJsonPath('anomaly_warnings.count', 1);

        $this->assertSame(2, Anomaly::where('lab_session_id', $this->session->id)->count());
        $this->assertSame(1, $this->session->fresh()->anomaly_warning_count);
    }

    public function test_every_chosen_anomaly_type_counts_and_others_do_not()
    {
        $serverVerified = ['face_match' => ['result' => 'mismatch', 'server_check' => FaceScan::SERVER_VERIFIED]];
        foreach (array_keys(AnomalyWarnings::STUDENT_MESSAGES) as $type) {
            $metadata = $type === 'face_mismatch' ? $serverVerified : null;
            $this->assertTrue(AnomalyWarnings::counts(new Anomaly(['type' => $type, 'metadata' => $metadata])), $type);
        }
        // Another face during the lab counts only when the face scan function confirmed it: the
        // browser's word alone, with the function down, waits for the instructor
        $this->assertArrayHasKey('face_mismatch', AnomalyWarnings::STUDENT_MESSAGES);
        $this->assertFalse(AnomalyWarnings::counts(new Anomaly(['type' => 'face_mismatch'])));
        $this->assertFalse(AnomalyWarnings::counts(new Anomaly(['type' => 'face_mismatch', 'metadata' => ['face_match' => ['result' => 'mismatch', 'server_check' => FaceScan::SERVER_UNAVAILABLE]]])));
        // A mismatch when resuming a lab blocks the camera check and is a pre-lab flag
        $this->assertFalse(AnomalyWarnings::counts(new Anomaly(['type' => 'face_mismatch', 'metadata' => $serverVerified + ['pre_lab' => true]])));
        foreach (['too_dark', 'starter_files_kept', 'low_typing_effort', 'camera_check_unusual', 'camera_check_mismatch', 'camera_check_invalid'] as $type) {
            $this->assertFalse(AnomalyWarnings::counts(new Anomaly(['type' => $type])), $type);
        }
        // A pre-lab camera check happens before any coding, so it never counts
        $this->assertFalse(AnomalyWarnings::counts(new Anomaly(['type' => 'no_face', 'metadata' => ['pre_lab' => true]])));
    }

    public function test_camera_idle_and_focus_flags_give_warnings_too()
    {
        // First: the switch count reads telemetry times the database sets, which travel() doesn't move
        foreach (range(1, 3) as $ignored) {
            $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/telemetry", ['event_type' => 'focus_lost'])->assertOk();
        }
        $this->assertSame(1, $this->session->fresh()->anomaly_warning_count);

        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/telemetry", [
            'event_type' => 'webcam_check',
            'payload' => ['face_count' => 2],
        ])->assertOk()->assertJsonPath('anomaly_warnings.latest.message', AnomalyWarnings::STUDENT_MESSAGES['multiple_faces']);

        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/telemetry", [
            'event_type' => 'idle_timeout',
            'payload' => ['idle_minutes' => 12],
        ])->assertOk()->assertJsonPath('anomaly_warnings.count', 3);

        $this->assertSame(3, $this->session->fresh()->anomaly_warning_count);
        $this->assertSame([1, 2, 3], Anomaly::where('lab_session_id', $this->session->id)->whereNotNull('warning_number')->orderBy('id')->pluck('warning_number')->all());
    }

    public function test_a_flag_on_an_ended_attempt_gives_no_warning()
    {
        $this->session->update(['status' => 'completed']);

        Anomaly::create(['lab_session_id' => $this->session->id, 'type' => 'paste_anomaly', 'severity' => 'high', 'description' => 'late']);

        $this->assertSame(0, $this->session->fresh()->anomaly_warning_count);
    }

    public function test_automatic_mode_stops_and_submits_the_attempt_after_the_third_warning()
    {
        Notification::fake();
        $this->lab->update(['anomaly_mode' => Laboratory::ANOMALY_MODE_AUTOMATIC]);
        LabSessionChat::create(['lab_session_id' => $this->session->id, 'user_id' => $this->student->id, 'message' => 'hi']);

        $this->paste();
        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->paste()->assertJsonPath('anomaly_warnings.stopped', false);
        $this->assertSame('in_progress', $this->session->fresh()->status);

        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->paste()
            ->assertJsonPath('anomaly_warnings.count', 3)
            ->assertJsonPath('anomaly_warnings.limit_reached', true)
            ->assertJsonPath('anomaly_warnings.stopped', true);

        $session = $this->session->fresh();
        $this->assertSame('completed', $session->status);
        $this->assertNotNull($session->closed_at);
        $this->assertNotNull($session->anomaly_stopped_at);
        $this->assertNull($session->anomaly_stopped_by, 'The system stopped it, not an instructor');
        // Not graded yet, so it gets the share of tasks done, as a live lab's close does
        $this->assertEquals(50.0, $session->performance_score);
        $this->assertSame(0, LabSessionChat::where('lab_session_id', $session->id)->count());

        Notification::assertSentTo($this->student, ClassActivityNotification::class);
        Notification::assertSentTo($this->instructor, ClassActivityNotification::class);

        // The extension's next sync sees the attempt is over
        $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/ping", ['source' => 'vscode'])
            ->assertJsonPath('is_active', false)
            ->assertJsonPath('anomaly_warnings.stopped', true);
    }

    public function test_automatic_mode_keeps_a_grade_the_attempt_already_has()
    {
        $this->lab->update(['anomaly_mode' => Laboratory::ANOMALY_MODE_AUTOMATIC]);
        $this->session->update(['performance_score' => 82]);

        $this->threeWarnings();

        $this->assertEquals(82.0, $this->session->fresh()->performance_score);
    }

    public function test_manual_mode_alerts_the_instructor_and_leaves_the_attempt_open()
    {
        Notification::fake();

        $this->threeWarnings()
            ->assertJsonPath('anomaly_warnings.limit_reached', true)
            ->assertJsonPath('anomaly_warnings.stopped', false)
            ->assertJsonPath('anomaly_warnings.next_step', 'Your instructor has been alerted and may stop or pause your attempt, or deduct points.');

        $session = $this->session->fresh();
        $this->assertSame('in_progress', $session->status);
        $this->assertNotNull($session->anomaly_limit_reached_at);
        $this->assertTrue($session->needsAnomalyDecision());

        Notification::assertSentTo($this->instructor, ClassActivityNotification::class, fn ($n) => str_contains($n->toArray($this->instructor)['title'] ?? '', 'Decision needed'));
        Notification::assertNotSentTo($this->student, ClassActivityNotification::class);

        // A fourth flag is still recorded for the instructor, but no warning is past the limit
        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->paste()->assertJsonPath('anomaly_warnings.count', 3);
        $this->assertNull(Anomaly::where('lab_session_id', $session->id)->latest('id')->value('warning_number'));
    }

    public function test_instructor_stops_the_attempt_in_manual_mode()
    {
        $this->threeWarnings();

        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-stop', $this->session->id))
            ->assertOk()
            ->assertJsonPath('session.status', 'completed');

        $session = $this->session->fresh();
        $this->assertSame('completed', $session->status);
        $this->assertSame($this->instructor->id, $session->anomaly_stopped_by);
        $this->assertFalse($session->needsAnomalyDecision());
        $this->assertTrue(TelemetryLog::where('lab_session_id', $session->id)->where('event_type', 'anomaly_stop')->exists());

        // Stopping twice says so instead of changing anything
        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-stop', $this->session->id))
            ->assertStatus(409);
    }

    public function test_deduction_comes_off_the_ai_grade_and_the_override_and_never_below_zero()
    {
        $this->threeWarnings();
        $this->session->update(['status' => 'completed', 'performance_score' => 85]);

        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-deduction', $this->session->id), ['points' => 10, 'reason' => 'Pasted code three times'])
            ->assertOk()
            ->assertJsonPath('session.effective_score', 75);

        $session = $this->session->fresh();
        $this->assertEquals(10.0, $session->anomaly_deduction);
        $this->assertSame('Pasted code three times', $session->anomaly_deduction_reason);
        $this->assertSame($this->instructor->id, $session->anomaly_deducted_by);
        $this->assertEquals(85.0, $session->performance_score, 'The AI grade is kept as it was');
        $this->assertNull($session->instructor_grade_override, 'The override is kept apart');
        $this->assertFalse($session->needsAnomalyDecision());

        // An override later is still docked by the deduction
        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.override-grade', $this->session->id), ['override_score' => 90])
            ->assertOk();
        $this->assertEquals(80.0, $this->session->fresh()->effective_score);

        // The SQL form agrees, so gradebooks, reports and competencies see the same grade
        $sql = LabSession::whereKey($this->session->id)->selectRaw(LabSession::effectiveGradeSql().' as grade')->value('grade');
        $this->assertEquals(80.0, (float) $sql);

        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-deduction', $this->session->id), ['points' => 100])
            ->assertOk()
            ->assertJsonPath('session.effective_score', 0);
        $sql = LabSession::whereKey($this->session->id)->selectRaw(LabSession::effectiveGradeSql().' as grade')->value('grade');
        $this->assertEquals(0.0, (float) $sql);

        // Zero points takes the deduction away
        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-deduction', $this->session->id), ['points' => 0])
            ->assertOk()
            ->assertJsonPath('session.effective_score', 90);
        $this->assertNull($this->session->fresh()->anomaly_deduction);
        $this->assertSame(3, TelemetryLog::where('lab_session_id', $this->session->id)->where('event_type', 'anomaly_deduction')->count());
    }

    public function test_deduction_updates_the_students_competency_score()
    {
        $competency = Competency::create(['code' => 'OOP-1', 'name' => 'Objects', 'description' => 'x']);
        $this->lab->competencies()->attach($competency->id);
        $this->threeWarnings();
        $this->session->update(['status' => 'completed', 'performance_score' => 85]);

        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-deduction', $this->session->id), ['points' => 20])
            ->assertOk();

        $score = StudentCompetency::where('user_id', $this->student->id)->where('competency_id', $competency->id)->value('score_achieved');
        $this->assertEquals(65.0, (float) $score);
    }

    public function test_the_gradebook_and_the_certificate_count_the_deducted_grade()
    {
        $this->threeWarnings();
        $this->session->update(['status' => 'completed', 'performance_score' => 80]);
        $class = $this->lab->module->schoolClass;
        $this->assertSame(1, $class->certificateProgress($this->student)['passed']);

        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-deduction', $this->session->id), ['points' => 10])
            ->assertOk();

        // 70 is under the class's lab pass score of 75, so the lab no longer counts
        $this->assertSame(0, $class->fresh()->certificateProgress($this->student)['passed']);
        $cell = ClassGradebook::for($class->fresh())->rows[0]['cells'][$this->lab->id];
        $this->assertEquals(70.0, $cell['score']);
    }

    public function test_points_cannot_be_deducted_before_the_third_warning()
    {
        $this->paste();

        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-deduction', $this->session->id), ['points' => 10])
            ->assertStatus(409);
        $this->assertNull($this->session->fresh()->anomaly_deduction);
    }

    public function test_only_the_class_instructor_can_stop_or_deduct()
    {
        $this->threeWarnings();
        $other = User::create(['name' => 'Other Prof', 'email' => 'other@example.com', 'password' => bcrypt('password'), 'role' => 'instructor']);

        $this->actingAs($other)->postJson(route('instructor.sessions.anomaly-stop', $this->session->id))->assertForbidden();
        $this->actingAs($other)->postJson(route('instructor.sessions.anomaly-deduction', $this->session->id), ['points' => 5])->assertForbidden();
        $this->actingAs($this->student)->postJson(route('instructor.sessions.anomaly-deduction', $this->session->id), ['points' => 5])->assertForbidden();

        $this->assertSame('in_progress', $this->session->fresh()->status);
        $this->assertNull($this->session->fresh()->anomaly_deduction);
    }

    public function test_a_student_cannot_fake_an_instructor_action_through_telemetry()
    {
        foreach (['anomaly_stop', 'anomaly_deduction'] as $event) {
            $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/telemetry", ['event_type' => $event])
                ->assertStatus(422);
        }
    }

    public function test_reopening_starts_the_warnings_over()
    {
        $this->lab->update(['anomaly_mode' => Laboratory::ANOMALY_MODE_AUTOMATIC]);
        $this->threeWarnings();
        $this->assertSame('completed', $this->session->fresh()->status);

        $this->actingAs($this->instructor)->post(route('instructor.sessions.reopen', $this->session->id))->assertRedirect();

        $session = $this->session->fresh();
        $this->assertSame('in_progress', $session->status);
        $this->assertSame(0, $session->anomaly_warning_count);
        $this->assertNull($session->anomaly_stopped_at);
        $this->assertNull($session->anomaly_limit_reached_at);

        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->paste()->assertJsonPath('anomaly_warnings.count', 1);
    }

    public function test_the_lab_form_saves_the_mode()
    {
        $data = [
            'title' => 'Lab 2',
            'description' => 'Graphs',
            'time_limit' => 30,
            'module_id' => $this->lab->module_id,
            'anomaly_mode' => 'automatic',
        ];

        $this->actingAs($this->instructor)->post(route('laboratories.store'), $data)->assertSessionHasNoErrors();
        $created = Laboratory::where('title', 'Lab 2')->firstOrFail();
        $this->assertSame('automatic', $created->anomaly_mode);

        $this->actingAs($this->instructor)->put(route('laboratories.update', $created->id), ['anomaly_mode' => 'manual'] + $data)->assertSessionHasNoErrors();
        $this->assertSame('manual', $created->fresh()->anomaly_mode);

        $this->actingAs($this->instructor)->post(route('laboratories.store'), ['anomaly_mode' => 'expel'] + $data)->assertSessionHasErrors('anomaly_mode');
    }

    public function test_the_student_results_page_shows_the_deduction_and_the_stop()
    {
        $this->threeWarnings();
        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-stop', $this->session->id))->assertOk();
        $this->session->update(['performance_score' => 85]);
        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-deduction', $this->session->id), ['points' => 10, 'reason' => 'Pasted code three times'])
            ->assertOk();

        $this->actingAs($this->student)
            ->get(route('sessions.show', $this->session->id))
            ->assertOk()
            ->assertSee('75%')
            ->assertSee('Stopped after 3 warnings')
            ->assertSee('deducted 10 points for anomaly warnings, from 85%', false)
            ->assertSee('Pasted code three times');
    }

    public function test_the_monitoring_panel_shows_the_warnings_and_the_decision()
    {
        $this->threeWarnings();

        $this->actingAs($this->instructor)
            ->get(route('classes.telemetry', ['class_id' => $this->lab->module->class_id, 'lab' => $this->lab->id]))
            ->assertOk()
            ->assertSee('3/3 warnings')
            ->assertSee('Decide');

        $this->actingAs($this->instructor)
            ->getJson(route('instructor.monitoring.data', $this->lab->id))
            ->assertJsonPath('sessions.0.anomaly_warning_count', 3)
            ->assertJsonPath('sessions.0.needs_anomaly_decision', true);
    }
}
