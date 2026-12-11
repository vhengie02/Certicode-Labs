<?php

namespace Tests\Feature;

use App\Models\Anomaly;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\AnomalyWarnings;
use Database\Seeders\AnomalyStopDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The anomaly stop demo: Alex Mercer's attempt in JAVA290 is in progress at three warnings,
 * waiting for the instructor to stop it or deduct points.
 */
class AnomalyStopDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{email: string, channel: string, title: ?string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        // .env points at the hosted Supabase database; a seeder test must only touch the
        // test database (SQLite locally, a throwaway Postgres in CI)
        $this->assertStringNotContainsString('supabase', (string) DB::connection()->getConfig('host'));

        Event::listen(NotificationSent::class, function (NotificationSent $event) {
            $this->sent[] = [
                'email' => $event->notifiable->email,
                'channel' => $event->channel,
                'title' => $event->notification->toArray($event->notifiable)['title'] ?? null,
            ];
        });
    }

    private function instructor(): User
    {
        return User::where('email', AnomalyStopDemoSeeder::INSTRUCTOR_EMAIL)->firstOrFail();
    }

    private function alex(): User
    {
        return User::where('email', AnomalyStopDemoSeeder::STUDENT_EMAIL)->firstOrFail();
    }

    private function lab(): Laboratory
    {
        return Laboratory::where('title', AnomalyStopDemoSeeder::LAB_TITLE)->firstOrFail();
    }

    private function openAttempt(): LabSession
    {
        return LabSession::where('lab_id', $this->lab()->id)
            ->where('user_id', $this->alex()->id)
            ->where('status', 'in_progress')
            ->sole();
    }

    /** The seeder as it behaves on the hosted Postgres database. */
    private function hostedSeeder(): AnomalyStopDemoSeeder
    {
        return (new class extends AnomalyStopDemoSeeder
        {
            protected function usesLocalDatabase(): bool
            {
                return false;
            }
        })->setContainer($this->app);
    }

    public function test_alex_has_an_attempt_in_progress_at_three_warnings_waiting_for_a_decision(): void
    {
        $this->seed(AnomalyStopDemoSeeder::class);

        $lab = $this->lab();
        $class = SchoolClass::where('code', AnomalyStopDemoSeeder::CLASS_CODE)->sole();
        $this->assertSame('active', $class->status);
        $this->assertSame($this->instructor()->id, $class->instructor_id);
        $this->assertSame('enrolled', $class->students()->whereKey($this->alex()->id)->first()->pivot->status);
        $this->assertSame(Laboratory::ANOMALY_MODE_MANUAL, $lab->anomaly_mode);

        $session = $this->openAttempt();
        $this->assertSame(AnomalyWarnings::MAX_WARNINGS, $session->anomaly_warning_count);
        $this->assertNotNull($session->anomaly_limit_reached_at);
        $this->assertTrue($session->needsAnomalyDecision());
        $this->assertFalse($session->isPastTimeLimit());

        $flags = Anomaly::where('lab_session_id', $session->id)->orderBy('created_at')->get();
        $this->assertSame(['paste_anomaly', 'large_insert', 'external_file_change'], $flags->pluck('type')->all());
        $this->assertSame([1, 2, 3], $flags->pluck('warning_number')->all());
        $this->assertTrue($flags->every(fn (Anomaly $flag) => $flag->metadata['seeded_demo'] === true));

        // What the student is told: the count and the latest warning, never the snippet
        $student = AnomalyWarnings::forStudent($session);
        $this->assertTrue($student['limit_reached']);
        $this->assertFalse($student['stopped']);
        $this->assertSame(AnomalyWarnings::STUDENT_MESSAGES['external_file_change'], $student['latest']['message']);
    }

    public function test_the_instructor_gets_the_decision_alert_in_the_bell_and_no_email(): void
    {
        $this->seed(AnomalyStopDemoSeeder::class);

        $this->assertSame([[
            'email' => AnomalyStopDemoSeeder::INSTRUCTOR_EMAIL,
            'channel' => 'database',
            'title' => 'Decision needed: '.AnomalyStopDemoSeeder::LAB_TITLE,
        ]], $this->sent);
        $this->assertSame(1, $this->instructor()->notifications()->count());
    }

    public function test_monitoring_shows_decide_and_the_instructor_stops_the_attempt(): void
    {
        $this->seed(AnomalyStopDemoSeeder::class);
        $lab = $this->lab();
        $session = $this->openAttempt();

        // Loading monitoring runs the stale-attempt sweep, which must leave the attempt open
        $this->actingAs($this->instructor())
            ->get(route('classes.telemetry', ['class_id' => $lab->module->class_id, 'lab' => $lab->id]))
            ->assertOk()
            ->assertSee('3/3 warnings')
            ->assertSee('Decide');
        $this->assertSame('in_progress', $session->fresh()->status);

        $this->actingAs($this->instructor())
            ->postJson(route('instructor.sessions.anomaly-stop', $session->id))
            ->assertOk()
            ->assertJsonPath('session.status', 'completed');

        $session->refresh();
        $this->assertSame($this->instructor()->id, $session->anomaly_stopped_by);
        $this->assertFalse($session->needsAnomalyDecision());
        // One task of three done, no AI grade yet: the attempt keeps the share of tasks done
        $this->assertEqualsWithDelta(33.33, $session->performance_score, 0.01);

        // Only the seeding was quiet: the student is told about the stop the usual way, email included
        $toAlex = collect($this->sent)->where('email', AnomalyStopDemoSeeder::STUDENT_EMAIL);
        $this->assertEqualsCanonicalizing(['database', 'mail'], $toAlex->pluck('channel')->all());
        $this->assertSame('Lab stopped: '.AnomalyStopDemoSeeder::LAB_TITLE, $toAlex->first()['title']);
    }

    public function test_the_attempt_lasts_30_minutes_without_a_ping(): void
    {
        $this->seed(AnomalyStopDemoSeeder::class);
        $session = $this->openAttempt();

        $this->travel(29)->minutes();
        LabSession::autoExpireStaleSessions($this->lab()->id);
        $this->assertSame('in_progress', $session->fresh()->status);

        $this->travel(2)->minutes();
        LabSession::autoExpireStaleSessions($this->lab()->id);
        $this->assertSame('abandoned', $session->fresh()->status);
    }

    public function test_a_rerun_abandons_the_open_attempt_and_starts_a_new_one(): void
    {
        $this->seed(AnomalyStopDemoSeeder::class);
        $first = $this->openAttempt();

        $this->seed(AnomalyStopDemoSeeder::class);
        $second = $this->openAttempt();

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('abandoned', $first->fresh()->status);
        $this->assertTrue($second->needsAnomalyDecision());
        $this->assertSame(1, SchoolClass::where('code', AnomalyStopDemoSeeder::CLASS_CODE)->count());
        $this->assertSame(1, Laboratory::where('title', AnomalyStopDemoSeeder::LAB_TITLE)->count());
        // The first attempt's flags are kept
        $this->assertSame(3, Anomaly::where('lab_session_id', $first->id)->count());
    }

    public function test_a_rerun_after_a_stop_starts_a_new_attempt_and_keeps_the_stopped_one(): void
    {
        $this->seed(AnomalyStopDemoSeeder::class);
        $stopped = $this->openAttempt();
        $this->actingAs($this->instructor())
            ->postJson(route('instructor.sessions.anomaly-stop', $stopped->id))
            ->assertOk();

        $this->seed(AnomalyStopDemoSeeder::class);

        $this->assertSame('completed', $stopped->fresh()->status);
        $this->assertNotNull($stopped->fresh()->anomaly_stopped_at);
        $this->assertTrue($this->openAttempt()->needsAnomalyDecision());
    }

    public function test_on_the_hosted_database_it_creates_no_accounts_and_writes_nothing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('creates no accounts here');

        try {
            $this->hostedSeeder()->__invoke();
        } finally {
            $this->assertSame(0, User::count());
            $this->assertSame(0, SchoolClass::count());
        }
    }

    public function test_on_the_hosted_database_it_uses_the_existing_accounts(): void
    {
        $instructor = User::create(['name' => 'Dr. Jane Smith', 'email' => AnomalyStopDemoSeeder::INSTRUCTOR_EMAIL, 'password' => Hash::make('a-real-password'), 'role' => 'instructor']);
        $alex = User::create(['name' => 'Alex Mercer', 'email' => AnomalyStopDemoSeeder::STUDENT_EMAIL, 'password' => Hash::make('his-own-password'), 'role' => 'student']);

        $this->hostedSeeder()->__invoke();

        $this->assertSame(2, User::count());
        $this->assertTrue(Hash::check('a-real-password', $instructor->fresh()->password));
        $this->assertTrue(Hash::check('his-own-password', $alex->fresh()->password));
        $this->assertTrue($this->openAttempt()->needsAnomalyDecision());
    }

    public function test_it_refuses_a_student_account_that_is_not_a_student(): void
    {
        User::create(['name' => 'Alex Mercer', 'email' => AnomalyStopDemoSeeder::STUDENT_EMAIL, 'password' => Hash::make('x'), 'role' => 'instructor']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('to be student, not instructor');

        $this->seed(AnomalyStopDemoSeeder::class);
    }
}
