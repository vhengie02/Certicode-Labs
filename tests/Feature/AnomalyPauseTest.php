<?php

namespace Tests\Feature;

use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Notifications\ClassActivityNotification;
use App\Services\AnomalyWarnings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Pausing an attempt after anomaly warnings: the lab's pause mode pauses it at the third
 * warning, and in manual mode the instructor can pause it. A paused attempt takes no grading,
 * its time limit stands still, and only the instructor resumes it (with the warnings started
 * over) or stops it.
 */
class AnomalyPauseTest extends TestCase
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

        $class = SchoolClass::create(['name' => 'CS 101', 'code' => 'CS101-P', 'instructor_id' => $this->instructor->id, 'passing_threshold' => 75]);
        $class->students()->attach($this->student->id, ['status' => 'enrolled']);
        $module = Module::create(['class_id' => $class->id, 'title' => 'Module 1', 'content' => 'x', 'order_index' => 0]);

        $this->lab = Laboratory::create([
            'module_id' => $module->id,
            'title' => 'Lab 1: Trees',
            'description' => 'Trees',
            'time_limit' => 60,
            'tasks_definition' => [['id' => 1, 'task' => 'One'], ['id' => 2, 'task' => 'Two']],
            'anomaly_mode' => Laboratory::ANOMALY_MODE_PAUSE,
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

    private function ping()
    {
        return $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/ping")->assertOk();
    }

    public function test_pause_mode_pauses_the_attempt_at_the_third_warning()
    {
        Notification::fake();

        $this->paste()->assertJsonPath('anomaly_warnings.next_step', 'After 3 warnings your attempt is paused until your instructor resumes or stops it.');
        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->paste();
        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->paste()
            ->assertJsonPath('anomaly_warnings.paused', true)
            ->assertJsonPath('anomaly_warnings.stopped', false)
            ->assertJsonPath('anomaly_warnings.next_step', 'Your attempt is paused after 3 warnings. Your instructor will resume or stop it.');

        $session = $this->session->fresh();
        $this->assertSame('in_progress', $session->status);
        $this->assertTrue($session->isPaused());
        $this->assertNull($session->paused_by);
        $this->assertTrue($session->needsAnomalyDecision());

        Notification::assertSentTo($this->student, ClassActivityNotification::class, fn ($n) => str_contains($n->toArray($this->student)['title'] ?? '', 'Lab paused'));
        Notification::assertSentTo($this->instructor, ClassActivityNotification::class, fn ($n) => str_contains($n->toArray($this->instructor)['title'] ?? '', 'Attempt paused'));
    }

    public function test_a_paused_attempt_takes_no_grading()
    {
        $this->threeWarnings();

        foreach (['check-progress', 'submit'] as $action) {
            $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/{$action}", ['code' => 'class Tree {}', 'language' => 'java'])
                ->assertStatus(409)
                ->assertJsonPath('error', 'attempt_paused')
                ->assertJsonPath('message', 'Your attempt is paused after 3 anomaly warnings. Your instructor will resume or stop it.');
        }

        $this->assertSame('in_progress', $this->session->fresh()->status);
        $this->assertFalse($this->session->fresh()->acceptsWork());
    }

    public function test_the_time_limit_stands_still_while_paused()
    {
        $this->threeWarnings();
        $pausedAt = $this->session->fresh()->paused_at;
        $remainingAtPause = 3600 - (int) $this->session->fresh()->started_at->diffInSeconds($pausedAt, true);

        $this->ping()->assertJsonPath('time_remaining_seconds', $remainingAtPause);

        // Two hours paused: past the hour's limit, and long without a heartbeat
        $this->travel(2)->hours();
        $this->assertFalse($this->session->fresh()->isPastTimeLimit());
        LabSession::autoExpireStaleSessions($this->lab->id);
        $this->assertSame('in_progress', $this->session->fresh()->status);
        $this->ping()->assertJsonPath('time_remaining_seconds', $remainingAtPause);

        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-resume', $this->session->id))->assertOk();

        $session = $this->session->fresh();
        $this->assertSame(7200, $session->paused_seconds);
        $this->ping()->assertJsonPath('time_remaining_seconds', $remainingAtPause);
        $this->assertTrue($session->acceptsWork());

        // The clock runs again from where it stopped
        $this->travel($remainingAtPause + LabSession::LATE_GRACE_SECONDS + 1)->seconds();
        $this->assertTrue($this->session->fresh()->isPastTimeLimit());
    }

    public function test_time_spent_leaves_out_the_pause()
    {
        $this->threeWarnings();
        $spentAtPause = $this->session->fresh()->timeSpentSeconds();

        $this->travel(20)->minutes();
        $this->assertSame($spentAtPause, $this->session->fresh()->timeSpentSeconds());

        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-stop', $this->session->id))->assertOk();
        $this->assertSame($spentAtPause, $this->session->fresh()->timeSpentSeconds());
    }

    public function test_resuming_starts_the_warnings_over_and_tells_the_student()
    {
        Notification::fake();
        $this->threeWarnings();

        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-resume', $this->session->id))
            ->assertOk()
            ->assertJsonPath('session.paused', false);

        $session = $this->session->fresh();
        $this->assertFalse($session->isPaused());
        $this->assertSame(0, $session->anomaly_warning_count);
        $this->assertNull($session->anomaly_limit_reached_at);
        $this->assertFalse($session->needsAnomalyDecision());
        $this->assertTrue(TelemetryLog::where('lab_session_id', $session->id)->where('event_type', 'anomaly_resume')->exists());
        Notification::assertSentTo($this->student, ClassActivityNotification::class, fn ($n) => str_contains($n->toArray($this->student)['title'] ?? '', 'Lab resumed'));

        // Three more warnings pause it again
        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->threeWarnings()->assertJsonPath('anomaly_warnings.paused', true);
        $this->assertTrue($this->session->fresh()->isPaused());
    }

    public function test_the_instructor_can_stop_a_paused_attempt()
    {
        $this->threeWarnings();

        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-stop', $this->session->id))
            ->assertOk()
            ->assertJsonPath('session.status', 'completed');

        $session = $this->session->fresh();
        $this->assertFalse($session->isPaused());
        $this->assertNotNull($session->anomaly_stopped_at);

        // Nothing to resume once it has ended
        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-resume', $this->session->id))->assertStatus(409);
    }

    public function test_in_manual_mode_the_instructor_pauses_after_the_third_warning()
    {
        Notification::fake();
        $this->lab->update(['anomaly_mode' => Laboratory::ANOMALY_MODE_MANUAL]);

        $this->paste();
        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-pause', $this->session->id))->assertStatus(409);
        $this->assertFalse($this->session->fresh()->isPaused());

        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->paste();
        $this->travel(AnomalyWarnings::COOLDOWN_SECONDS + 1)->seconds();
        $this->paste()->assertJsonPath('anomaly_warnings.paused', false);

        $this->actingAs($this->instructor)
            ->postJson(route('instructor.sessions.anomaly-pause', $this->session->id))
            ->assertOk()
            ->assertJsonPath('session.paused', true);

        $session = $this->session->fresh();
        $this->assertTrue($session->isPaused());
        $this->assertSame($this->instructor->id, $session->paused_by);
        $this->assertTrue(TelemetryLog::where('lab_session_id', $session->id)->where('event_type', 'anomaly_pause')->exists());
        Notification::assertSentTo($this->student, ClassActivityNotification::class, fn ($n) => str_contains($n->toArray($this->student)['title'] ?? '', 'Lab paused'));
        $this->ping()->assertJsonPath('anomaly_warnings.paused', true)
            ->assertJsonPath('anomaly_warnings.next_step', 'Your instructor paused your attempt after 3 warnings. They will resume or stop it.');

        // Pausing twice says so instead of changing anything
        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-pause', $this->session->id))->assertStatus(409);
    }

    public function test_an_attempt_that_is_not_paused_cannot_be_resumed()
    {
        $this->paste();

        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-resume', $this->session->id))->assertStatus(409);
        $this->assertSame(1, $this->session->fresh()->anomaly_warning_count);
    }

    public function test_only_the_class_instructor_can_pause_or_resume()
    {
        $this->lab->update(['anomaly_mode' => Laboratory::ANOMALY_MODE_MANUAL]);
        $this->threeWarnings();
        $other = User::create(['name' => 'Other Prof', 'email' => 'other@example.com', 'password' => bcrypt('password'), 'role' => 'instructor']);

        $this->actingAs($other)->postJson(route('instructor.sessions.anomaly-pause', $this->session->id))->assertForbidden();
        $this->actingAs($this->student)->postJson(route('instructor.sessions.anomaly-pause', $this->session->id))->assertForbidden();
        $this->assertFalse($this->session->fresh()->isPaused());

        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-pause', $this->session->id))->assertOk();
        $this->actingAs($other)->postJson(route('instructor.sessions.anomaly-resume', $this->session->id))->assertForbidden();
        $this->actingAs($this->student)->postJson(route('instructor.sessions.anomaly-resume', $this->session->id))->assertForbidden();
        $this->assertTrue($this->session->fresh()->isPaused());
    }

    public function test_a_student_cannot_fake_a_pause_or_resume_through_telemetry()
    {
        foreach (['anomaly_pause', 'anomaly_resume'] as $event) {
            $this->asExtension()->postJson("/api/v1/sessions/{$this->session->id}/telemetry", ['event_type' => $event])
                ->assertStatus(422);
        }
    }

    public function test_reopening_clears_the_pause()
    {
        $this->threeWarnings();
        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-stop', $this->session->id))->assertOk();

        $this->actingAs($this->instructor)->post(route('instructor.sessions.reopen', $this->session->id))->assertRedirect();

        $session = $this->session->fresh();
        $this->assertSame('in_progress', $session->status);
        $this->assertFalse($session->isPaused());
        $this->assertSame(0, $session->paused_seconds);
        $this->assertTrue($session->acceptsWork());
    }

    public function test_a_live_lab_attempt_takes_no_work_while_paused_and_its_countdown_runs_on()
    {
        $this->lab->update(['availability_mode' => 'live', 'live_status' => 'active', 'live_started_at' => now(), 'live_duration_minutes' => 60]);
        $this->threeWarnings();

        $session = $this->session->fresh();
        $this->assertTrue($session->isPaused());
        $this->assertFalse($session->acceptsWork());

        $this->actingAs($this->instructor)->postJson(route('instructor.sessions.anomaly-resume', $this->session->id))->assertOk();
        $this->assertTrue($this->session->fresh()->acceptsWork());
    }

    public function test_the_lab_form_saves_pause_mode()
    {
        $data = [
            'title' => 'Lab 2',
            'description' => 'Graphs',
            'time_limit' => 30,
            'module_id' => $this->lab->module_id,
            'anomaly_mode' => 'pause',
        ];

        $this->actingAs($this->instructor)->post(route('laboratories.store'), $data)->assertSessionHasNoErrors();
        $this->assertSame('pause', Laboratory::where('title', 'Lab 2')->firstOrFail()->anomaly_mode);

        $this->actingAs($this->instructor)->get(route('laboratories.edit', Laboratory::where('title', 'Lab 2')->value('id')))
            ->assertOk()
            ->assertSee('Pause and wait for me');
    }

    public function test_the_monitoring_panel_shows_a_paused_attempt_and_its_actions()
    {
        $this->threeWarnings();

        $this->actingAs($this->instructor)
            ->get(route('classes.telemetry', ['class_id' => $this->lab->module->class_id, 'lab' => $this->lab->id]))
            ->assertOk()
            ->assertSee('Paused')
            ->assertSee('Resume the attempt')
            ->assertSee('Stop and submit the attempt');

        $this->actingAs($this->instructor)
            ->getJson(route('instructor.monitoring.data', $this->lab->id))
            ->assertJsonPath('sessions.0.paused', true);
    }

    public function test_the_lab_page_has_the_paused_notice()
    {
        $this->actingAs($this->student)
            ->get(route('laboratories.show', $this->lab->id))
            ->assertOk()
            ->assertSee('Your attempt is paused');
    }
}
