<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A certificate needs a submitted attempt on every lab of the class, on top of the share of labs
 * passed. Submitted means a completed attempt at any grade, one waiting for review included. A
 * live lab the instructor never opened is skipped, since no student could take it.
 */
class CertificateEveryLabTest extends TestCase
{
    use RefreshDatabase;

    private User $instructor;

    private User $student;

    private SchoolClass $class;

    /** @var list<Laboratory> in syllabus order: Loops, Arrays (module 1), Classes (its section) */
    private array $labs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->instructor = $this->user('Prof', 'instructor');
        $this->student = $this->user('Sam Student');
        // Two of three labs passed is 67%, over the 60% threshold
        $this->class = SchoolClass::create(['name' => 'Java 101', 'code' => 'JAVA-101', 'instructor_id' => $this->instructor->id, 'passing_threshold' => 60, 'lab_pass_score' => 70]);
        $this->class->students()->attach($this->student->id, ['status' => 'enrolled']);

        $module = Module::create(['class_id' => $this->class->id, 'title' => 'Basics', 'content' => 'x', 'order_index' => 1]);
        $section = Module::create(['class_id' => $this->class->id, 'parent_id' => $module->id, 'title' => 'Objects', 'content' => 'x', 'order_index' => 1]);
        $this->labs[] = $this->lab($module, 'Loops');
        $this->labs[] = $this->lab($module, 'Arrays');
        $this->labs[] = $this->lab($section, 'Classes');
    }

    private function user(string $name, string $role = 'student'): User
    {
        return User::create(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.com', 'password' => bcrypt('password'), 'role' => $role]);
    }

    private function lab(Module $module, string $title, array $attributes = []): Laboratory
    {
        return Laboratory::create($attributes + ['module_id' => $module->id, 'title' => $title, 'description' => 'x', 'time_limit' => 30, 'tasks_definition' => []]);
    }

    private function attempt(Laboratory $lab, array $attributes = [], ?User $student = null): LabSession
    {
        return LabSession::create($attributes + [
            'lab_id' => $lab->id,
            'user_id' => ($student ?? $this->student)->id,
            'status' => 'completed',
            'started_at' => now()->subHour(),
            'ended_at' => now(),
        ]);
    }

    private function issue(?User $student = null): array
    {
        return Certificate::issueFor($this->class->fresh(), $student ?? $this->student);
    }

    /** Loops and Arrays passed: enough for the threshold, with Classes left to decide. */
    private function passTwoLabs(?User $student = null): void
    {
        $this->attempt($this->labs[0], ['performance_score' => 90], $student);
        $this->attempt($this->labs[1], ['performance_score' => 85], $student);
    }

    public function test_a_passing_share_with_one_lab_missed_earns_no_certificate(): void
    {
        $this->passTwoLabs();

        $result = $this->issue();

        $this->assertNull($result['certificate']);
        $this->assertSame(2, $result['progress']['passed']);
        $this->assertEquals(67, $result['progress']['percent']);
        $this->assertSame(['Classes'], $result['progress']['missing']);
        $this->assertFalse($result['progress']['eligible']);
        $this->assertSame(0, Certificate::count());
    }

    public function test_every_lab_submitted_and_enough_passed_earns_the_certificate(): void
    {
        $this->passTwoLabs();
        // A failing grade still counts as submitted; the threshold judges the grades
        $this->attempt($this->labs[2], ['performance_score' => 10]);

        $result = $this->issue();

        $this->assertNotNull($result['certificate']);
        $this->assertTrue($result['created']);
        $this->assertSame([], $result['progress']['missing']);
        $this->assertTrue($result['progress']['eligible']);
    }

    public function test_every_lab_submitted_is_not_enough_without_the_passing_share(): void
    {
        $this->attempt($this->labs[0], ['performance_score' => 90]);
        $this->attempt($this->labs[1], ['performance_score' => 20]);
        $this->attempt($this->labs[2], ['performance_score' => 10]);

        $result = $this->issue();

        $this->assertNull($result['certificate']);
        $this->assertSame([], $result['progress']['missing']);
    }

    public function test_a_timed_out_or_unfinished_attempt_counts_as_missing(): void
    {
        $this->passTwoLabs();
        $this->attempt($this->labs[2], ['status' => 'abandoned']);

        $this->assertSame(['Classes'], $this->issue()['progress']['missing']);

        $this->attempt($this->labs[2], ['status' => 'in_progress', 'ended_at' => null, 'performance_score' => 95]);

        $result = $this->issue();
        $this->assertNull($result['certificate']);
        $this->assertSame(['Classes'], $result['progress']['missing']);
    }

    public function test_a_grade_waiting_for_review_counts_as_submitted(): void
    {
        $this->passTwoLabs();
        $this->attempt($this->labs[2], ['performance_score' => 40, 'ai_grade_summary' => ['needs_review' => true]]);

        $result = $this->issue();

        $this->assertSame([], $result['progress']['missing']);
        $this->assertSame(1, $result['progress']['under_review']);
        $this->assertNotNull($result['certificate']);
    }

    public function test_a_reopened_attempt_counts_as_missing_until_it_is_submitted_again(): void
    {
        $this->passTwoLabs();
        $attempt = $this->attempt($this->labs[2], ['performance_score' => 50]);
        $attempt->reopen();

        $result = $this->issue();
        $this->assertNull($result['certificate']);
        $this->assertSame(['Classes'], $result['progress']['missing']);

        $attempt->update(['status' => 'completed', 'ended_at' => now()]);

        $this->assertNotNull($this->issue()['certificate']);
    }

    public function test_a_live_lab_never_opened_is_not_required(): void
    {
        $this->passTwoLabs();
        $this->labs[2]->update(['availability_mode' => 'live', 'live_status' => 'not_started']);

        $result = $this->issue();

        $this->assertSame([], $result['progress']['missing']);
        $this->assertNotNull($result['certificate']);
    }

    public function test_a_live_lab_that_was_opened_is_required(): void
    {
        $this->passTwoLabs();

        foreach (['active', 'closed'] as $status) {
            $this->labs[2]->update(['availability_mode' => 'live', 'live_status' => $status]);

            $result = $this->issue();
            $this->assertNull($result['certificate'], "Live lab {$status}");
            $this->assertSame(['Classes'], $result['progress']['missing'], "Live lab {$status}");
        }
    }

    public function test_missing_labs_are_named_in_syllabus_order(): void
    {
        $this->attempt($this->labs[1], ['performance_score' => 90]);

        $this->assertSame(['Loops', 'Classes'], $this->issue()['progress']['missing']);
    }

    public function test_ending_the_class_certifies_only_students_who_submitted_every_lab(): void
    {
        $finisher = $this->user('Fran Finisher');
        $this->class->students()->attach($finisher->id, ['status' => 'enrolled']);
        $this->passTwoLabs();
        $this->passTwoLabs($finisher);
        $this->attempt($this->labs[2], ['performance_score' => 30], $finisher);

        $this->assertSame(1, $this->class->fresh()->concludeAndCertify());

        $this->assertSame([$finisher->id], Certificate::pluck('user_id')->all());
    }

    public function test_the_scheduled_end_applies_the_same_rule(): void
    {
        $this->class->update(['scheduled_end_date' => now()->subMinute()]);
        $this->passTwoLabs();

        $this->assertTrue($this->class->fresh()->concludeIfPastEndDate());

        $this->assertSame('completed', $this->class->fresh()->status);
        $this->assertSame(0, Certificate::count());
    }

    public function test_a_refused_claim_names_the_missing_labs(): void
    {
        $this->passTwoLabs();

        $this->actingAs($this->student)
            ->post(route('classes.claim-certificate', $this->class->id))
            ->assertSessionHas('error', 'A certificate needs a submitted attempt on every lab. Not submitted yet: Classes.');

        $this->assertSame(0, Certificate::count());
    }

    public function test_a_refused_claim_gives_every_reason(): void
    {
        $this->attempt($this->labs[1], ['performance_score' => 90]);

        $this->actingAs($this->student)
            ->post(route('classes.claim-certificate', $this->class->id))
            ->assertSessionHas('error', "You need 70% or more on 60% of this class's labs to claim a certificate. You've passed 1 of 3. A certificate needs a submitted attempt on every lab. Not submitted yet: Loops, Classes.");
    }

    public function test_the_class_page_lists_the_labs_the_student_still_has_to_submit(): void
    {
        $this->passTwoLabs();

        $this->actingAs($this->student)->get("/classes/{$this->class->id}")
            ->assertOk()
            ->assertSee('2 of 3 labs passed at 70% or more')
            ->assertSee('Submit every lab to unlock your certificate. Not submitted yet:')
            ->assertSee('Classes')
            ->assertDontSee('Claim your certificate');
    }

    public function test_the_class_page_offers_the_claim_once_every_lab_is_submitted(): void
    {
        $this->passTwoLabs();
        $this->attempt($this->labs[2], ['performance_score' => 10]);

        $this->actingAs($this->student)->get("/classes/{$this->class->id}")
            ->assertOk()
            ->assertSee('Claim your certificate')
            ->assertDontSee('Not submitted yet');
    }

    public function test_the_gradebook_names_each_students_missing_labs(): void
    {
        $this->passTwoLabs();

        $this->actingAs($this->instructor)->get(route('classes.gradebook', $this->class->id))
            ->assertOk()
            ->assertSee('Not submitted: Classes');
    }
}
