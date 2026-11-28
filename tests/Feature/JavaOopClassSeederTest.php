<?php

namespace Tests\Feature;

use App\Models\ClassPendingStudent;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\LlmEvaluationService;
use Database\Seeders\JavaOopClassSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * JAVA201, the demo class that uses every feature: modules with sections, seven Java labs
 * covering every lab setting, competencies, teams formed three ways, and a pending roster.
 */
class JavaOopClassSeederTest extends TestCase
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

    protected function tearDown(): void
    {
        $this->setStudentsEnv(null);

        parent::tearDown();
    }

    private function setStudentsEnv(?string $value): void
    {
        $key = JavaOopClassSeeder::STUDENTS_ENV;

        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }

        putenv("{$key}={$value}");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }

    private function schoolClass(): SchoolClass
    {
        return SchoolClass::where('code', JavaOopClassSeeder::CLASS_CODE)->firstOrFail();
    }

    private function labs()
    {
        return Laboratory::query()
            ->whereIn('module_id', Module::where('class_id', $this->schoolClass()->id)->select('id'))
            ->orderBy('id')
            ->get();
    }

    private function lab(string $titleStart): Laboratory
    {
        return $this->labs()->first(fn (Laboratory $lab) => str_starts_with($lab->title, $titleStart));
    }

    /** The seeder as it behaves on the hosted Postgres database. */
    private function hostedSeeder(): JavaOopClassSeeder
    {
        return (new class extends JavaOopClassSeeder
        {
            protected function usesLocalDatabase(): bool
            {
                return false;
            }
        })->setContainer($this->app);
    }

    public function test_it_seeds_the_class_with_its_outline_roster_and_competencies(): void
    {
        Notification::fake();

        $this->seed(JavaOopClassSeeder::class);

        $class = $this->schoolClass();
        $this->assertSame(JavaOopClassSeeder::CLASS_NAME, $class->name);
        $this->assertSame(JavaOopClassSeeder::INSTRUCTOR_EMAIL, $class->instructor->email);
        $this->assertSame('active', $class->status);
        $this->assertSame('glyphs', $class->card_pattern);
        $this->assertTrue($class->scheduled_end_date->isFuture());

        $modules = Module::where('class_id', $class->id)->whereNull('parent_id')->orderBy('order_index')->get();
        $this->assertCount(7, $modules);
        $this->assertStringStartsWith('Module 1: Classes and Objects', $modules->first()->title);
        $this->assertSame(12, Module::where('class_id', $class->id)->whereNotNull('parent_id')->count());
        foreach (Module::where('class_id', $class->id)->get() as $module) {
            $this->assertStringContainsString('<h2>', $module->content, "{$module->title} has a lesson");
        }

        $enrolled = $class->students()->wherePivot('status', 'enrolled')->pluck('email')->sort()->values()->all();
        $this->assertSame(array_keys(JavaOopClassSeeder::LOCAL_STUDENTS), $enrolled);
        $this->assertSame(
            array_keys(JavaOopClassSeeder::PENDING_STUDENTS),
            ClassPendingStudent::where('class_id', $class->id)->orderBy('email')->pluck('email')->all()
        );

        $this->assertEqualsCanonicalizing(
            ['COMP-JAVA-OOP', 'COMP-JAVA-INHERITANCE', 'COMP-JAVA-EXCEPTIONS', 'COMP-JAVA-COLLECTIONS'],
            $this->lab('Lab 7')->competencies()->pluck('code')->all()
        );

        Notification::assertNothingSent();
    }

    public function test_the_labs_cover_every_lab_setting(): void
    {
        $this->seed(JavaOopClassSeeder::class);

        $labs = $this->labs();
        $this->assertCount(7, $labs);

        foreach ($labs as $lab) {
            $this->assertNotEmpty($lab->tasks_definition, "{$lab->title} has tasks");
            $this->assertNotEmpty($lab->rubric, "{$lab->title} has a rubric");
            $this->assertNotEmpty($lab->test_cases[0]['expected'], "{$lab->title} has expected output");
            $this->assertSame('Main.java', $lab->getStarterFilesList()[0]['name'], "{$lab->title} opens on Main.java");
            $this->assertNotEmpty($lab->competencies, "{$lab->title} assesses a competency");
        }

        $this->assertSame(3, $this->lab('Lab 1')->attemptLimit());
        $this->assertTrue($this->lab('Lab 1')->due_at->isFuture());
        $this->assertNull($this->lab('Lab 2')->attemptLimit(), 'Lab 2 allows unlimited attempts');

        $live = $this->lab('Lab 3');
        $this->assertTrue($live->isLiveLab());
        $this->assertSame('not_started', $live->live_status);
        $this->assertNull($live->due_at);

        $this->assertSame(['instructor', 'students', 'random'], [
            $this->lab('Lab 4')->team_formation,
            $this->lab('Lab 6')->team_formation,
            $this->lab('Lab 7')->team_formation,
        ]);
        $this->assertSame(4, $labs->where('is_group_lab', false)->count());

        $readOnly = $labs->flatMap(fn (Laboratory $lab) => collect($lab->getStarterFilesList())->where('is_readonly', true)->pluck('name'));
        $this->assertEqualsCanonicalizing(['GradeScale.java', 'Employee.java', 'Item.java', 'ItemUnavailableException.java'], $readOnly->all());
    }

    public function test_teams_are_formed_by_the_instructor_drawn_at_random_or_left_to_students(): void
    {
        $this->seed(JavaOopClassSeeder::class);

        $instructorLab = $this->lab('Lab 4');
        $this->assertSame(['Team Polymorph'], $instructorLab->groups()->pluck('name')->all());
        $this->assertCount(3, $instructorLab->groups()->first()->members);

        $this->assertSame(0, $this->lab('Lab 6')->groups()->count(), 'students pick their own teams');

        $drawn = $this->lab('Lab 7')->groups()->with('members')->get()->flatMap->members->pluck('email')->sort()->values()->all();
        $this->assertSame(array_keys(JavaOopClassSeeder::LOCAL_STUDENTS), $drawn, 'every student is drawn into a capstone team');
    }

    public function test_every_starter_fails_its_tasks_and_every_answer_passes(): void
    {
        $this->seed(JavaOopClassSeeder::class);
        $student = User::where('email', array_key_first(JavaOopClassSeeder::LOCAL_STUDENTS))->firstOrFail();
        $grader = app(LlmEvaluationService::class);

        foreach ($this->labs() as $lab) {
            $session = LabSession::create(['lab_id' => $lab->id, 'user_id' => $student->id, 'status' => 'in_progress', 'started_at' => now()]);
            $files = $lab->getStarterFilesList();

            $untouched = $grader->evaluate($session, $files[0]['content'], 'java', [], array_slice($files, 1));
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

        $this->seed(JavaOopClassSeeder::class);

        foreach ($this->labs() as $lab) {
            $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'java201-'.$lab->id.'-'.bin2hex(random_bytes(4));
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

    public function test_an_enrolled_student_can_start_an_open_lab_but_not_a_live_one_before_it_opens(): void
    {
        $this->seed(JavaOopClassSeeder::class);
        $student = User::where('email', array_key_first(JavaOopClassSeeder::LOCAL_STUDENTS))->firstOrFail();

        $open = $this->lab('Lab 1');
        $this->actingAs($student)->withCameraCheck($open->id)
            ->post(route('laboratories.start', $open->id))
            ->assertSessionMissing('error');
        $this->assertSame(1, $open->attemptsUsedBy($student));

        $live = $this->lab('Lab 3');
        $this->actingAs($student)->withCameraCheck($live->id)
            ->post(route('laboratories.start', $live->id));
        $this->assertSame(0, $live->attemptsUsedBy($student), 'a live lab stays closed until the instructor opens it');
    }

    public function test_rerunning_updates_content_but_keeps_live_state_due_dates_and_teams(): void
    {
        $this->seed(JavaOopClassSeeder::class);

        $live = $this->lab('Lab 3');
        $live->update(['live_status' => 'active', 'live_started_at' => now()]);
        $due = $this->lab('Lab 1')->due_at;
        $teams = $this->lab('Lab 7')->groups()->pluck('id')->all();
        $this->lab('Lab 1')->update(['description' => 'edited by hand']);

        $this->travel(3)->days();
        $this->seed(JavaOopClassSeeder::class);

        $this->assertSame(1, SchoolClass::where('code', JavaOopClassSeeder::CLASS_CODE)->count());
        $this->assertCount(7, $this->labs());
        $this->assertSame(19, Module::where('class_id', $this->schoolClass()->id)->count());
        $this->assertSame('active', $this->lab('Lab 3')->live_status);
        $this->assertTrue($due->equalTo($this->lab('Lab 1')->due_at));
        $this->assertSame($teams, $this->lab('Lab 7')->groups()->pluck('id')->all());
        $this->assertSame(1, $this->lab('Lab 4')->groups()->count());
        $this->assertStringStartsWith('Build a `Book` class', $this->lab('Lab 1')->description);
    }

    public function test_a_hosted_database_enrolls_only_existing_students_and_creates_no_accounts(): void
    {
        $instructor = User::create(['name' => 'Dr. Jane Smith', 'email' => JavaOopClassSeeder::INSTRUCTOR_EMAIL, 'password' => Hash::make('a-strong-instructor-password'), 'role' => 'instructor']);
        $ana = User::create(['name' => 'Ana', 'email' => 'ana@gmail.com', 'password' => Hash::make('her-own-password'), 'role' => 'student']);
        $ben = User::create(['name' => 'Ben', 'email' => 'Ben@Gmail.com', 'password' => Hash::make('his-own-password'), 'role' => 'student']);

        $this->setStudentsEnv(' ana@gmail.com, ben@gmail.com ');
        $this->hostedSeeder()->__invoke();

        $this->assertSame(3, User::count(), 'no account was created');
        $this->assertEqualsCanonicalizing([$ana->id, $ben->id], $this->schoolClass()->students()->pluck('users.id')->all());
        $this->assertSame($instructor->id, $this->schoolClass()->instructor_id);
        $this->assertTrue(Hash::check('a-strong-instructor-password', $instructor->fresh()->password), 'the instructor password is untouched');
        $this->assertTrue(Hash::check('her-own-password', $ana->fresh()->password));
    }

    public function test_a_hosted_database_stops_before_writing_when_an_account_is_missing(): void
    {
        User::create(['name' => 'Ana', 'email' => 'ana@gmail.com', 'password' => Hash::make('x'), 'role' => 'student']);

        $cases = [
            'no instructor' => ['ana@gmail.com', 'needs an instructor account'],
        ];
        foreach ($cases as $label => [$emails, $message]) {
            $this->assertHostedRunFails($emails, $message, $label);
        }

        User::create(['name' => 'Dr. Jane Smith', 'email' => JavaOopClassSeeder::INSTRUCTOR_EMAIL, 'password' => Hash::make('x'), 'role' => 'instructor']);

        $this->assertHostedRunFails(null, 'needs '.JavaOopClassSeeder::STUDENTS_ENV, 'no student list');
        $this->assertHostedRunFails('ana@gmail.com,nobody@gmail.com', 'nobody@gmail.com', 'a student without an account');
        $this->assertHostedRunFails('ana@gmail.com,'.JavaOopClassSeeder::INSTRUCTOR_EMAIL, 'only enrolls student accounts', 'an instructor in the student list');

        $this->assertSame(0, SchoolClass::count());
        $this->assertSame(0, Laboratory::count());
        $this->assertSame(2, User::count());
    }

    private function assertHostedRunFails(?string $emails, string $message, string $label): void
    {
        $this->setStudentsEnv($emails);

        try {
            $this->hostedSeeder()->__invoke();
            $this->fail("seeded a hosted database with {$label}");
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage(), $label);
        }
    }
}
