<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\LlmEvaluationService;
use App\Support\ClassGradebook;
use Database\Seeders\AlexMercerCertificateCasesSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Alex Mercer's two certificate cases: JAVA210, passed by grade with one lab never submitted
 * (no certificate), and JAVA220, every lab submitted and passed (certificate).
 */
class AlexMercerCertificateCasesSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // .env points at the hosted Supabase database; a seeder test must only touch the
        // test database (SQLite locally, a throwaway Postgres in CI)
        $this->assertStringNotContainsString('supabase', (string) DB::connection()->getConfig('host'));
        config(['services.anthropic.key' => 'mock']);
    }

    private function alex(): User
    {
        return User::where('email', AlexMercerCertificateCasesSeeder::STUDENT_EMAIL)->firstOrFail();
    }

    private function schoolClass(string $code): SchoolClass
    {
        return SchoolClass::where('code', $code)->firstOrFail();
    }

    private function labs(string $code)
    {
        return Laboratory::query()
            ->whereIn('module_id', Module::where('class_id', $this->schoolClass($code)->id)->select('id'))
            ->orderBy('id')
            ->get();
    }

    private function allLabs()
    {
        return $this->labs(AlexMercerCertificateCasesSeeder::MISSING_LAB_CLASS_CODE)
            ->concat($this->labs(AlexMercerCertificateCasesSeeder::COMPLETE_CLASS_CODE));
    }

    /** The seeder as it behaves on the hosted Postgres database. */
    private function hostedSeeder(): AlexMercerCertificateCasesSeeder
    {
        return (new class extends AlexMercerCertificateCasesSeeder
        {
            protected function usesLocalDatabase(): bool
            {
                return false;
            }
        })->setContainer($this->app);
    }

    public function test_alex_passes_java210_by_grade_but_gets_no_certificate_for_the_missing_lab(): void
    {
        Notification::fake();

        $this->seed(AlexMercerCertificateCasesSeeder::class);
        $alex = $this->alex();
        $class = $this->schoolClass(AlexMercerCertificateCasesSeeder::MISSING_LAB_CLASS_CODE);

        $this->assertSame('completed', $class->status);
        $this->assertSame('enrolled', $class->students()->whereKey($alex->id)->first()->pivot->status);

        $progress = $class->certificateProgress($alex);
        $this->assertSame(4, $progress['passed']);
        $this->assertSame(5, $progress['total']);
        $this->assertGreaterThanOrEqual($class->passing_threshold, $progress['percent'], 'passes by share of labs passed');
        $this->assertSame(['Queue: Print Job Scheduler'], $progress['missing']);
        $this->assertFalse($progress['eligible']);

        // The gradebook average counts the missing lab as 0 and still passes
        $row = collect(ClassGradebook::for($class)->rows)->firstWhere('student.id', $alex->id);
        $this->assertGreaterThanOrEqual($class->passing_threshold, $row['average']);
        $this->assertFalse($row['meets']);

        $this->assertFalse(Certificate::where('user_id', $alex->id)->where('class_id', $class->id)->exists());
        Notification::assertNothingSent();
    }

    public function test_alex_finishes_every_java220_lab_and_holds_its_certificate(): void
    {
        $this->seed(AlexMercerCertificateCasesSeeder::class);
        $alex = $this->alex();
        $class = $this->schoolClass(AlexMercerCertificateCasesSeeder::COMPLETE_CLASS_CODE);

        $this->assertSame('completed', $class->status);

        $progress = $class->certificateProgress($alex);
        $this->assertSame(4, $progress['passed']);
        $this->assertSame(4, $progress['total']);
        $this->assertSame([], $progress['missing']);
        $this->assertTrue($progress['eligible']);

        $certificate = Certificate::where('user_id', $alex->id)->where('class_id', $class->id)->firstOrFail();
        $this->assertStringStartsWith('CERT-', $certificate->verification_code);

        $this->actingAs($alex)->get(route('certificates.show', $certificate->id))->assertOk();
    }

    public function test_every_attempt_is_a_final_grade_with_feedback(): void
    {
        $this->seed(AlexMercerCertificateCasesSeeder::class);

        $attempts = LabSession::where('user_id', $this->alex()->id)->get();
        $this->assertCount(8, $attempts);

        foreach ($attempts as $attempt) {
            $this->assertSame('completed', $attempt->status);
            $this->assertFalse($attempt->needsGradeReview());
            $this->assertGreaterThanOrEqual(SchoolClass::DEFAULT_LAB_PASS_SCORE, $attempt->effective_score);
            $this->assertNotSame([], $attempt->studentFeedback()['tasks']);
        }
    }

    public function test_every_starter_fails_its_tasks_and_every_answer_passes(): void
    {
        $this->seed(AlexMercerCertificateCasesSeeder::class);
        $grader = app(LlmEvaluationService::class);
        $student = User::factory()->create(['role' => 'student']);

        foreach ($this->allLabs() as $lab) {
            $session = LabSession::create(['lab_id' => $lab->id, 'user_id' => $student->id, 'status' => 'in_progress', 'started_at' => now()]);

            $untouched = $grader->evaluate($session, $lab->getStarterFilesList()[0]['content'], 'java');
            foreach ($untouched['tasks'] as $task) {
                $this->assertFalse($task['completed'], "{$lab->title}: the untouched starter completes task {$task['id']}");
            }

            $solved = $grader->evaluate($session, $lab->reference_solution, 'java');
            foreach ($solved['tasks'] as $task) {
                $this->assertTrue($task['completed'], "{$lab->title}: the answer misses task {$task['id']}: {$task['feedback']}");
            }
        }
    }

    public function test_every_answer_compiles_and_prints_the_expected_output(): void
    {
        $javac = (new ExecutableFinder)->find('javac');
        $java = (new ExecutableFinder)->find('java');
        if (! $javac || ! $java) {
            $this->markTestSkipped('javac and java are not on PATH.');
        }

        $this->seed(AlexMercerCertificateCasesSeeder::class);

        foreach ($this->allLabs() as $lab) {
            $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'alex-cases-'.$lab->id.'-'.bin2hex(random_bytes(4));
            mkdir($dir);

            try {
                file_put_contents($dir.DIRECTORY_SEPARATOR.'Main.java', $lab->reference_solution);

                $compile = new Process([$javac, '-nowarn', 'Main.java'], $dir);
                $compile->run();
                $this->assertTrue($compile->isSuccessful(), "{$lab->title} does not compile:\n".$compile->getErrorOutput());

                $run = new Process([$java, '-Duser.language=en', '-Duser.country=US', 'Main'], $dir);
                $run->run();
                $this->assertTrue($run->isSuccessful(), "{$lab->title} failed to run:\n".$run->getErrorOutput());

                $this->assertSame(
                    $lab->test_cases[0]['expected'],
                    trim(str_replace("\r\n", "\n", $run->getOutput())),
                    "{$lab->title} prints something else"
                );
            } finally {
                array_map('unlink', glob($dir.DIRECTORY_SEPARATOR.'*'));
                rmdir($dir);
            }
        }
    }

    public function test_the_full_demo_seed_includes_both_cases_for_the_showcase_alex(): void
    {
        $this->seed(DatabaseSeeder::class);
        $alex = $this->alex();

        $this->assertSame('alexmercer', $alex->username, 'the same Alex the showcase seeder creates');
        $this->assertFalse($this->schoolClass(AlexMercerCertificateCasesSeeder::MISSING_LAB_CLASS_CODE)->certificateProgress($alex)['eligible']);
        $this->assertTrue(Certificate::where('user_id', $alex->id)
            ->where('class_id', $this->schoolClass(AlexMercerCertificateCasesSeeder::COMPLETE_CLASS_CODE)->id)
            ->exists());
    }

    public function test_rerunning_keeps_one_of_everything(): void
    {
        $this->seed(AlexMercerCertificateCasesSeeder::class);
        $certificate = Certificate::firstOrFail();

        $this->seed(AlexMercerCertificateCasesSeeder::class);

        $this->assertSame(1, User::where('email', AlexMercerCertificateCasesSeeder::STUDENT_EMAIL)->count());
        $this->assertSame(2, SchoolClass::count());
        $this->assertCount(9, $this->allLabs());
        $this->assertSame(8, LabSession::count());
        $this->assertSame([$certificate->id], Certificate::pluck('id')->all(), 'the certificate is kept, not reissued');
    }

    public function test_a_hosted_database_uses_existing_accounts_and_changes_no_password(): void
    {
        $instructor = User::factory()->create(['email' => AlexMercerCertificateCasesSeeder::INSTRUCTOR_EMAIL, 'role' => 'instructor', 'password' => Hash::make('instructor-secret')]);
        $alex = User::factory()->create(['email' => AlexMercerCertificateCasesSeeder::STUDENT_EMAIL, 'role' => 'student', 'password' => Hash::make('alex-secret')]);

        $this->hostedSeeder()->__invoke();

        $this->assertSame(2, User::count());
        $this->assertTrue(Hash::check('instructor-secret', $instructor->fresh()->password));
        $this->assertTrue(Hash::check('alex-secret', $alex->fresh()->password));
        $this->assertSame(1, Certificate::where('user_id', $alex->id)->count());
    }

    public function test_a_hosted_database_stops_before_writing_when_an_account_is_missing(): void
    {
        User::factory()->create(['email' => AlexMercerCertificateCasesSeeder::INSTRUCTOR_EMAIL, 'role' => 'instructor']);

        try {
            $this->hostedSeeder()->__invoke();
            $this->fail('seeded a hosted database without an account for Alex');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('creates no accounts here', $e->getMessage());
        }

        $this->assertSame(1, User::count());
        $this->assertSame(0, SchoolClass::count());
    }

    public function test_it_stops_and_rolls_back_when_alex_already_holds_the_java210_certificate(): void
    {
        $this->seed(AlexMercerCertificateCasesSeeder::class);
        $class = $this->schoolClass(AlexMercerCertificateCasesSeeder::MISSING_LAB_CLASS_CODE);
        Certificate::create(['user_id' => $this->alex()->id, 'class_id' => $class->id, 'verification_code' => 'CERT-MANUAL0001', 'issued_at' => now()]);
        $class->update(['name' => 'Renamed by hand']);

        try {
            $this->seed(AlexMercerCertificateCasesSeeder::class);
            $this->fail('seeded JAVA210 while Alex holds its certificate');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no certificate', $e->getMessage());
        }

        $this->assertSame('Renamed by hand', $class->fresh()->name, 'the failed run wrote nothing');
    }
}
