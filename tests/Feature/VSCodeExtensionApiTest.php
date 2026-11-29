<?php

namespace Tests\Feature;

use App\Models\Competency;
use App\Models\Group;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VSCodeExtensionApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $student;

    protected Laboratory $laboratory;

    protected function setUp(): void
    {
        parent::setUp();

        // Create users
        $this->student = User::create([
            'name' => 'Jane Student',
            'email' => 'student@example.com',
            'password' => bcrypt('password'),
            'role' => 'student',
        ]);

        // Create a Java laboratory exercise
        $this->laboratory = Laboratory::create([
            'title' => 'Java Exceptions & OOP Test',
            'description' => 'Test description.',
            'time_limit' => 30,
            'is_group_lab' => false,
            'tasks_definition' => [
                [
                    'id' => 1,
                    'task' => 'Create custom InvalidAgeException class extending Exception',
                    'command' => 'regex:class\s+InvalidAgeException\s+extends\s+Exception',
                ],
                [
                    'id' => 2,
                    'task' => 'Create Student class with private name and age fields',
                    'command' => 'regex:private\s+String\s+name|private\s+int\s+age',
                ],
            ],
            'reference_solution' => '// Solution code',
            'rubric' => 'Rubric text',
            'test_cases' => [
                ['input' => '', 'expected' => 'expected output'],
            ],
        ]);
    }

    /**
     * Test retrieving active session info via API.
     */
    public function test_can_retrieve_session_info(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $response = $this->actingAs($this->student)
            ->getJson("/api/v1/sessions/{$session->id}");

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'session_id',
            'status',
            'elapsed_seconds',
            'time_remaining_seconds',
            'completed_tasks',
            'laboratory' => [
                'title',
                'description',
                'tasks_definition',
            ],
        ]);
    }

    /**
     * Closing VS Code reports a disconnect, so the browser page leaves the lab.
     * A later extension ping (VS Code reopened) connects again.
     */
    public function test_vscode_disconnect_marks_session_as_closed_until_next_ping(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/ping", ['source' => 'vscode'])
            ->assertOk();

        $this->getJson("/v1/sessions/{$session->id}")
            ->assertOk()
            ->assertJson(['vscode_connected' => true, 'vscode_closed' => false]);

        $this->postJson("/api/v1/sessions/{$session->id}/vscode-disconnect", ['source' => 'vscode'])
            ->assertOk();

        $this->assertDatabaseHas('telemetry_logs', [
            'lab_session_id' => $session->id,
            'event_type' => 'vscode_disconnected',
        ]);
        // A reload shuts the extension down the same way, so the page waits before leaving
        $this->getJson("/v1/sessions/{$session->id}")
            ->assertOk()
            ->assertJson(['vscode_connected' => false, 'vscode_closed' => false, 'vscode_reconnecting' => true]);

        $this->travel(13)->seconds();
        $this->getJson("/v1/sessions/{$session->id}")
            ->assertOk()
            ->assertJson(['vscode_connected' => false, 'vscode_closed' => true, 'vscode_reconnecting' => false]);

        $this->postJson("/api/v1/sessions/{$session->id}/ping", ['source' => 'vscode'])
            ->assertOk();

        $this->getJson("/v1/sessions/{$session->id}")
            ->assertOk()
            ->assertJson(['vscode_connected' => true, 'vscode_closed' => false]);
    }

    public function test_leaving_the_session_in_vscode_closes_the_lab_page_right_away(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);
        $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/ping", ['source' => 'vscode'])
            ->assertOk();

        $this->postJson("/api/v1/sessions/{$session->id}/end")->assertOk();

        // The attempt stays open, but no reload is coming, so the page doesn't wait
        $this->getJson("/v1/sessions/{$session->id}")
            ->assertOk()
            ->assertJson([
                'status' => 'in_progress',
                'vscode_connected' => false,
                'vscode_closed' => true,
                'vscode_reconnecting' => false,
            ]);

        // Coming back to the attempt connects again
        $this->postJson("/api/v1/sessions/{$session->id}/ping", ['source' => 'vscode'])
            ->assertOk();

        $this->getJson("/v1/sessions/{$session->id}")
            ->assertOk()
            ->assertJson(['vscode_connected' => true, 'vscode_closed' => false]);
    }

    public function test_a_window_reload_that_resumes_in_time_never_counts_as_closed(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);
        $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/ping", ['source' => 'vscode'])
            ->assertOk();

        $this->postJson("/api/v1/sessions/{$session->id}/vscode-disconnect", ['source' => 'vscode'])->assertOk();
        $this->travel(5)->seconds();
        // The reloaded window resumes the session and pings again
        $this->postJson("/api/v1/sessions/{$session->id}/ping", ['source' => 'vscode'])->assertOk();
        $this->travel(60)->seconds();

        $this->getJson("/v1/sessions/{$session->id}")
            ->assertOk()
            ->assertJson(['vscode_closed' => false, 'vscode_reconnecting' => false]);
    }

    /**
     * The extension reports its version on every request; old builds are flagged as outdated.
     */
    public function test_extension_version_is_checked_against_minimum(): void
    {
        config(['services.vscode_extension.min_version' => '1.6.0']);
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);
        $this->actingAs($this->student);

        // Nothing known until the extension pings.
        $this->getJson("/v1/sessions/{$session->id}")
            ->assertJson(['extension_outdated' => null, 'extension_min_version' => '1.6.0']);

        // Builds from before version reporting send no header.
        $this->postJson("/api/v1/sessions/{$session->id}/ping", ['source' => 'vscode'])
            ->assertJson(['extension_outdated' => true]);

        $this->withHeaders(['X-Extension-Version' => '1.5.0'])
            ->postJson("/api/v1/sessions/{$session->id}/ping", ['source' => 'vscode'])
            ->assertJson(['extension_outdated' => true, 'extension_version' => '1.5.0']);

        $this->withHeaders(['X-Extension-Version' => '1.6.0', 'X-Client' => 'vscode'])
            ->getJson("/api/v1/sessions/{$session->id}")
            ->assertJson(['extension_outdated' => false, 'extension_version' => '1.6.0']);

        // The browser page reads the version the extension reported.
        $this->withHeaders(['X-Extension-Version' => '', 'X-Client' => ''])
            ->getJson("/v1/sessions/{$session->id}")
            ->assertJson(['extension_outdated' => false, 'extension_version' => '1.6.0']);
    }

    /**
     * Browser pings keep last_ping_at fresh, so they must not count as VS Code being open.
     */
    public function test_browser_ping_does_not_count_as_vscode_connected(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
            'wpm' => 40,
            'keystroke_count' => 200,
        ]);

        $this->actingAs($this->student)
            ->postJson("/v1/sessions/{$session->id}/ping", ['face_count' => 1])
            ->assertOk();

        $this->getJson("/v1/sessions/{$session->id}")
            ->assertOk()
            ->assertJson(['vscode_connected' => false]);
    }

    /**
     * Test check progress (AI task evaluation) with invalid code.
     */
    public function test_check_progress_with_invalid_code(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/check-progress", [
                'code' => 'public class Temp {}',
                'language' => 'java',
            ]);

        $response->assertStatus(200);
        $response->assertJsonFragment([
            'status' => 'success',
        ]);

        $this->assertEmpty($response->json('completed_tasks'));
    }

    /**
     * Test check progress with empty code returns 0% score and no completed tasks.
     */
    public function test_check_progress_with_empty_code_returns_zero_score(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/check-progress", [
                'code' => '   ',
                'language' => 'java',
            ]);

        $response->assertStatus(200);
        $this->assertEmpty($response->json('completed_tasks'));
        $this->assertEquals(0, $response->json('evaluation.correctness_score'));
    }

    /**
     * Test check progress with syntax error (like trailing garbage after semicolon) returns 0% score and all pending tasks.
     */
    public function test_check_progress_with_syntax_error_returns_zero_score_and_pending_tasks(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $brokenCode = <<<'JAVA'
public class Repository<T extends Entity<K>, K> {
    public void save(T entity) {
    }
    public Optional<T> findById(K id) {
        return Optional.ofNullable(storage.get(id));
    }
    public List<T> filter(Predicate<T> predicate) {
        List<T> result = new ArrayList<>();
        return result;aaaaaaaaaaaaaaaaaa
    }
}
JAVA;

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/check-progress", [
                'code' => $brokenCode,
                'language' => 'java',
            ]);

        $response->assertStatus(200);
        $this->assertEmpty($response->json('completed_tasks'));
        $this->assertEquals(0, $response->json('evaluation.correctness_score'));
        $this->assertStringContainsString('Syntax errors detected', $response->json('evaluation.overall_feedback'));
    }

    /**
     * Test check progress with markdown/documentation returns 0% score and no completed tasks.
     */
    public function test_check_progress_with_markdown_document_returns_zero_score(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $markdownContent = <<<'MD'
# TODO List
- [ ] Implement pipe IPC
- [ ] Fork child process
MD;

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/check-progress", [
                'code' => $markdownContent,
                'language' => 'markdown',
            ]);

        $response->assertStatus(200);
        $this->assertEmpty($response->json('completed_tasks'));
        $this->assertEquals(0, $response->json('evaluation.correctness_score'));
    }

    /**
     * Test check progress (AI task evaluation) with valid code.
     */
    public function test_check_progress_with_valid_code(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $validJavaCode = <<<'JAVA'
class InvalidAgeException extends Exception {}
class Student {
    private String name;
    private int age;
}
JAVA;

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/check-progress", [
                'code' => $validJavaCode,
                'language' => 'java',
            ]);

        $response->assertStatus(200);
        $this->assertContains(1, $response->json('completed_tasks'));
        $this->assertContains(2, $response->json('completed_tasks'));
    }

    /**
     * Errors in files outside the submission (e.g. VS Code settings) must not fail the syntax gate.
     */
    public function test_check_progress_ignores_diagnostics_from_unsubmitted_files(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $validJavaCode = <<<'JAVA'
class InvalidAgeException extends Exception {}
class Student {
    private String name;
    private int age;
}
JAVA;

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/check-progress", [
                'code' => $validJavaCode,
                'files' => [['name' => 'Student.java', 'content' => $validJavaCode, 'is_primary' => true]],
                'language' => 'java',
                'diagnostics' => [
                    ['file' => '.vscode/settings.json', 'line' => 3, 'message' => 'Expected comma', 'source' => 'json'],
                ],
            ]);

        $response->assertStatus(200);
        $this->assertContains(1, $response->json('completed_tasks'));
        $this->assertContains(2, $response->json('completed_tasks'));
    }

    /**
     * Test final submission executes code and maps competency.
     */
    public function test_submit_session_completes_and_maps_competency(): void
    {
        // Grading credits exactly the competencies the lab is tagged with
        $competency = Competency::create(['code' => 'JAVA-EXC-01', 'name' => 'Custom exceptions in Java']);
        $untagged = Competency::create(['code' => 'SQL-01', 'name' => 'SQL basics']);
        $this->laboratory->competencies()->attach($competency->id);

        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $validJavaCode = <<<'JAVA'
class InvalidAgeException extends Exception {}
class Student {
    private String name;
    private int age;
}
JAVA;

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/submit", [
                'code' => $validJavaCode,
                'language' => 'java',
            ]);

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'status',
            'completed_tasks',
            'performance_score',
            'evaluation',
        ]);
        $response->assertJsonMissingPath('execution');

        // Assert session status is completed
        $this->assertEquals('completed', $session->fresh()->status);

        // The tagged competency is credited with the grade; the untagged one isn't touched
        $this->assertDatabaseHas('student_competencies', [
            'user_id' => $this->student->id,
            'competency_id' => $competency->id,
            'score_achieved' => 100.0,
        ]);
        $this->assertDatabaseMissing('student_competencies', ['competency_id' => $untagged->id]);
    }

    /**
     * Test submission returns a summary; an open lab has no leaderboard place.
     */
    public function test_submit_returns_summary_without_place_for_open_lab(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now()->subMinutes(10),
            'keystroke_count' => 1000,
        ]);

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/submit", [
                'code' => 'class InvalidAgeException extends Exception {}',
                'language' => 'java',
            ]);

        $response->assertOk();
        $summary = $response->json('summary');
        $this->assertEqualsWithDelta(600, $summary['time_spent_seconds'], 5);
        $this->assertSame(2, $summary['tasks_total']);
        $this->assertSame(20, $summary['wpm']);
        $this->assertFalse($summary['is_live']);
        $this->assertNull($summary['place']);
    }

    /**
     * Test a live lab submission reports the student's leaderboard place.
     */
    public function test_submit_returns_place_for_live_lab(): void
    {
        $this->laboratory->update([
            'availability_mode' => 'live',
            'live_status' => 'active',
            'live_started_at' => now()->subMinutes(5),
            'live_duration_minutes' => 60,
        ]);

        // A classmate already finished both tasks, so this student can't beat them
        $rival = User::create([
            'name' => 'Rival Student',
            'email' => 'rival@example.com',
            'password' => bcrypt('password'),
            'role' => 'student',
        ]);
        LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $rival->id,
            'status' => 'completed',
            'started_at' => now()->subMinutes(5),
            'ended_at' => now()->subMinutes(4),
            'completed_tasks' => [1, 2],
        ]);

        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now()->subMinutes(5),
        ]);

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/submit", [
                'code' => '// nothing yet',
                'language' => 'java',
            ]);

        $response->assertOk();
        $this->assertTrue($response->json('summary.is_live'));
        $this->assertSame(2, $response->json('summary.place'));
        $this->assertSame(2, $response->json('summary.participants'));
    }

    /**
     * Test retrieving session info includes starter files manifest.
     */
    public function test_session_info_includes_starter_files(): void
    {
        $this->laboratory->update([
            'starter_files' => [
                ['name' => 'TaskManager.java', 'content' => '// Primary', 'is_primary' => true, 'is_readonly' => false],
                ['name' => 'Task.java', 'content' => '// Model', 'is_primary' => false, 'is_readonly' => false],
            ],
        ]);

        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $response = $this->actingAs($this->student)
            ->getJson("/api/v1/sessions/{$session->id}");

        $response->assertStatus(200);
        $files = $response->json('laboratory.starter_files');
        $this->assertCount(2, $files);
        $this->assertEquals('TaskManager.java', $files[0]['name']);
        $this->assertTrue($files[0]['is_primary']);
    }

    /**
     * Test recording line diff updates diff_stats and code_contributions.
     */
    public function test_can_record_line_diff(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $response = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/diff", [
                'lines_added' => 42,
                'lines_deleted' => 10,
                'lines_modified' => 5,
                'files' => [
                    ['name' => 'TaskManager.java', 'added' => 42, 'deleted' => 10],
                ],
            ]);

        $response->assertStatus(200);
        $response->assertJsonFragment(['status' => 'success']);
        $this->assertEquals(42, $response->json('diff_stats.lines_added'));
        $this->assertEquals(10, $response->json('diff_stats.lines_deleted'));

        $fresh = $session->fresh();
        $this->assertEquals(42, $fresh->diff_stats['lines_added']);
        $this->assertSame([['name' => 'TaskManager.java', 'added' => 42, 'deleted' => 10]], $fresh->diff_stats['files']);
        $this->assertNotEmpty($fresh->code_contributions);
    }

    public function test_a_diff_keeps_a_bounded_list_of_files(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $files = array_map(fn (int $i) => ['name' => "File{$i}.java", 'added' => 1, 'deleted' => 0, 'modified' => 0, 'extra' => 'dropped'], range(1, 60));

        $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/diff", ['lines_added' => 60, 'lines_deleted' => 0, 'files' => $files])
            ->assertOk();

        $stored = $session->fresh()->diff_stats['files'];
        $this->assertCount(50, $stored);
        $this->assertArrayNotHasKey('extra', $stored[0]);
    }

    /**
     * Test ephemeral team chat send and retrieve.
     */
    public function test_team_chat_send_and_retrieve(): void
    {
        $this->laboratory->update(['is_group_lab' => true]);
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        // Send chat message
        $sendResponse = $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/chat", [
                'message' => 'Hey team, I implemented the exception class!',
                'code_snippet' => 'class InvalidAgeException extends Exception {}',
            ]);

        $sendResponse->assertStatus(200);
        $sendResponse->assertJsonFragment(['status' => 'success']);
        $this->assertEquals('Hey team, I implemented the exception class!', $sendResponse->json('chat.message'));

        // Retrieve messages
        $getResponse = $this->actingAs($this->student)
            ->getJson("/api/v1/sessions/{$session->id}/chat");

        $getResponse->assertStatus(200);
        $this->assertCount(1, $getResponse->json('chats'));
        $this->assertEquals('Hey team, I implemented the exception class!', $getResponse->json('chats.0.message'));
    }

    /**
     * Solo labs have no chat: the server refuses to read or post messages.
     */
    public function test_chat_is_refused_in_solo_labs(): void
    {
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$session->id}/chat", ['message' => 'Anyone there?'])
            ->assertStatus(403)
            ->assertJson(['error' => 'chat_disabled']);

        $this->withHeaders(['X-Session-Token' => $session->issueExtensionToken(), 'X-Extension-Version' => '1.7.1'])
            ->getJson("/api/v1/sessions/{$session->id}/chat")
            ->assertStatus(403)
            ->assertJson(['error' => 'chat_disabled']);

        $this->assertDatabaseCount('lab_session_chats', 0);
    }

    /**
     * Teammates each have their own session, so chat must reach across them.
     */
    public function test_team_chat_reaches_teammates_in_their_own_sessions(): void
    {
        [$mySession, $teammate, $theirSession] = $this->teamOfTwo();

        $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$mySession->id}/chat", ['message' => 'Pushed the Student class'])
            ->assertOk();

        $this->actingAs($teammate)
            ->getJson("/api/v1/sessions/{$theirSession->id}/chat")
            ->assertOk()
            ->assertJsonPath('chats.0.message', 'Pushed the Student class');
    }

    /**
     * Contribution shares are of the whole team's lines, not of one session's.
     */
    public function test_contributions_are_shared_across_the_team(): void
    {
        [$mySession, $teammate, $theirSession] = $this->teamOfTwo();

        $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$mySession->id}/diff", ['lines_added' => 30, 'lines_deleted' => 0])
            ->assertOk();
        $response = $this->actingAs($teammate)
            ->postJson("/api/v1/sessions/{$theirSession->id}/diff", ['lines_added' => 10, 'lines_deleted' => 0])
            ->assertOk();

        $shares = collect($response->json('code_contributions'))->pluck('contribution_percent', 'user_id');
        $this->assertEquals(75.0, $shares[$this->student->id]);
        $this->assertEquals(25.0, $shares[$teammate->id]);

        $this->assertDatabaseHas('group_members', ['user_id' => $this->student->id, 'contribution_score' => 75.0]);
        $this->assertDatabaseHas('group_members', ['user_id' => $teammate->id, 'contribution_score' => 25.0]);

        $this->actingAs($this->student)
            ->getJson("/api/v1/sessions/{$mySession->id}")
            ->assertOk()
            ->assertJsonCount(2, 'code_contributions');
    }

    /**
     * A team that has changed no lines yet has no shares to split: everyone is at 0%, not an even split.
     */
    public function test_contributions_are_zero_when_the_team_has_changed_no_lines(): void
    {
        [$mySession, $teammate, $theirSession] = $this->teamOfTwo();

        $this->actingAs($this->student)
            ->postJson("/api/v1/sessions/{$mySession->id}/diff", ['lines_added' => 0, 'lines_deleted' => 0])
            ->assertOk();
        $response = $this->actingAs($teammate)
            ->postJson("/api/v1/sessions/{$theirSession->id}/diff", ['lines_added' => 0, 'lines_deleted' => 0])
            ->assertOk();

        $shares = collect($response->json('code_contributions'))->pluck('contribution_percent', 'user_id');
        $this->assertEquals(0.0, $shares[$this->student->id]);
        $this->assertEquals(0.0, $shares[$teammate->id]);

        $this->assertDatabaseHas('group_members', ['user_id' => $this->student->id, 'contribution_score' => 0.0]);
        $this->assertDatabaseHas('group_members', ['user_id' => $teammate->id, 'contribution_score' => 0.0]);

        $this->actingAs($this->student)
            ->getJson("/api/v1/sessions/{$mySession->id}")
            ->assertOk()
            ->assertJsonPath('teammates.0.contribution_score', 0)
            ->assertJsonPath('teammates.1.contribution_score', 0);
    }

    /**
     * @return array{0: LabSession, 1: User, 2: LabSession}
     */
    private function teamOfTwo(): array
    {
        $this->laboratory->update(['is_group_lab' => true]);
        $teammate = User::create(['name' => 'Joe Teammate', 'email' => 'teammate@example.com', 'password' => bcrypt('password'), 'role' => 'student']);
        $group = Group::create(['lab_id' => $this->laboratory->id, 'name' => 'Team A']);
        $group->members()->attach([$this->student->id, $teammate->id]);

        $session = fn (User $user) => LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $user->id,
            'group_id' => $group->id,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        return [$session($this->student), $teammate, $session($teammate)];
    }
}
