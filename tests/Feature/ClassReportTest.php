<?php

namespace Tests\Feature;

use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\ClassReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ClassReportTest extends TestCase
{
    use RefreshDatabase;

    private User $instructor;

    private User $alice;

    private User $bob;

    private SchoolClass $class;

    private Laboratory $loops;

    private Laboratory $arrays;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-18 10:00:00');

        $this->instructor = $this->user('Prof', 'instructor');
        $this->alice = $this->user('Alice Able');
        $this->bob = $this->user('Bob Baker');
        $this->class = SchoolClass::create(['name' => 'Java 101', 'code' => 'JAVA-101', 'instructor_id' => $this->instructor->id, 'passing_threshold' => 60, 'lab_pass_score' => 70]);
        $this->class->students()->attach($this->alice->id, ['status' => 'enrolled']);
        $this->class->students()->attach($this->bob->id, ['status' => 'enrolled']);

        $module = Module::create(['class_id' => $this->class->id, 'title' => 'Basics', 'content' => 'x', 'order_index' => 1]);
        $this->loops = $this->lab($module, 'Loops');
        $this->arrays = $this->lab($module, 'Arrays');
    }

    private function user(string $name, string $role = 'student'): User
    {
        return User::create(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.com', 'password' => bcrypt('password'), 'role' => $role]);
    }

    private function lab(Module $module, string $title): Laboratory
    {
        return Laboratory::create(['module_id' => $module->id, 'title' => $title, 'description' => 'x', 'time_limit' => 30, 'tasks_definition' => []]);
    }

    private function attempt(User $student, Laboratory $lab, float $score, string $startedAt = '2026-12-10 08:00:00', array $attributes = []): LabSession
    {
        // created_at stays at the test's "now", so a filter on it instead of started_at shows up
        return LabSession::create($attributes + [
            'lab_id' => $lab->id,
            'user_id' => $student->id,
            'status' => 'completed',
            'performance_score' => $score,
            'started_at' => $startedAt,
            'ended_at' => Carbon::parse($startedAt)->addMinutes(20),
        ]);
    }

    private function flag(LabSession $attempt, string $type, string $severity, string $at = '2026-12-10 08:05:00', bool $resolved = false): void
    {
        // Straight to the table: creating the model would run the warning rules, which aren't under test
        DB::table('anomalies')->insert([
            'lab_session_id' => $attempt->id, 'type' => $type, 'severity' => $severity, 'description' => 'x',
            'resolved' => $resolved, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function report(?string $from = null, ?string $to = null, array $sections = ['performance', 'grades', 'proctoring']): ClassReport
    {
        return ClassReport::for($this->class->fresh(), $sections, $from, $to);
    }

    private function download(array $query = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->instructor)->get(route('classes.report.download', $query + [
            'class_id' => $this->class->id,
            'sections' => array_keys(ClassReport::SECTIONS),
        ]));
    }

    public function test_the_instructor_downloads_a_pdf_and_the_download_is_logged(): void
    {
        $this->attempt($this->alice, $this->loops, 90);
        Log::spy();

        $response = $this->download(['from' => '2026-12-01', 'to' => '2026-12-18']);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=Java-101-report-2026-12-18.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        Log::shouldHaveReceived('info')->once()->with('Class report downloaded', [
            'user_id' => $this->instructor->id,
            'class_id' => $this->class->id,
            'sections' => ['performance', 'grades', 'proctoring'],
            'from' => '2026-12-01',
            'to' => '2026-12-18',
        ]);
    }

    public function test_only_the_class_instructor_and_admins_can_use_reports(): void
    {
        $page = route('classes.report', $this->class->id);

        $this->get($page)->assertRedirect(route('login'));
        foreach ([$this->user('Other Prof', 'instructor'), $this->alice] as $outsider) {
            $this->actingAs($outsider)->get($page)->assertForbidden();
            $this->download([], $outsider)->assertForbidden();
        }
        foreach ([$this->instructor, $this->user('Root', 'admin')] as $staff) {
            $this->actingAs($staff)->get($page)->assertOk()->assertSee('Download PDF');
            $this->download([], $staff)->assertOk();
        }
    }

    public function test_the_class_page_links_to_reports_for_staff_only(): void
    {
        $link = route('classes.report', $this->class->id);

        $this->actingAs($this->instructor)->get(route('classes.show', $this->class->id))->assertSee($link);
        $this->actingAs($this->instructor)->get(route('classes.gradebook', $this->class->id))->assertSee($link);
        $this->actingAs($this->alice)->get(route('classes.show', $this->class->id))->assertOk()->assertDontSee($link);
    }

    public function test_bad_choices_are_refused(): void
    {
        $this->download(['sections' => []])->assertSessionHasErrors('sections');
        $this->download(['sections' => ['passwords']])->assertSessionHasErrors('sections.0');
        $this->download(['from' => 'yesterday-ish'])->assertSessionHasErrors('from');
        $this->download(['from' => '2026-12-10', 'to' => '2026-12-01'])->assertSessionHasErrors('to');
    }

    public function test_each_lab_is_summed_up_from_the_best_submitted_grades(): void
    {
        $this->attempt($this->alice, $this->loops, 90);
        $this->attempt($this->alice, $this->loops, 40);
        $this->attempt($this->bob, $this->loops, 60);

        [$loops, $arrays] = $this->report()->labStats;

        $this->assertSame('Loops', $loops['lab']->title);
        $this->assertSame(2, $loops['submitted']);
        $this->assertEquals(75, $loops['average']);
        $this->assertEquals(90, $loops['highest']);
        $this->assertEquals(60, $loops['lowest']);
        $this->assertSame(1, $loops['passed']);

        $this->assertSame(0, $arrays['submitted']);
        $this->assertNull($arrays['average']);
    }

    public function test_the_summary_and_student_rows_agree_with_the_gradebook(): void
    {
        $this->attempt($this->alice, $this->loops, 90);
        $this->attempt($this->alice, $this->arrays, 80);
        $this->attempt($this->bob, $this->loops, 60);

        $report = $this->report();

        $this->assertSame(2, $report->summary['students']);
        $this->assertSame(2, $report->summary['labs']);
        $this->assertSame(3, $report->summary['submitted']);
        $this->assertEqualsWithDelta(76.67, $report->summary['average'], 0.01);
        $this->assertSame(2, $report->summary['passed']);
        $this->assertSame(1, $report->summary['eligible']);

        [$alice, $bob] = $report->studentStats;
        $this->assertSame([2, 2, 85.0], [$alice['submitted'], $alice['passed'], $alice['average']]);
        $this->assertSame([1, 0, 60.0], [$bob['submitted'], $bob['passed'], $bob['average']]);
    }

    public function test_a_date_range_counts_only_attempts_started_and_flags_raised_in_it(): void
    {
        $early = $this->attempt($this->alice, $this->loops, 90, '2026-11-20 08:00:00', ['anomaly_deduction' => 20, 'anomaly_stopped_at' => '2026-11-20 08:10:00']);
        $late = $this->attempt($this->alice, $this->loops, 75, '2026-12-10 23:30:00', ['anomaly_deduction' => 5]);
        $this->flag($early, 'paste_anomaly', 'high', '2026-11-20 08:05:00');
        $this->flag($late, 'no_face', 'medium', '2026-12-10 23:35:00');

        // The last day counts to its end
        $report = $this->report('2026-12-01', '2026-12-10');

        $this->assertEquals(70, $report->labStats[0]['average']);
        $this->assertSame(['no_face'], array_column($report->proctoring['types'], 'type'));
        $this->assertSame([0, 5.0], [$report->proctoring['stopped'], $report->proctoring['deducted']]);
        $this->assertSame(0, $this->report('2026-12-11', null)->summary['submitted']);
        $this->assertSame(2, $this->report()->proctoring['total']);
    }

    public function test_an_attempt_without_a_start_time_counts_on_the_day_it_was_added(): void
    {
        $this->attempt($this->alice, $this->loops, 90, attributes: ['started_at' => null]);

        $this->assertSame(1, $this->report('2026-12-18', '2026-12-18')->summary['submitted']);
        $this->assertSame(0, $this->report('2026-12-01', '2026-12-17')->summary['submitted']);
    }

    public function test_dates_are_days_in_the_viewers_time_zone(): void
    {
        $this->instructor->forceFill(['timezone' => 'Asia/Manila'])->save();
        $this->actingAs($this->instructor);
        // 1 December, 02:00 in Manila
        $this->attempt($this->alice, $this->loops, 90, '2026-11-30 18:00:00');

        $this->assertSame(1, $this->report('2026-12-01', '2026-12-01')->summary['submitted']);
        $this->assertSame(0, $this->report('2026-11-30', '2026-11-30')->summary['submitted']);
    }

    public function test_a_date_range_leaves_out_the_whole_class_results(): void
    {
        $this->attempt($this->alice, $this->loops, 90);

        // Both cover every lab of the class, so they would mislead in a report on one period
        $this->assertStringContainsString('Certificate', $this->report()->html());
        $this->assertStringNotContainsString('Certificate', $this->report('2026-12-01', '2026-12-18')->html());
        $this->assertNull($this->report('2026-12-01', null)->summary['eligible']);
    }

    public function test_proctoring_counts_flags_by_type_student_and_lab(): void
    {
        $alice = $this->attempt($this->alice, $this->loops, 90, attributes: ['anomaly_deduction' => 10, 'anomaly_deduction_reason' => 'x']);
        $bob = $this->attempt($this->bob, $this->arrays, 50, attributes: ['anomaly_stopped_at' => '2026-12-10 08:10:00']);
        $this->flag($alice, 'paste_anomaly', 'high');
        $this->flag($alice, 'paste_anomaly', 'high', resolved: true);
        $this->flag($alice, 'no_face', 'medium');
        $this->flag($bob, 'no_face', 'low');

        $proctoring = $this->report()->proctoring;

        $this->assertSame([4, 3, 2, 1, 10.0], [$proctoring['total'], $proctoring['open'], $proctoring['students_flagged'], $proctoring['stopped'], $proctoring['deducted']]);
        $types = collect($proctoring['types'])->keyBy('type');
        $this->assertSame([2, 2, 0, 0, 1], [$types['paste_anomaly']['total'], $types['paste_anomaly']['high'], $types['paste_anomaly']['medium'], $types['paste_anomaly']['low'], $types['paste_anomaly']['open']]);
        $this->assertSame([2, 0, 1, 1, 2], [$types['no_face']['total'], $types['no_face']['high'], $types['no_face']['medium'], $types['no_face']['low'], $types['no_face']['open']]);

        $students = collect($proctoring['students'])->keyBy(fn ($row) => $row['student']->name);
        $this->assertSame([3, 2, 10.0, 0], [$students['Alice Able']['total'], $students['Alice Able']['open'], $students['Alice Able']['deducted'], $students['Alice Able']['stopped']]);
        $this->assertSame([1, 1, 0.0, 1], [$students['Bob Baker']['total'], $students['Bob Baker']['open'], $students['Bob Baker']['deducted'], $students['Bob Baker']['stopped']]);

        $labs = collect($proctoring['labs'])->keyBy(fn ($row) => $row['lab']->title);
        $this->assertSame([3, 1], [$labs['Loops']['total'], $labs['Arrays']['total']]);
    }

    public function test_other_classes_and_removed_students_stay_out(): void
    {
        $carol = $this->user('Carol Cole');
        $this->flag($this->attempt($carol, $this->loops, 100), 'no_face', 'high');
        $this->flag($this->attempt($this->alice, $this->lab(Module::create([
            'class_id' => SchoolClass::create(['name' => 'Other', 'code' => 'OTHER', 'instructor_id' => $this->instructor->id])->id,
            'title' => 'M', 'content' => 'x', 'order_index' => 1,
        ]), 'Elsewhere'), 100), 'no_face', 'high');

        $report = $this->report();

        $this->assertSame(0, $report->proctoring['total']);
        $this->assertSame(0, $report->summary['submitted']);
        $this->assertStringNotContainsString('Carol', $report->html());
        $this->assertStringNotContainsString('Elsewhere', $report->html());
    }

    public function test_only_the_chosen_sections_are_printed(): void
    {
        $this->attempt($this->alice, $this->loops, 90);

        $html = $this->report(sections: ['grades'])->html();

        $this->assertStringContainsString('Laboratory grades', $html);
        $this->assertStringNotContainsString('Student performance', $html);
        $this->assertStringNotContainsString('Proctoring activity', $html);
    }

    public function test_names_are_escaped(): void
    {
        $this->alice->update(['name' => '<img src=x>Ñoño']);

        $this->assertStringContainsString('&lt;img src=x&gt;Ñoño', $this->report()->html());
    }

    public function test_a_class_without_students_or_labs_still_makes_a_pdf(): void
    {
        $empty = SchoolClass::create(['name' => '???', 'code' => 'EMPTY', 'instructor_id' => $this->instructor->id]);

        $response = $this->download(['class_id' => $empty->id]);

        $response->assertOk();
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('class-report-2026-12-18.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_the_query_count_does_not_grow_with_the_class(): void
    {
        $count = function (): int {
            $class = $this->class->fresh();
            DB::flushQueryLog();
            DB::enableQueryLog();
            ClassReport::for($class, array_keys(ClassReport::SECTIONS))->html();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->flag($this->attempt($this->alice, $this->loops, 90), 'no_face', 'high');
        $small = $count();

        for ($i = 0; $i < 5; $i++) {
            $student = $this->user("Student {$i}");
            $this->class->students()->attach($student->id, ['status' => 'enrolled']);
            $this->flag($this->attempt($student, $this->arrays, 80), 'paste_anomaly', 'high');
        }

        $this->assertSame($small, $count());
    }
}
