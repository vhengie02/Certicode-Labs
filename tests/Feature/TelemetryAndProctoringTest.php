<?php

namespace Tests\Feature;

use App\Events\AnomalyDetected;
use App\Models\Anomaly;
use App\Models\Certificate;
use App\Models\Group;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\LabSessionChat;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Notifications\CameraFlagNotification;
use App\Support\WebcamSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TelemetryAndProctoringTest extends TestCase
{
    use RefreshDatabase;

    protected User $instructor;

    protected User $student1;

    protected User $student2;

    protected SchoolClass $class;

    protected Module $module;

    protected Laboratory $laboratory;

    protected LabSession $session1;

    protected LabSession $session2;

    /**
     * Send requests the way the VS Code extension does: with the session's extension token.
     */
    protected function asExtension(LabSession $session): static
    {
        return $this->withHeaders(['X-Session-Token' => $session->issueExtensionToken()]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->instructor = User::create([
            'name' => 'Professor Smith',
            'email' => 'prof@example.com',
            'password' => bcrypt('password'),
            'role' => 'instructor',
        ]);

        $this->student1 = User::create([
            'name' => 'Alice Walker',
            'email' => 'alice@example.com',
            'password' => bcrypt('password'),
            'role' => 'student',
        ]);

        $this->student2 = User::create([
            'name' => 'Bob Builder',
            'email' => 'bob@example.com',
            'password' => bcrypt('password'),
            'role' => 'student',
        ]);

        $this->class = SchoolClass::create([
            'name' => 'CS 101 Systems',
            'code' => 'CS101-JOIN',
            'instructor_id' => $this->instructor->id,
            'description' => 'Course description',
            'passing_threshold' => 75,
        ]);

        $this->class->students()->attach([
            $this->student1->id => ['status' => 'enrolled'],
            $this->student2->id => ['status' => 'enrolled'],
        ]);

        $this->module = Module::create([
            'class_id' => $this->class->id,
            'title' => 'Module 1: Getting Started',
            'content' => 'Module content',
            'order_index' => 0,
        ]);

        $this->laboratory = Laboratory::create([
            'module_id' => $this->module->id,
            'title' => 'Lab 1: Binary Trees',
            'description' => 'Implement tree traversal',
            'time_limit' => 45,
            'is_group_lab' => false,
            'tasks_definition' => [
                ['id' => 1, 'task' => 'Define TreeNode'],
                ['id' => 2, 'task' => 'Implement InOrder'],
            ],
        ]);

        $this->session1 = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student1->id,
            'status' => 'in_progress',
            'started_at' => now()->subMinutes(10),
            'completed_tasks' => [1],
        ]);

        $this->session2 = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student2->id,
            'status' => 'in_progress',
            'started_at' => now()->subMinutes(5),
            'completed_tasks' => [1, 2],
        ]);
    }

    public function test_focus_lost_telemetry_logs_and_triggers_excessive_anomaly()
    {
        // Send focus_lost 3 times
        for ($i = 0; $i < 3; $i++) {
            $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
                'event_type' => 'focus_lost',
                'payload' => ['timestamp' => now()->toISOString()],
            ]);
            $response->assertStatus(200);
        }

        $this->session1->refresh();
        $this->assertEquals(3, $this->session1->focus_lost_count);

        // Anomaly should be created for excessive focus loss
        $this->assertDatabaseHas('anomalies', [
            'lab_session_id' => $this->session1->id,
            'type' => 'excessive_focus_loss',
        ]);
    }

    public function test_wpm_update_telemetry()
    {
        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'wpm_update',
            'payload' => [
                'wpm' => 64,
                'keystroke_count' => 320,
            ],
        ]);

        $response->assertStatus(200);
        $this->session1->refresh();
        $this->assertEquals(64, $this->session1->wpm);
        $this->assertEquals(320, $this->session1->keystroke_count);
    }

    public function test_paste_anomaly_telemetry_creates_record_silently()
    {
        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'paste_anomaly',
            'payload' => [
                'pasted_length' => 150,
                'snippet' => 'public class Tree { void insert() { ... } }',
                'file' => 'Tree.java',
                'wpm' => 45,
            ],
        ]);

        $response->assertStatus(200);
        $this->session1->refresh();
        $this->assertEquals(1, $this->session1->paste_anomaly_count);

        $this->assertDatabaseHas('anomalies', [
            'lab_session_id' => $this->session1->id,
            'type' => 'paste_anomaly',
            'severity' => 'high',
        ]);
    }

    /**
     * What extension 1.6.0 reported when it opened a starter file on Windows: the first
     * 100 characters of the CRLF text, and the CRLF length.
     */
    private function postStarterPaste(string $starter, ?int $pastedLength = null): void
    {
        $this->laboratory->update(['starter_files' => [['name' => 'Strings.java', 'content' => $starter, 'is_primary' => true]]]);
        $crlf = str_replace("\n", "\r\n", $starter);

        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'paste_anomaly',
            'payload' => [
                'pasted_length' => $pastedLength ?? strlen($crlf),
                'snippet' => substr($crlf, 0, 100),
                'file' => 'Untitled-1',
                'wpm' => 0,
            ],
        ])->assertStatus(200);
    }

    private const STRINGS_STARTER = "public class Strings {\n    public static String reverse(String s) {\n        // TODO\n        return s;\n    }\n\n    public static boolean isPalindrome(String s) {\n        // TODO\n        return false;\n    }\n}\n";

    public function test_starter_code_reported_as_a_paste_raises_no_flag()
    {
        $this->postStarterPaste(self::STRINGS_STARTER);

        $this->assertEquals(0, $this->session1->refresh()->paste_anomaly_count);
        $this->assertDatabaseMissing('anomalies', ['lab_session_id' => $this->session1->id, 'type' => 'paste_anomaly']);
    }

    public function test_a_longer_paste_that_starts_like_the_starter_is_still_flagged()
    {
        $this->postStarterPaste(self::STRINGS_STARTER, 900);

        $this->assertEquals(1, $this->session1->refresh()->paste_anomaly_count);
    }

    private function postPaste(string $snippet, string $file): void
    {
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'paste_anomaly',
            'payload' => ['pasted_length' => strlen($snippet), 'snippet' => $snippet, 'file' => $file, 'wpm' => 0],
        ])->assertStatus(200);
    }

    public function test_the_same_paste_flags_once_but_stays_on_the_timeline()
    {
        $this->postPaste('public class Tree { void insert() { } }', 'Tree.java');
        $this->postPaste('public class Tree { void insert() { } }', 'Copy.java');

        $this->assertEquals(1, $this->session1->refresh()->paste_anomaly_count);
        $this->assertEquals(1, Anomaly::where('lab_session_id', $this->session1->id)->where('type', 'paste_anomaly')->count());
        $this->assertEquals(2, TelemetryLog::where('lab_session_id', $this->session1->id)->where('event_type', 'paste_anomaly')->count());
    }

    public function test_different_pastes_each_raise_a_flag()
    {
        $this->postPaste('public class Tree { void insert() { } }', 'Tree.java');
        $this->postPaste('public class Tree { void remove() { } }', 'Tree.java');

        $this->assertEquals(2, $this->session1->refresh()->paste_anomaly_count);
    }

    public function test_a_paste_repeated_after_its_flag_is_resolved_is_flagged_again()
    {
        $this->postPaste('public class Tree { void insert() { } }', 'Tree.java');
        Anomaly::where('lab_session_id', $this->session1->id)->update(['resolved' => true]);
        $this->postPaste('public class Tree { void insert() { } }', 'Tree.java');

        $this->assertEquals(2, $this->session1->refresh()->paste_anomaly_count);
    }

    public function test_a_long_paste_is_kept_whole_for_the_instructor()
    {
        $snippet = str_repeat("int value = 1;\n", 400);

        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'paste_anomaly',
            'payload' => ['pasted_length' => strlen($snippet), 'snippet' => $snippet, 'file' => 'Tree.java', 'wpm' => 0],
        ])->assertStatus(200);

        $anomaly = Anomaly::where('lab_session_id', $this->session1->id)->where('type', 'paste_anomaly')->firstOrFail();
        $this->assertSame($snippet, $anomaly->metadata['snippet']);
        $log = TelemetryLog::where('lab_session_id', $this->session1->id)->where('event_type', 'paste_anomaly')->firstOrFail();
        $this->assertSame($snippet, $log->payload['snippet']);
    }

    /**
     * A paste the extension reports reaches the instructor: in the live monitoring feed (count
     * and flag with the pasted code) and on the class monitoring page, for solo and team labs.
     */
    public function test_a_reported_paste_shows_on_the_instructor_monitoring_pages()
    {
        $this->laboratory->update(['is_group_lab' => true]);
        $group = Group::create(['lab_id' => $this->laboratory->id, 'name' => 'Team Alpha']);
        $group->members()->attach([$this->student2->id]);
        $this->session2->update(['group_id' => $group->id]);

        $solo = "int total = 0;\nfor (int i = 0; i < 10; i++) { total += i; }\n";
        $team = "int product = 1;\nfor (int i = 1; i < 10; i++) { product *= i; }\n";
        $this->postPaste($solo, 'Main.java');
        $this->asExtension($this->session2)->postJson("/api/v1/sessions/{$this->session2->id}/telemetry", [
            'event_type' => 'paste_anomaly',
            'payload' => ['pasted_length' => strlen($team), 'snippet' => $team, 'file' => 'Main.java', 'wpm' => 0],
        ])->assertStatus(200);

        $this->actingAs($this->instructor);
        $sessions = collect($this->getJson("/laboratories/{$this->laboratory->id}/monitoring/data")->assertOk()->json('sessions'));
        foreach ([[$this->session1, $solo, false], [$this->session2, $team, true]] as [$session, $snippet, $isTeam]) {
            $row = $sessions->firstWhere('id', $session->id);
            $this->assertSame($isTeam, $row['is_team']);
            $this->assertSame(1, $row['paste_anomaly_count']);
            $flag = collect($row['anomalies'])->firstWhere('type', 'paste_anomaly');
            $this->assertNotNull($flag);
            $this->assertSame($snippet, $flag['metadata']['snippet']);
        }

        $this->get("/classes/{$this->class->id}/telemetry?lab={$this->laboratory->id}")
            ->assertOk()
            ->assertSee('Unusual external code paste detected', false);
    }

    public function test_live_leaderboard_ranks_by_tasks_descending()
    {
        $response = $this->asExtension($this->session1)->getJson("/api/v1/sessions/{$this->session1->id}/leaderboard");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'leaderboard' => [
                    '*' => ['rank', 'user_id', 'name', 'tasks_completed', 'elapsed_time'],
                ],
            ]);

        $leaderboard = $response->json('leaderboard');
        $this->assertCount(2, $leaderboard);
        // Student 2 has 2 completed tasks, so should be Rank #1
        $this->assertEquals($this->student2->id, $leaderboard[0]['user_id']);
        $this->assertEquals(1, $leaderboard[0]['rank']);
        // Student 1 has 1 completed task, so should be Rank #2
        $this->assertEquals($this->student1->id, $leaderboard[1]['user_id']);
        $this->assertEquals(2, $leaderboard[1]['rank']);
    }

    public function test_instructor_can_end_session_and_purge_chats()
    {
        // Add chat record
        LabSessionChat::create([
            'lab_session_id' => $this->session1->id,
            'user_id' => $this->student1->id,
            'user_name' => 'Alice Walker',
            'message' => 'Hey team!',
        ]);

        $this->actingAs($this->instructor);
        $response = $this->post("/instructor/sessions/{$this->session1->id}/end");
        $response->assertRedirect();

        $this->session1->refresh();
        $this->assertEquals('completed', $this->session1->status);
        $this->assertNotNull($this->session1->closed_at);

        // Chat should be purged
        $this->assertDatabaseMissing('lab_session_chats', [
            'lab_session_id' => $this->session1->id,
        ]);
    }

    public function test_instructor_can_reopen_session()
    {
        $this->session1->update(['status' => 'completed', 'closed_at' => now()]);

        $this->actingAs($this->instructor);
        $response = $this->post("/instructor/sessions/{$this->session1->id}/reopen");
        $response->assertRedirect();

        $this->session1->refresh();
        $this->assertEquals('in_progress', $this->session1->status);
        $this->assertNull($this->session1->closed_at);
    }

    public function test_conclude_class_awards_certificate_to_qualifying_students()
    {
        // Student2 passed lab 1, so 100% of labs passed >= 75% threshold
        $this->session2->update(['status' => 'completed', 'performance_score' => 90]);

        $this->actingAs($this->instructor);
        $response = $this->post("/classes/{$this->class->id}/end");
        $response->assertRedirect();

        $this->class->refresh();
        $this->assertEquals('completed', $this->class->status);

        // Student2 should receive a certificate
        $this->assertDatabaseHas('certificates', [
            'user_id' => $this->student2->id,
            'class_id' => $this->class->id,
        ]);
    }

    public function test_instructor_monitoring_panel_renders_and_streams_data()
    {
        $this->actingAs($this->instructor);

        $viewResponse = $this->followingRedirects()->get("/laboratories/{$this->laboratory->id}/monitoring");
        $viewResponse->assertStatus(200)
            ->assertDontSee('Live Telemetry')
            ->assertSee('All labs')
            ->assertSee('Alice Walker')
            ->assertSee('Bob Builder');

        $dataResponse = $this->getJson("/laboratories/{$this->laboratory->id}/monitoring/data");
        $dataResponse->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'sessions' => [
                    '*' => ['id', 'user_name', 'wpm', 'tasks_completed', 'anomalies'],
                ],
            ]);
    }

    public function test_prelab_camera_verification_denied_returns_forbidden_and_logs_telemetry()
    {
        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/verify-camera", [
            'status' => 'denied',
            'reason' => 'User blocked webcam permission.',
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'status' => 'error',
                'verified' => false,
                'error' => 'permission_denied',
            ]);

        $this->assertDatabaseHas('telemetry_logs', [
            'lab_session_id' => $this->session1->id,
            'event_type' => 'webcam_permission_denied',
        ]);
    }

    public function test_prelab_camera_verification_fails_when_no_face_detected()
    {
        $dummyBase64 = 'data:image/jpeg;base64,'.base64_encode('fake-image-bytes');

        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/verify-camera", [
            'status' => 'granted',
            'face_count' => 0,
            'image_base64' => $dummyBase64,
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
                'verified' => false,
                'error' => 'no_face_detected',
            ]);

        $this->assertDatabaseHas('anomalies', [
            'lab_session_id' => $this->session1->id,
            'type' => 'no_face',
            'severity' => 'high',
        ]);
    }

    public function test_prelab_camera_verification_fails_when_multiple_faces_detected()
    {
        $dummyBase64 = 'data:image/jpeg;base64,'.base64_encode('fake-multi-face-image');

        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/verify-camera", [
            'status' => 'granted',
            'face_count' => 2,
            'image_base64' => $dummyBase64,
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'status' => 'error',
                'verified' => false,
                'error' => 'multiple_faces',
            ]);

        $this->assertDatabaseHas('anomalies', [
            'lab_session_id' => $this->session1->id,
            'type' => 'multiple_faces',
            'severity' => 'medium',
        ]);
    }

    /**
     * A real 1x1 PNG, so the snapshot passes image validation.
     */
    protected function snapshotDataUri(): string
    {
        return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    }

    protected function latestNoFaceAnomaly(): ?Anomaly
    {
        return Anomaly::where('lab_session_id', $this->session1->id)->where('type', 'no_face')->latest('id')->first();
    }

    protected function publicSnapshotFiles(): array
    {
        return glob(storage_path('app/public/anomalies/*/*')) ?: [];
    }

    public function test_prelab_camera_verification_succeeds_with_single_face_keeping_the_picture_out_of_public_storage()
    {
        $before = $this->publicSnapshotFiles();
        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/verify-camera", [
            'status' => 'granted',
            'face_count' => 1,
            'image_base64' => $this->cameraFrame(),
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'verified' => true,
            ]);
        $this->assertNull($response->json('reference_image'));

        // The picture is kept in the check's row for the instructor, never as a public file
        $log = TelemetryLog::where('lab_session_id', $this->session1->id)
            ->where('event_type', 'webcam_prelab_verification')->sole();
        $this->assertSame($this->cameraFrame(), $log->payload['image_base64']);
        $this->assertSame($before, $this->publicSnapshotFiles());
    }

    public function test_camera_absence_telemetry_creates_high_severity_anomaly_with_snapshot_in_the_database()
    {
        $before = $this->publicSnapshotFiles();
        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => [
                'face_count' => 0,
                'image_base64' => $this->snapshotDataUri(),
                'timestamp' => now()->toISOString(),
            ],
        ]);

        $response->assertStatus(200);

        // Student work must NOT be interrupted: session remains in_progress
        $this->session1->refresh();
        $this->assertEquals('in_progress', $this->session1->status);

        $anomaly = $this->latestNoFaceAnomaly();
        $this->assertNotNull($anomaly);
        $this->assertEquals('high', $anomaly->severity);
        $this->assertSame(Anomaly::DB_SNAPSHOT, $anomaly->image_path);
        $this->assertSame($this->snapshotDataUri(), $anomaly->metadata['image_base64']);
        $this->assertSame("/anomalies/{$anomaly->id}/snapshot", $anomaly->snapshot_url);

        // Nothing is written to public storage, and the telemetry log doesn't keep a second copy
        $this->assertSame($before, $this->publicSnapshotFiles());
        $log = TelemetryLog::where('lab_session_id', $this->session1->id)->where('event_type', 'camera_absence')->first();
        $this->assertArrayNotHasKey('image_base64', $log->payload);
    }

    public function test_first_camera_flag_in_a_quiet_spell_notifies_the_instructor_once()
    {
        Notification::fake();
        $flag = fn (LabSession $session) => $this->asExtension($session)->postJson("/api/v1/sessions/{$session->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['face_count' => 0, 'timestamp' => now()->toISOString()],
        ])->assertOk();

        $flag($this->session1);
        // Another student's flag a few minutes later is part of the same spell
        $this->travel(5)->minutes();
        $flag($this->session2);

        Notification::assertSentToTimes($this->instructor, CameraFlagNotification::class, 1);
        Notification::assertSentTo($this->instructor, CameraFlagNotification::class, function ($notification) {
            $data = $notification->toArray($this->instructor);

            return str_contains($data['message'], 'Alice Walker')
                && str_contains($data['url'], "lab={$this->laboratory->id}");
        });
        Notification::assertNotSentTo([$this->student1, $this->student2], CameraFlagNotification::class);

        // After 15 quiet minutes a new flag notifies again
        $this->travel(16)->minutes();
        $flag($this->session1);
        Notification::assertSentToTimes($this->instructor, CameraFlagNotification::class, 2);
    }

    public function test_camera_absence_in_low_light_mode_is_medium_severity_and_labelled()
    {
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['face_count' => 0, 'low_light' => true],
        ])->assertStatus(200);

        $anomaly = $this->latestNoFaceAnomaly();
        $this->assertNotNull($anomaly);
        $this->assertEquals('medium', $anomaly->severity);
        $this->assertStringContainsString('low-light mode', $anomaly->description);
        $this->assertTrue($anomaly->metadata['low_light']);
    }

    public function test_movement_in_a_dark_room_raises_a_soft_flag_without_a_notification()
    {
        Notification::fake();

        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['face_count' => 0, 'low_light' => true, 'movement_seen' => true],
        ])->assertStatus(200);

        $this->assertNull($this->latestNoFaceAnomaly());
        $anomaly = Anomaly::where('lab_session_id', $this->session1->id)->where('type', 'too_dark')->first();
        $this->assertNotNull($anomaly);
        $this->assertEquals('low', $anomaly->severity);
        $this->assertStringContainsString('saw movement', $anomaly->description);
        Notification::assertNothingSent();
    }

    public function test_a_dark_room_without_movement_keeps_the_no_face_flag()
    {
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['face_count' => 0, 'low_light' => true, 'movement_seen' => false],
        ])->assertStatus(200);

        $this->assertEquals('medium', $this->latestNoFaceAnomaly()->severity);
    }

    public function test_movement_in_a_lit_room_does_not_soften_the_flag()
    {
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['face_count' => 0, 'low_light' => false, 'movement_seen' => true],
        ])->assertStatus(200);

        $this->assertEquals('high', $this->latestNoFaceAnomaly()->severity);
    }

    public function test_low_light_pre_lab_verification_is_recorded()
    {
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/verify-camera", [
            'status' => 'granted',
            'face_count' => 1,
            'low_light' => true,
            'image_base64' => $this->cameraFrame('dark-camera-frame'),
        ])->assertStatus(200);

        $log = TelemetryLog::where('lab_session_id', $this->session1->id)
            ->where('event_type', 'webcam_prelab_verification')->first();
        $this->assertTrue($log->payload['low_light']);
    }

    public function test_camera_absence_ignores_a_client_supplied_image_path_and_invalid_images()
    {
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => [
                'image_path' => 'https://evil.example/pixel.gif',
                'image_base64' => 'data:image/jpeg;base64,'.base64_encode('not really a jpeg'),
            ],
        ])->assertStatus(200);

        $anomaly = $this->latestNoFaceAnomaly();
        $this->assertNotNull($anomaly);
        $this->assertNull($anomaly->image_path);
        $this->assertNull($anomaly->snapshot_url);
        $this->assertArrayNotHasKey('image_path', $anomaly->metadata);
        $this->assertArrayNotHasKey('image_base64', $anomaly->metadata);
    }

    public function test_camera_absence_rejects_an_oversized_snapshot()
    {
        $huge = 'data:image/png;base64,'.base64_encode(str_repeat('a', WebcamSnapshot::MAX_BYTES + 1));

        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['image_base64' => $huge],
        ])->assertStatus(200);

        $this->assertNull($this->latestNoFaceAnomaly()->image_path);
    }

    public function test_repeated_camera_disconnects_raise_one_flag()
    {
        foreach (range(1, 4) as $i) {
            $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
                'event_type' => 'camera_absence',
                'payload' => ['reason' => 'Webcam video track disconnected in browser'],
            ])->assertStatus(200);
        }

        $this->assertSame(1, Anomaly::where('lab_session_id', $this->session1->id)->where('type', 'no_face')->count());

        // Five minutes on, a camera that is still missing is flagged again
        $this->travel(6)->minutes();
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['reason' => 'Webcam video track disconnected in browser'],
        ]);
        $this->assertSame(2, Anomaly::where('lab_session_id', $this->session1->id)->where('type', 'no_face')->count());
    }

    public function test_camera_flags_with_snapshots_are_kept_when_spaced_like_the_lab_page_sends_them()
    {
        $send = fn () => $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['image_base64' => $this->snapshotDataUri()],
        ]);

        $send();
        $send(); // an immediate replay is dropped
        $this->travel(35)->seconds();
        $send();

        $this->assertSame(2, Anomaly::where('lab_session_id', $this->session1->id)->where('type', 'no_face')->count());
    }

    public function test_continuous_webcam_check_with_multiple_faces_creates_anomaly_and_preserves_student_session()
    {
        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'webcam_check',
            'payload' => [
                'face_count' => 3,
                'image_base64' => $this->snapshotDataUri(),
            ],
        ]);

        $response->assertStatus(200);

        // Session not blocked
        $this->session1->refresh();
        $this->assertEquals('in_progress', $this->session1->status);

        $this->assertDatabaseHas('anomalies', [
            'lab_session_id' => $this->session1->id,
            'type' => 'multiple_faces',
            'severity' => 'medium',
            'image_path' => Anomaly::DB_SNAPSHOT,
        ]);
    }

    public function test_instructor_monitoring_streams_camera_absence_anomaly_with_snapshot_url()
    {
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => [
                'face_count' => 0,
                'image_base64' => $this->snapshotDataUri(),
            ],
        ]);

        $this->actingAs($this->instructor);
        $response = $this->getJson("/laboratories/{$this->laboratory->id}/monitoring/data");
        $response->assertStatus(200);

        $sessionData = collect($response->json('sessions'))->firstWhere('id', $this->session1->id);
        $this->assertNotNull($sessionData);

        $noFaceAnomaly = collect($sessionData['anomalies'])->firstWhere('type', 'no_face');
        $this->assertNotNull($noFaceAnomaly);
        $this->assertSame("/anomalies/{$noFaceAnomaly['id']}/snapshot", $noFaceAnomaly['snapshot_url']);

        // The class monitoring page gives the student drawer the same link
        $this->get("/classes/{$this->class->id}/telemetry?lab={$this->laboratory->id}")
            ->assertOk()
            ->assertSee('\\/anomalies\\/'.$noFaceAnomaly['id'].'\\/snapshot', false);
    }

    public function test_camera_anomaly_broadcast_carries_the_snapshot_url()
    {
        Event::fake([AnomalyDetected::class]);

        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['image_base64' => $this->snapshotDataUri()],
        ]);

        $anomaly = $this->latestNoFaceAnomaly();
        Event::assertDispatched(AnomalyDetected::class, function ($event) use ($anomaly) {
            $data = $event->broadcastWith()['anomaly'];

            return $data['snapshot_url'] === "/anomalies/{$anomaly->id}/snapshot"
                && $data['student_name'] === 'Alice Walker';
        });
    }

    public function test_only_the_class_instructor_can_view_a_snapshot()
    {
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['image_base64' => $this->snapshotDataUri()],
        ]);
        $url = $this->latestNoFaceAnomaly()->snapshot_url;

        $otherInstructor = User::create([
            'name' => 'Dr. Okafor',
            'email' => 'okafor@example.com',
            'password' => bcrypt('password'),
            'role' => 'instructor',
        ]);

        $this->get($url)->assertRedirect();
        $this->actingAs($this->student1)->get($url)->assertForbidden();
        $this->actingAs($otherInstructor)->get($url)->assertForbidden();

        $this->actingAs($this->instructor)->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_snapshot_route_returns_404_without_a_picture()
    {
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'camera_absence',
            'payload' => ['reason' => 'Webcam video track disconnected in browser'],
        ]);

        $this->actingAs($this->instructor)->get("/anomalies/{$this->latestNoFaceAnomaly()->id}/snapshot")->assertNotFound();
    }

    public function test_prelab_verification_failed_after_three_attempts_records_high_severity_anomaly_with_snapshot()
    {
        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'prelab_verification_failed',
            'payload' => [
                'attempts' => 3,
                'face_count' => 0,
                'image_base64' => $this->snapshotDataUri(),
                'timestamp' => now()->toISOString(),
            ],
        ]);

        $response->assertStatus(200);

        $anomaly = $this->latestNoFaceAnomaly();
        $this->assertNotNull($anomaly);
        $this->assertEquals('high', $anomaly->severity);
        $this->assertStringContainsString('Pre-lab camera presence verification failed after 3 attempts', $anomaly->description);
        $this->assertSame(Anomaly::DB_SNAPSHOT, $anomaly->image_path);
        $this->assertTrue($anomaly->metadata['pre_lab']);
    }

    public function test_get_session_reflects_camera_verified_state()
    {
        // Initially not camera verified
        $resBefore = $this->asExtension($this->session1)->getJson("/api/v1/sessions/{$this->session1->id}");
        $resBefore->assertStatus(200);
        $this->assertFalse($resBefore->json('camera_verified'));

        // Log prelab verification success
        TelemetryLog::create([
            'lab_session_id' => $this->session1->id,
            'event_type' => 'webcam_prelab_verification',
            'payload' => ['verified' => true, 'face_count' => 1],
        ]);

        // After verification
        $resAfter = $this->asExtension($this->session1)->getJson("/api/v1/sessions/{$this->session1->id}");
        $resAfter->assertStatus(200);
        $this->assertTrue($resAfter->json('camera_verified'));
    }

    public function test_v1_and_api_v1_verify_camera_routes_are_both_reachable()
    {
        // Both /v1/labs/{id}/verify-camera and /api/v1/labs/{id}/verify-camera should work
        $resV1 = $this->actingAs($this->student1)->postJson("/v1/labs/{$this->laboratory->id}/verify-camera", [
            'status' => 'granted',
            'face_count' => 1,
            'image_base64' => $this->cameraFrame(),
        ]);
        $resV1->assertStatus(200);
        $resV1->assertJsonPath('verified', true);

        $resApiV1 = $this->actingAs($this->student1)->postJson("/api/v1/labs/{$this->laboratory->id}/verify-camera", [
            'status' => 'granted',
            'face_count' => 1,
            'image_base64' => $this->cameraFrame(),
        ]);
        $resApiV1->assertStatus(200);
        $resApiV1->assertJsonPath('verified', true);
    }

    public function test_student_cannot_start_web_lab_session_without_camera_verification()
    {
        $response = $this->actingAs($this->student1)
            ->post("/laboratories/{$this->laboratory->id}/start");

        $response->assertRedirect();
        $response->assertSessionHas('error', 'Webcam presence verification is mandatory before launching the workspace. Please complete the camera check.');
    }

    public function test_student_can_start_web_lab_session_with_camera_verification()
    {
        $response = $this->actingAs($this->student1)
            ->withCameraCheck($this->laboratory->id)
            ->post("/laboratories/{$this->laboratory->id}/start");

        $response->assertRedirect();
        $this->assertStringStartsWith('vscode://', $response->headers->get('Location'));
    }

    /**
     * Feature 11: Idle Detection in Open Lab
     */
    public function test_idle_timeout_telemetry_in_open_lab_creates_anomaly_without_countdown()
    {
        $this->laboratory->update(['availability_mode' => 'open']);

        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'idle_timeout',
            'payload' => [
                'idle_minutes' => 10,
                'timestamp' => now()->toISOString(),
            ],
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('anomalies', [
            'lab_session_id' => $this->session1->id,
            'type' => 'idle_timeout',
            'severity' => 'medium',
            'description' => "Student {$this->student1->name} has been idle for 10 min",
        ]);

        $anomaly = Anomaly::where('lab_session_id', $this->session1->id)
            ->where('type', 'idle_timeout')
            ->first();

        $this->assertNotNull($anomaly);
        $this->assertEquals(10, $anomaly->metadata['idle_minutes']);
        $this->assertFalse($anomaly->metadata['is_live']);
        $this->assertNull($anomaly->metadata['shared_remaining_minutes']);
    }

    /**
     * Feature 11: Idle Detection in Live Lab includes shared countdown context
     */
    public function test_idle_timeout_telemetry_in_live_lab_includes_shared_countdown_context()
    {
        // The minutes left are rounded down, so a second passing mid-test would make 30 into 29.
        $this->freezeSecond();

        $this->laboratory->update([
            'availability_mode' => 'live',
            'live_status' => 'active',
            'live_duration_minutes' => 45,
            'live_started_at' => now()->subMinutes(15),
            'live_elapsed_seconds' => 0,
        ]);

        $response = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'idle_timeout',
            'payload' => [
                'idle_minutes' => 10,
                'timestamp' => now()->toISOString(),
            ],
        ]);

        $response->assertStatus(200);

        $anomaly = Anomaly::where('lab_session_id', $this->session1->id)
            ->where('type', 'idle_timeout')
            ->first();

        $this->assertNotNull($anomaly);
        $this->assertEquals('idle_timeout', $anomaly->type);
        $this->assertEquals('medium', $anomaly->severity);
        $this->assertTrue($anomaly->metadata['is_live']);
        $this->assertEquals(30, $anomaly->metadata['shared_remaining_minutes']);
        $this->assertStringContainsString("Student {$this->student1->name} has been idle for 10 min; 30 min remain in this Live Lab", $anomaly->description);
    }

    /**
     * Feature 11: Recurring idle alert every additional 10 minutes escalates severity
     */
    public function test_recurring_idle_timeout_escalates_severity_every_additional_ten_minutes()
    {
        $this->laboratory->update(['availability_mode' => 'open']);

        // 20 minutes idle
        $res20 = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'idle_timeout',
            'payload' => ['idle_minutes' => 20],
        ]);
        $res20->assertStatus(200);

        $this->assertDatabaseHas('anomalies', [
            'lab_session_id' => $this->session1->id,
            'type' => 'idle_timeout',
            'severity' => 'high',
            'description' => "Student {$this->student1->name} has been idle for 20 min",
        ]);

        // 30 minutes idle
        $res30 = $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'idle_timeout',
            'payload' => ['idle_minutes' => 30],
        ]);
        $res30->assertStatus(200);

        $this->assertDatabaseHas('anomalies', [
            'lab_session_id' => $this->session1->id,
            'type' => 'idle_timeout',
            'severity' => 'high',
            'description' => "Student {$this->student1->name} has been idle for 30 min",
        ]);
    }

    /**
     * Feature 11: Team labs idle detection is per-student and not suppressed by active teammates
     */
    public function test_team_lab_idle_detection_is_per_student_and_not_suppressed_by_teammate()
    {
        $this->laboratory->update(['is_group_lab' => true, 'availability_mode' => 'open']);

        // Create a team group with student1 and student2
        $group = Group::create([
            'lab_id' => $this->laboratory->id,
            'name' => 'Team Alpha',
        ]);
        $group->members()->attach([
            $this->student1->id,
            $this->student2->id,
        ]);

        $this->session1->update(['group_id' => $group->id]);
        // student2's open attempt from setUp joins the team (one open attempt per student and lab)
        $this->session2->update(['group_id' => $group->id, 'started_at' => now()]);
        $session2 = $this->session2;

        // Teammate 1 is actively working
        $this->asExtension($this->session1)->postJson("/api/v1/sessions/{$this->session1->id}/telemetry", [
            'event_type' => 'wpm_update',
            'payload' => ['wpm' => 75, 'keystroke_count' => 500],
        ])->assertStatus(200);

        // Teammate 2 goes idle and sends idle_timeout telemetry
        $resIdle = $this->asExtension($session2)->postJson("/api/v1/sessions/{$session2->id}/telemetry", [
            'event_type' => 'idle_timeout',
            'payload' => ['idle_minutes' => 10],
        ]);
        $resIdle->assertStatus(200);

        // Student 2 is flagged with idle anomaly individually
        $this->assertDatabaseHas('anomalies', [
            'lab_session_id' => $session2->id,
            'type' => 'idle_timeout',
            'description' => "Student {$this->student2->name} has been idle for 10 min",
        ]);

        // Student 1 has NO idle anomaly
        $this->assertDatabaseMissing('anomalies', [
            'lab_session_id' => $this->session1->id,
            'type' => 'idle_timeout',
        ]);
    }

    /**
     * Feature 11: WPM interaction keeps idle time in the overall session average divisor
     */
    public function test_wpm_calculation_does_not_exclude_idle_time()
    {
        // One open attempt per student and lab: this one replaces the setUp session
        $this->session1->update(['status' => 'abandoned']);
        $session = LabSession::create([
            'lab_id' => $this->laboratory->id,
            'user_id' => $this->student1->id,
            'status' => 'in_progress',
            'started_at' => now()->subMinutes(20),
            'keystroke_count' => 500, // 500 chars / 5 = 100 words
        ]);

        // Over 20 elapsed minutes with idle time included: 100 words / 20 min = 5 WPM
        $overallWpm = $session->calculateOverallWpm();
        $this->assertEquals(5, $overallWpm);

        // Updating wpm via telemetry without explicit wpm payload calculates whole-session average
        $this->asExtension($session)->postJson("/api/v1/sessions/{$session->id}/telemetry", [
            'event_type' => 'wpm_update',
            'payload' => ['keystroke_count' => 500],
        ])->assertStatus(200);

        $session->refresh();
        $this->assertEquals(5, $session->wpm);
    }
}
