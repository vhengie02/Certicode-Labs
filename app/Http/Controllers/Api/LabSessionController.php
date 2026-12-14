<?php

namespace App\Http\Controllers\Api;

use App\Events\AnomalyDetected;
use App\Events\ChatMessageSent;
use App\Events\DiffUpdated;
use App\Events\LeaderboardUpdated;
use App\Http\Controllers\Concerns\AuthorizesClassAccess;
use App\Http\Controllers\Controller;
use App\Http\Controllers\LabAttemptController;
use App\Models\Anomaly;
use App\Models\FaceEnrollment;
use App\Models\Group;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\LabSessionChat;
use App\Models\TeamDoc;
use App\Models\TeamDocUpdate;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Notifications\CameraFlagNotification;
use App\Services\AnomalyWarnings;
use App\Services\CodeSimilarityService;
use App\Services\LabTeams;
use App\Services\LlmEvaluationService;
use App\Support\CameraCheckFrame;
use App\Support\ExtensionDownload;
use App\Support\FaceAnalyzer;
use App\Support\FaceIdentity;
use App\Support\FaceScan;
use App\Support\Realtime;
use App\Support\ServerFaceCount;
use App\Support\TeamSync;
use App\Support\WebcamSnapshot;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class LabSessionController extends Controller
{
    use AuthorizesClassAccess;

    /**
     * Start a new laboratory session for a student.
     */
    public function startSession(Request $request, int $labId)
    {
        $lab = Laboratory::findOrFail($labId);
        $this->authorizeLabViewer($lab);
        $user = $request->user();

        // Feature 9: Live Lab availability gating
        if ($lab->isLiveLab()) {
            $lab->checkAndAutoCloseLive();

            if ($lab->isLiveNotStarted()) {
                return response()->json([
                    'error' => 'live_not_started',
                    'message' => 'This Live Lab has not been opened by the instructor yet. Please wait for the instructor to manually start the session.',
                ], 403);
            }

            if ($lab->isLiveClosed() || $lab->getRemainingLiveSeconds() <= 0) {
                return response()->json([
                    'error' => 'live_expired',
                    'message' => 'The countdown for this Live Lab has expired. Late joiners are not permitted to start.',
                ], 403);
            }
        }

        // The same pre-lab camera gate as the web start route
        $cameraCheck = LabAttemptController::recentCameraCheck($lab->id);
        if ($user->role === 'student' && ! $cameraCheck) {
            return response()->json([
                'error' => 'camera_not_verified',
                'message' => 'Webcam presence verification is mandatory before launching the workspace. Please complete the camera check.',
            ], 403);
        }

        // Resume the open attempt or start one (shared with the web start route)
        $session = $lab->findOrStartAttemptFor($user);
        if (! $session) {
            return response()->json([
                'error' => 'attempts_exhausted',
                'message' => 'You have used all your attempts for this lab. Ask your instructor if you need another one.',
            ], 403);
        }

        if ($cameraCheck) {
            LabAttemptController::recordCameraCheckOn($session, $cameraCheck);
        }

        return response()->json([
            'message' => 'Lab session started.',
            'session' => array_merge($session->toArray(), ['laboratory' => $lab->studentPayload()]),
        ]);
    }

    /**
     * Submit real-time telemetry logs (tab switches, webcam face detection status).
     */
    public function submitTelemetry(Request $request, int $sessionId)
    {
        $session = LabSession::findOrFail($sessionId);

        $request->validate([
            'event_type' => ['required', 'string', Rule::notIn(TelemetryLog::SERVER_EVENTS)],
            'payload' => 'nullable|array',
        ]);

        // The lab page going out of view is the expected workflow (students code in VS Code with
        // the page open behind it), so it is logged as its own event and never counted as a
        // switch. Pages loaded before this change still send it as tab_switch.
        $eventType = $request->event_type;
        $pageEvent = $request->input('payload.event');
        if ($eventType === 'tab_switch' && in_array($pageEvent, ['tab_hidden', 'tab_visible'], true)) {
            $eventType = $pageEvent === 'tab_hidden' ? 'lab_page_hidden' : 'lab_page_visible';
        }

        // Create log record. A webcam snapshot is kept once, on the anomaly it proves.
        $logPayload = $request->payload;
        if (is_array($logPayload)) {
            unset($logPayload['image_base64'], $logPayload['image_path']);
        }
        $log = TelemetryLog::create([
            'lab_session_id' => $session->id,
            'event_type' => $eventType,
            'payload' => $this->boundedPayload($logPayload, in_array($eventType, ['paste_anomaly', 'large_insert'], true) ? self::MAX_PASTE_PAYLOAD_BYTES : self::MAX_PAYLOAD_BYTES),
        ]);

        // Smart anomaly checks
        if ($eventType === 'tab_switch' || $eventType === 'focus_lost') {
            if ($eventType === 'focus_lost') {
                $session->increment('focus_lost_count');
            }

            // Count recent switches / focus losses in last 2 minutes
            $recentSwitches = TelemetryLog::where('lab_session_id', $session->id)
                ->whereIn('event_type', ['tab_switch', 'focus_lost'])
                ->where('created_at', '>=', now()->subMinutes(2))
                ->count();

            if ($recentSwitches >= 3) {
                $this->recordSwitchAnomaly($session, $eventType === 'focus_lost' ? 'excessive_focus_loss' : 'excessive_tab_switch', $recentSwitches, $request->payload);
            }
        }

        if ($request->event_type === 'wpm_update') {
            $wpm = (int) ($request->payload['wpm'] ?? 0);
            // The count only grows: older extension builds restart it at zero after a window reload
            $keystrokes = max((int) ($request->payload['keystroke_count'] ?? 0), (int) $session->keystroke_count);
            if ($keystrokes > 0 && (! isset($request->payload['wpm']) || $request->payload['wpm'] === null)) {
                $session->keystroke_count = $keystrokes;
                $wpm = $session->calculateOverallWpm();
            }
            $session->update([
                'wpm' => $wpm,
                'keystroke_count' => $keystrokes > 0 ? $keystrokes : $session->keystroke_count,
            ]);
        }

        // Feature 11: Idle Detection Anomaly Interceptor
        if ($request->event_type === 'idle_timeout') {
            $idleMinutes = (int) ($request->payload['idle_minutes'] ?? 10);
            if ($idleMinutes <= 0) {
                $idleMinutes = 10;
            }
            $session->recordIdleAnomaly($idleMinutes, $request->payload);
        }

        if ($request->event_type === 'paste_anomaly'
            && ! $this->isStarterPaste($session, $request->payload ?? [])
            && ! $this->isAlreadyFlaggedPaste($session, $request->payload ?? [])) {
            $session->increment('paste_anomaly_count');
            $pastedLen = (int) ($request->payload['pasted_length'] ?? 0);
            $snippet = mb_substr((string) ($request->payload['snippet'] ?? ''), 0, self::MAX_PASTE_SNIPPET_CHARS);
            $metadata = $request->payload;
            $metadata['snippet'] = $snippet;
            $metadata = $this->boundedPayload($metadata, self::MAX_PASTE_PAYLOAD_BYTES);
            // The extension says 'drop' for text dragged in from a browser or another app
            $what = ($request->payload['source'] ?? null) === 'drop'
                ? 'Code dragged into the editor from outside'
                : 'Unusual external code paste detected';

            $this->recordAndBroadcastAnomaly($session, [
                'type' => 'paste_anomaly',
                'severity' => $pastedLen > 100 ? 'high' : 'medium',
                'description' => $what.' ('.$pastedLen.' chars): '.Str::limit($snippet, 70),
                'metadata' => $metadata,
            ]);
        }

        // Work after the attempt closed can't change the submission, so it isn't flagged
        if ($eventType === 'starter_files_kept' && $session->status === 'in_progress') {
            $lines = (int) ($request->payload['changed_lines'] ?? 0);
            $names = collect((array) ($request->payload['files'] ?? []))->filter(fn ($name) => is_string($name))->implode(', ');

            $this->recordAndBroadcastAnomaly($session, [
                'type' => 'starter_files_kept',
                'severity' => 'medium',
                'description' => Str::limit("Started from files already in the folder instead of the starter code ({$lines} lines differ): {$names}", 250),
                'metadata' => $this->boundedPayload($request->payload),
            ]);
        }

        if ($eventType === 'external_file_change' && $session->status === 'in_progress') {
            $lines = (int) ($request->payload['changed_lines'] ?? 0);
            $file = (string) ($request->payload['file'] ?? 'a lab file');
            // A code file that appeared in the lab folder, copied in or written by another program
            $added = ($request->payload['added'] ?? false) === true;

            $this->recordAndBroadcastAnomaly($session, [
                'type' => 'external_file_change',
                'severity' => $lines >= self::LARGE_EXTERNAL_CHANGE_LINES ? 'high' : 'medium',
                'description' => Str::limit($added
                    ? "{$file} ({$lines} lines of code) was added to the lab folder outside the editor"
                    : "{$lines} lines of {$file} changed outside the editor", 250),
                'metadata' => $this->boundedPayload($request->payload),
            ]);
        }

        // Medium at most: a generated method or a large snippet looks the same as an AI tool's edit
        if ($eventType === 'large_insert' && $session->status === 'in_progress') {
            $length = (int) ($request->payload['inserted_length'] ?? 0);
            $file = (string) ($request->payload['file'] ?? 'a lab file');
            $metadata = $request->payload;
            $metadata['snippet'] = mb_substr((string) ($request->payload['snippet'] ?? ''), 0, self::MAX_PASTE_SNIPPET_CHARS);

            $this->recordAndBroadcastAnomaly($session, [
                'type' => 'large_insert',
                'severity' => 'medium',
                'description' => Str::limit("{$length} characters appeared in {$file} without being typed or pasted, such as from an AI tool or generated code", 250),
                'metadata' => $this->boundedPayload($metadata, self::MAX_PASTE_PAYLOAD_BYTES),
            ]);
        }

        if ($request->event_type === 'camera_absence') {
            // Face detection is less reliable in a dim room, so a miss is less certain and the
            // instructor should see why.
            $lowLight = (bool) ($request->payload['low_light'] ?? false);
            // Movement in a dark frame suggests someone the detector can't see. It can't prove
            // who, so the flag stays, softer and with the picture for the instructor to judge.
            if ($lowLight && ! empty($request->payload['movement_seen'])) {
                $this->recordCameraAnomaly($session, $request->payload, [
                    'type' => 'too_dark',
                    'severity' => 'low',
                    'description' => 'Too dark to confirm a face, but the camera saw movement.',
                ]);
            } else {
                $this->recordCameraAnomaly($session, $request->payload, [
                    'type' => 'no_face',
                    'severity' => $lowLight ? 'medium' : 'high',
                    'description' => $lowLight
                        ? 'Camera presence check failed during active lab session (low-light mode).'
                        : 'Camera presence check failed during active lab session.',
                ]);
            }
        }

        if ($request->event_type === 'prelab_verification_failed') {
            $this->recordCameraAnomaly($session, $request->payload, [
                'type' => 'no_face',
                'severity' => 'high',
                'description' => 'Pre-lab camera presence verification failed after 3 attempts: No face detected.',
            ], ['pre_lab' => true]);
        }

        if ($request->event_type === 'webcam_check') {
            $faceCount = (int) ($request->payload['face_count'] ?? 1);

            if ($faceCount === 0) {
                $this->recordCameraAnomaly($session, $request->payload, [
                    'type' => 'no_face',
                    'severity' => 'high',
                    'description' => 'No face detected in front of the camera during webcam check.',
                ]);
            } elseif ($faceCount > 1) {
                $this->recordCameraAnomaly($session, $request->payload, [
                    'type' => 'multiple_faces',
                    'severity' => 'medium',
                    'description' => 'Multiple faces detected in front of the camera.',
                ]);
            }
        }

        $session->update(['last_ping_at' => now()]);

        return response()->json([
            'status' => 'success',
            'log' => $log,
            // Fresh: a flag above may have given a warning or stopped the attempt
            'anomaly_warnings' => AnomalyWarnings::forStudent($session->fresh('laboratory')),
        ]);
    }

    /**
     * Flag frequent window or focus switching once per 2-minute window: a further switch in
     * the window raises the existing flag's count (and severity) instead of adding a new row.
     */
    protected function recordSwitchAnomaly(LabSession $session, string $type, int $recentSwitches, ?array $payload): void
    {
        $attributes = [
            'severity' => $recentSwitches >= 6 ? 'high' : 'medium',
            'description' => "Student switched window/focus {$recentSwitches} times within the last 2 minutes.",
        ];

        $open = Anomaly::where('lab_session_id', $session->id)
            ->where('type', $type)
            ->where('created_at', '>=', now()->subMinutes(2))
            ->latest('id')
            ->first();

        if ($open) {
            if ($open->severity === 'high') {
                unset($attributes['severity']);
            }
            $open->update($attributes);

            return;
        }

        $this->recordAndBroadcastAnomaly($session, ['type' => $type, 'metadata' => $this->boundedPayload($payload)] + $attributes);
    }

    /**
     * Record an anomaly and broadcast it in real time to instructor monitoring.
     */
    protected function recordAndBroadcastAnomaly(LabSession $session, array $attributes): Anomaly
    {
        $anomaly = Anomaly::create(array_merge(['lab_session_id' => $session->id], $attributes));
        try {
            event(new AnomalyDetected($session->id, [
                'id' => $anomaly->id,
                'type' => $anomaly->type,
                'severity' => $anomaly->severity,
                'description' => $anomaly->description,
                'snapshot_url' => $anomaly->snapshot_url,
                // Which anomaly warning this flag gave the student, if any (AnomalyWarnings)
                'warning_number' => $anomaly->warning_number,
                'created_at' => $anomaly->created_at ? $anomaly->created_at->toIso8601String() : now()->toIso8601String(),
                'user_id' => $session->user_id,
                'student_name' => $session->user->name ?? 'Student',
            ]));
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast AnomalyDetected: '.$e->getMessage());
        }

        return $anomaly;
    }

    /**
     * Record a camera anomaly with its validated webcam snapshot. Repeats are dropped:
     * a flag without a picture (e.g. the camera was unplugged) is raised once per
     * 5 minutes, and one with a picture at most every 20 seconds. Each flag keeps its own
     * picture, because the picture is the instructor's proof, up to MAX_SNAPSHOTS_PER_TYPE
     * per attempt: a covered camera sends the same dark frame all lab long.
     */
    protected function recordCameraAnomaly(LabSession $session, ?array $payload, array $attributes, array $extraMetadata = []): ?Anomaly
    {
        $attributes += $this->cameraSnapshotAttributes($payload, $extraMetadata);
        $hasSnapshot = $attributes['image_path'] !== null;

        $recent = Anomaly::where('lab_session_id', $session->id)
            ->where('type', $attributes['type']);

        $isRepeat = (clone $recent)
            ->where('created_at', '>=', $hasSnapshot ? now()->subSeconds(20) : now()->subMinutes(5))
            ->exists();
        if ($isRepeat) {
            return null;
        }

        if ($hasSnapshot && (clone $recent)->where('image_path', Anomaly::DB_SNAPSHOT)->count() >= self::MAX_SNAPSHOTS_PER_TYPE) {
            unset($attributes['metadata']['image_base64']);
            $attributes['image_path'] = null;
        }

        $anomaly = $this->recordAndBroadcastAnomaly($session, $attributes);
        $this->notifyInstructorOfCameraFlag($session, $anomaly);

        return $anomaly;
    }

    /** About 40 minutes of flags at the lab page's pace, so one attempt can't fill the database. */
    public const MAX_SNAPSHOTS_PER_TYPE = 60;

    /** Lines changed outside the editor from which the flag is high severity. */
    private const LARGE_EXTERNAL_CHANGE_LINES = 20;

    /** Camera flags in a lab within this many minutes of the last one don't notify again. */
    private const CAMERA_NOTIFY_QUIET_MINUTES = 15;

    /**
     * Send the class instructor an in-app notification for the first camera flag in a lab
     * after a quiet spell, so a closed monitoring page doesn't hide them. Later flags in the
     * same spell show up on the monitoring page only.
     */
    private function notifyInstructorOfCameraFlag(LabSession $session, Anomaly $anomaly): void
    {
        // Too soft a sign to interrupt anyone: it waits on the monitoring page
        if ($anomaly->type === 'too_dark') {
            return;
        }

        try {
            $hadRecentFlag = Anomaly::whereIn('type', ['no_face', 'multiple_faces', 'face_mismatch'])
                ->whereKeyNot($anomaly->id)
                ->where('created_at', '>=', now()->subMinutes(self::CAMERA_NOTIFY_QUIET_MINUTES))
                ->whereHas('labSession', fn ($q) => $q->where('lab_id', $session->lab_id))
                ->exists();
            if ($hadRecentFlag) {
                return;
            }

            $lab = $session->laboratory()->with('module.schoolClass.instructor')->first();
            $instructor = $lab?->module?->schoolClass?->instructor;
            if (! $instructor) {
                return;
            }

            $studentName = $session->user->name ?? 'A student';
            $what = match ($anomaly->type) {
                'multiple_faces' => 'more than one face',
                'face_mismatch' => 'a face that does not match the enrolled one',
                default => 'no face',
            };
            $instructor->notify(new CameraFlagNotification(
                "Camera flag: {$lab->title}",
                "The camera saw {$what} for {$studentName} in '{$lab->title}'. Open monitoring to review it and any flags that follow.",
                route('classes.telemetry', ['class_id' => $lab->module->class_id, 'lab' => $lab->id])
            ));
        } catch (\Throwable $e) {
            Log::warning('Camera flag notification failed: '.$e->getMessage());
        }
    }

    /** Largest client telemetry payload or flag metadata kept as sent (webcam snapshot not counted). */
    private const MAX_PAYLOAD_BYTES = 8192;

    /**
     * Pasted text kept for the instructor, and room for it in a payload: JSON can spend up to
     * six bytes on a character. Going over the byte limit would cut the text to 500 characters.
     */
    private const MAX_PASTE_SNIPPET_CHARS = 10000;

    private const MAX_PASTE_PAYLOAD_BYTES = 65536;

    /**
     * A client-sent payload, cut down if it is too large to store. Small scalar fields are
     * kept so the event still says what happened.
     */
    private function boundedPayload(?array $payload, int $maxBytes = self::MAX_PAYLOAD_BYTES): ?array
    {
        if ($payload === null || strlen((string) json_encode($payload)) <= $maxBytes) {
            return $payload;
        }

        $kept = collect($payload)
            ->filter(fn ($value) => is_scalar($value) || $value === null)
            ->map(fn ($value) => is_string($value) ? mb_substr($value, 0, 500) : $value)
            ->take(20)
            ->all();

        return strlen((string) json_encode($kept)) <= $maxBytes
            ? $kept + ['truncated' => true]
            : ['truncated' => true];
    }

    /**
     * Whether a reported paste is only the lab's own starter code, which older extension builds
     * report when they open a starter file. Line endings are ignored: starter files use LF, but
     * Windows editors report CRLF. Those builds send just the first 100 characters, so a cut-off
     * snippet also has to match the starter file's full length.
     */
    private function isStarterPaste(LabSession $session, array $payload): bool
    {
        $unifyEol = fn (string $text): string => str_replace(["\r\n", "\r"], "\n", $text);
        $rawSnippet = (string) ($payload['snippet'] ?? '');
        $snippet = trim($unifyEol($rawSnippet));
        if ($snippet === '') {
            return false;
        }

        $pastedLength = (int) ($payload['pasted_length'] ?? 0);
        $isWholePaste = $pastedLength <= mb_strlen($rawSnippet);

        foreach ($session->laboratory?->getStarterFilesList() ?? [] as $file) {
            $content = $unifyEol((string) ($file['content'] ?? ''));
            if (! str_contains($content, $snippet)) {
                continue;
            }

            $lfLength = mb_strlen($content);
            $crlfLength = $lfLength + substr_count($content, "\n");
            if ($isWholePaste || $pastedLength === $lfLength || $pastedLength === $crlfLength) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this attempt already has an open flag for the same pasted text. Pasting it again,
     * even into another file, stays on the timeline but doesn't alert the instructor again.
     * Once the instructor resolves the flag, the next paste raises a new one.
     */
    private function isAlreadyFlaggedPaste(LabSession $session, array $payload): bool
    {
        $pastedLength = (int) ($payload['pasted_length'] ?? 0);
        $snippet = mb_substr((string) ($payload['snippet'] ?? ''), 0, self::MAX_PASTE_SNIPPET_CHARS);

        return Anomaly::where('lab_session_id', $session->id)
            ->where('type', 'paste_anomaly')
            ->where('resolved', false)
            ->get(['metadata'])
            ->contains(fn (Anomaly $flag) => (int) ($flag->metadata['pasted_length'] ?? 0) === $pastedLength
                && ($flag->metadata['snippet'] ?? '') === $snippet);
    }

    /**
     * Anomaly `image_path` and `metadata` for a camera payload. Only a real JPEG/PNG sent
     * by the student is kept; a client-supplied path is never trusted.
     */
    protected function cameraSnapshotAttributes(?array $payload, array $extraMetadata = []): array
    {
        $payload = $payload ?? [];
        $snapshot = WebcamSnapshot::normalize($payload['image_base64'] ?? null);
        unset($payload['image_base64'], $payload['image_path']);
        $payload = $this->boundedPayload($payload) ?? [];

        if ($snapshot) {
            $payload['image_base64'] = $snapshot;
        }

        return [
            'image_path' => $snapshot ? Anomaly::DB_SNAPSHOT : null,
            'metadata' => array_merge($payload, $extraMetadata),
        ];
    }

    /**
     * Read the GitHub API to parse collaboration/contribution stats.
     * (Phase 1 Integration)
     */
    public function syncGithubContributions(Request $request, int $sessionId)
    {
        $session = LabSession::findOrFail($sessionId);
        $user = $session->user;

        if (! $session->github_repo_url) {
            return response()->json([
                'error' => 'No GitHub repository linked to this session.',
            ], 400);
        }

        if (! $user->github_username) {
            return response()->json([
                'error' => 'Student does not have a linked GitHub account.',
            ], 400);
        }

        // Parse owner and repo from URL (e.g. https://github.com/owner/repo)
        preg_match('/github\.com\/([^\/]+)\/([^\/]+)/', $session->github_repo_url, $matches);
        if (count($matches) < 3) {
            return response()->json(['error' => 'Invalid GitHub URL format.'], 400);
        }

        $owner = $matches[1];
        $repo = rtrim($matches[2], '.git');

        // Call GitHub API to list contributors / commits
        // Note: For production, a personal access token or OAuth token would be injected in headers
        $response = Http::withHeaders([
            'Accept' => 'application/vnd.github.v3+json',
            'User-Agent' => 'Certicode-Labs-App',
        ])->get("https://api.github.com/repos/{$owner}/{$repo}/stats/contributors");

        if ($response->failed()) {
            return response()->json([
                'error' => 'Failed to retrieve stats from GitHub. Code: '.$response->status(),
                'details' => $response->json(),
            ], 500);
        }

        $stats = $response->json();
        $userStats = null;

        // Search for user statistics
        foreach ($stats as $contributor) {
            if (strcasecmp($contributor['author']['login'], $user->github_username) === 0) {
                $userStats = $contributor;
                break;
            }
        }

        if (! $userStats) {
            return response()->json([
                'message' => 'No commits found for GitHub user: '.$user->github_username,
                'stats' => [],
            ]);
        }

        // Calculate metrics
        $commitsCount = $userStats['total'] ?? 0;
        $additions = 0;
        $deletions = 0;

        foreach ($userStats['weeks'] as $week) {
            $additions += $week['a'];
            $deletions += $week['d'];
        }

        // Log sync event in telemetry
        TelemetryLog::create([
            'lab_session_id' => $session->id,
            'event_type' => 'github_sync',
            'payload' => [
                'commits' => $commitsCount,
                'additions' => $additions,
                'deletions' => $deletions,
            ],
        ]);

        return response()->json([
            'message' => 'GitHub contribution stats synced.',
            'stats' => [
                'username' => $user->github_username,
                'commits' => $commitsCount,
                'lines_added' => $additions,
                'lines_deleted' => $deletions,
            ],
        ]);
    }

    /**
     * Get active laboratory session information.
     */
    /**
     * Sign a Pusher private-channel subscription for the VS Code extension, which has no web login.
     * Access to the session is already checked by the lab.session middleware (session token or user);
     * only that session's own channels can be signed.
     */
    public function authorizeBroadcast(Request $request, int $sessionId)
    {
        if (! Realtime::enabled()) {
            return response()->json(['error' => 'Live updates are not enabled.'], 404);
        }

        $validated = $request->validate([
            'socket_id' => ['required', 'string', 'regex:/^\d+\.\d+$/'],
            'channel_name' => ['required', 'string'],
        ]);

        $allowed = ["private-lab-session.{$sessionId}", "private-lab-session.{$sessionId}.chat"];
        if (! in_array($validated['channel_name'], $allowed, true)) {
            return response()->json(['error' => 'This channel does not belong to the session.'], 403);
        }

        return response()->json(Realtime::authorize($validated['channel_name'], $validated['socket_id']));
    }

    public function getSession(Request $request, int $sessionId)
    {
        $session = LabSession::with(['laboratory', 'user', 'group.members'])->findOrFail($sessionId);
        $lab = $session->laboratory;

        $isLiveExpired = false;
        if ($lab && $lab->isLiveLab()) {
            $lab->checkAndAutoCloseLive();
            $remaining = $lab->getRemainingLiveSeconds();
            $isLiveExpired = ($lab->live_status === 'closed' || $remaining <= 0);

            if ($isLiveExpired && $session->status === 'in_progress') {
                $session->update([
                    'status' => 'completed',
                    'ended_at' => $session->ended_at ?: now(),
                    'closed_at' => now(),
                ]);
            }

            $timeRemainingSeconds = $remaining;
            $elapsedSeconds = $lab->getLiveElapsedSeconds();
            $timeLimitSeconds = $lab->getLiveTotalDurationSeconds();
        } else {
            $timeLimitSeconds = ($lab->time_limit ?? 0) * 60;
            // A team's clock starts when its first teammate opens the lab, and stands still
            // while the attempt is paused
            $elapsedSeconds = $session->clockStartedAt() ? $session->clockElapsedSeconds() : 0;
            $timeRemainingSeconds = $timeLimitSeconds > 0 ? max(0, $timeLimitSeconds - $elapsedSeconds) : 0;
        }

        // Reading the session is not a heartbeat: the lab page polls this while it waits for
        // VS Code and pings /ping on its own. Only the extension's read below counts.

        $colors = ['#3ecf8e', '#38bdf8', '#f59e0b', '#a855f7', '#ec4899', '#10b981', '#6366f1'];
        $currentUser = $request->user() ?? $session->user;
        $userId = $currentUser?->id;
        $userName = $currentUser ? $currentUser->name : 'Student';
        $userColor = $colors[($userId ?? 0) % count($colors)];

        // Who leads the team, and so who can submit. Reading an open attempt also gives a team
        // that lost its leader a new one, so it is never stuck.
        $team = $session->group;
        $teamPayload = null;
        $inLab = collect();
        if ($team) {
            $leader = $session->status === 'in_progress' && $session->user
                ? app(LabTeams::class)->ensureLeader($team, $session->user)
                : $team->leader;
            $teamPayload = [
                'id' => $team->id,
                'name' => $team->name,
                'leader_id' => $leader?->id,
                'leader_name' => $leader?->name,
                'is_leader' => $leader?->id === $session->user_id,
                'can_submit' => $leader?->id === $session->user_id,
                'votes' => $this->leaderVotesPayload($team),
            ];
            $inLab = LabSession::where('lab_id', $session->lab_id)->where('group_id', $team->id)
                ->where('status', 'in_progress')->pluck('user_id');
        }

        $teammates = [];
        if ($session->group && $session->group->members) {
            foreach ($session->group->members as $member) {
                $mColor = $colors[$member->id % count($colors)];
                $nameParts = explode(' ', $member->name);
                $initials = strtoupper(substr($nameParts[0], 0, 1).(isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));
                $teammates[] = [
                    'id' => $member->id,
                    'name' => $member->name,
                    'initials' => $initials ?: 'ST',
                    'avatar_color' => $mColor,
                    'contribution_score' => (float) ($member->pivot->contribution_score ?? 0.0),
                    'is_leader' => $member->id === $teamPayload['leader_id'],
                    'in_lab' => $inLab->contains($member->id),
                ];
            }
        }

        $isVscodeSource = $request->input('source') === 'vscode'
            || $request->header('X-Client') === 'vscode'
            || $request->input('client') === 'vscode_extension';

        if ($isVscodeSource) {
            $session->update(['last_ping_at' => now()]);
            TelemetryLog::create([
                'lab_session_id' => $session->id,
                'event_type' => 'vscode_ping',
                'payload' => [
                    'source' => 'vscode',
                    'action' => 'get_session',
                    'extension_version' => $this->extensionVersionFrom($request),
                    'timestamp' => now()->toIso8601String(),
                ],
            ]);
        }

        // Only extension pings count. The browser page pings last_ping_at too, so it can't
        // tell us whether VS Code is still open. A clean shutdown reports itself right away.
        // Read from the telemetry rows, not the cache: on Vercel the cache is per request.
        $vscode = $this->vscodeConnection($session->id);
        $vscodePing = $vscode['last_ping'];
        $vscodeDisconnected = $vscode['disconnected'];
        $isVscodeConnected = ! $vscodeDisconnected && $vscodePing && $vscodePing->diffInSeconds(now(), true) < 45;

        $isCameraVerified = TelemetryLog::where('lab_session_id', $session->id)
            ->where('event_type', 'webcam_prelab_verification')
            ->exists();

        return response()->json([
            'session_id' => $session->id,
            'status' => $session->status,
            'camera_verified' => $isCameraVerified,
            'last_ping_at' => $session->last_ping_at ? $session->last_ping_at->toIso8601String() : null,
            'vscode_connected' => $isVscodeConnected,
            // Closed only once a reload would have reconnected; until then the page waits
            'vscode_closed' => $vscodeDisconnected && ! $vscode['reconnecting'],
            'vscode_reconnecting' => $vscode['reconnecting'],
            // Server-side age so the browser needn't trust its own clock. The extension pings every 15s.
            'vscode_ping_age_seconds' => $vscodePing ? (int) $vscodePing->diffInSeconds(now(), true) : null,
            ...$this->extensionVersionStatus($vscode['extension_version']),
            'vscode_last_ping_at' => $vscodePing?->toIso8601String(),
            'started_at' => $session->started_at,
            'elapsed_seconds' => $elapsedSeconds,
            'time_remaining_seconds' => $timeRemainingSeconds,
            'time_limit_minutes' => $lab->isLiveLab() ? (int) ($lab->getLiveTotalDurationSeconds() / 60) : ($lab->time_limit ?? 0),
            'availability_mode' => $lab->availability_mode ?? 'open',
            'live_status' => $lab->live_status ?? 'not_started',
            'is_live_expired' => $isLiveExpired,
            'shared_countdown' => (bool) $lab->isLiveLab(),
            'live_started_at' => $lab->live_started_at,
            'live_duration_minutes' => $lab->live_duration_minutes ?? $lab->time_limit ?? 60,
            'performance_score' => $session->performance_score,
            // What the student is told about anomaly warnings: never the flags themselves
            'anomaly_warnings' => AnomalyWarnings::forStudent($session),
            'completed_tasks' => $session->completed_tasks ?? [],
            'keystroke_count' => (int) $session->keystroke_count,
            'diff_stats' => $session->diff_stats ?? ['lines_added' => 0, 'lines_deleted' => 0, 'lines_modified' => 0],
            'code_contributions' => $session->group_id ? $session->teamContributions() : ($session->code_contributions ?? []),
            'realtime' => Realtime::clientConfig(),
            'current_user' => [
                'id' => $userId,
                'name' => $userName,
                'initials' => strtoupper(substr($userName, 0, 2)),
                'avatar_color' => $userColor,
            ],
            'is_group_lab' => (bool) $lab->is_group_lab,
            // Whether teammates type in the same files (the extension then asks for /team-doc)
            'team_sync' => [
                'enabled' => TeamDoc::allowedFor($session),
                // Goes up when the team's channel and key are replaced: the extension then fetches the new ones
                'rotation' => TeamDoc::existingFor($session)?->rotation ?? 0,
            ],
            'team' => $teamPayload,
            'teammates' => $teammates,
            'laboratory' => $lab->studentPayload(),
        ]);
    }

    /**
     * Largest submission, in characters. Far above any lab's code, and small enough that the
     * grader isn't pushed into a timeout, which would fall back to the weaker pattern checks.
     */
    private const MAX_SUBMISSION_CHARS = 100000;

    private const MAX_SUBMISSION_FILES = 50;

    private const SUBMISSION_TOO_LONG = 'This submission is too large to grade. Remove generated or unrelated code and try again.';

    /** Diagnostics kept for the grading prompt, and how much of each field. */
    private const MAX_DIAGNOSTICS = 50;

    private const MAX_DIAGNOSTIC_FIELD_CHARS = 500;

    private function validateSubmission(Request $request): void
    {
        $request->validate([
            'code' => 'nullable|string|max:'.self::MAX_SUBMISSION_CHARS,
            'files' => 'nullable|array|max:'.self::MAX_SUBMISSION_FILES,
            'files.*.content' => 'nullable|string|max:'.self::MAX_SUBMISSION_CHARS,
            'language' => 'required|string',
            'diagnostics' => 'nullable|array',
        ], [
            'code.max' => self::SUBMISSION_TOO_LONG,
            'files.max' => self::SUBMISSION_TOO_LONG,
            'files.*.content.max' => self::SUBMISSION_TOO_LONG,
        ]);
    }

    /**
     * The submission's other code files, for the grader: everything sent except the main file
     * ($code), blank files, and notes and data.
     */
    private function otherCodeFiles(Request $request, string $code): array
    {
        return collect(LabSession::normalizeSubmittedFiles($request->input('files')))
            ->filter(fn ($file) => LabSession::isCodeFile($file['name']) && trim($file['content']) !== '' && $file['content'] !== $code)
            ->values()
            ->all();
    }

    /**
     * Run an AI-based check progress check-in-progress assessment.
     */
    /**
     * Keep only IDE diagnostics that belong to the submitted files. The extension reports
     * diagnostics for every document VS Code knows about, and an error in an unrelated file
     * (settings.json, another project) must not fail the submission's syntax gate. They go into
     * the grading prompt, so they are cut down here rather than refused: a badly broken file
     * has many errors, and that must not stop the student submitting.
     */
    private function submittedFileDiagnostics(Request $request): array
    {
        $diagnostics = array_filter((array) $request->input('diagnostics', []), 'is_array');
        $fileNames = collect((array) $request->input('files', []))
            ->pluck('name')
            ->filter()
            ->map(fn ($name) => ltrim(str_replace('\\', '/', (string) $name), '/'));

        if ($fileNames->isNotEmpty()) {
            $diagnostics = array_filter($diagnostics, function ($diag) use ($fileNames) {
                $file = ltrim(str_replace('\\', '/', (string) ($diag['file'] ?? '')), '/');

                return $file !== '' && $fileNames->contains(fn ($name) => $file === $name || str_ends_with($file, '/'.$name));
            });
        }

        return array_map(
            fn (array $diag) => array_map(
                fn ($value) => is_scalar($value) ? mb_substr((string) $value, 0, self::MAX_DIAGNOSTIC_FIELD_CHARS) : '',
                Arr::only($diag, ['file', 'line', 'message', 'source'])
            ),
            array_slice(array_values($diagnostics), 0, self::MAX_DIAGNOSTICS)
        );
    }

    public function checkProgress(Request $request, int $sessionId)
    {
        $session = LabSession::with('laboratory')->findOrFail($sessionId);

        if (! $session->acceptsWork()) {
            return $this->attemptClosedResponse($session);
        }
        if ($refusal = $this->refuseOtherStudent($request, $session)) {
            return $refusal;
        }

        $this->validateSubmission($request);

        return $this->whileGrading($session, fn () => $this->gradeProgress($request, $session));
    }

    private function gradeProgress(Request $request, LabSession $session)
    {
        $code = $request->code;
        if (empty($code) && ! empty($request->input('files')) && is_array($request->input('files'))) {
            foreach ($request->input('files') as $f) {
                if (! empty($f['is_primary']) && ! empty($f['content'])) {
                    $code = $f['content'];
                    break;
                }
            }
            if (empty($code) && count($request->input('files')) > 0) {
                $code = $request->input('files')[0]['content'] ?? '';
            }
        }
        $code = $code ?? '';

        $diagnostics = $this->submittedFileDiagnostics($request);
        $evaluationService = app(LlmEvaluationService::class);
        $evaluation = $evaluationService->evaluate($session, $code, $request->language, $diagnostics, $this->otherCodeFiles($request, $code));

        $completedTasks = [];
        if (isset($evaluation['tasks']) && is_array($evaluation['tasks'])) {
            foreach ($evaluation['tasks'] as $taskEval) {
                if (! empty($taskEval['completed'])) {
                    $completedTasks[] = (int) $taskEval['id'];
                }
            }
        }

        $session = $this->updateIfInProgress($session, null, [
            'completed_tasks' => $completedTasks,
            'performance_score' => (float) ($evaluation['correctness_score'] ?? $session->performance_score),
            'submitted_code' => $code,
            'submitted_files' => $request->input('files'),
        ]) ?? $session->refresh();

        if ($session->status !== 'in_progress') {
            return $this->attemptClosedResponse($session);
        }

        TelemetryLog::create([
            'lab_session_id' => $session->id,
            'event_type' => 'check_progress',
            'payload' => [
                'language' => $request->language,
                'correctness_score' => $evaluation['correctness_score'] ?? null,
                'completed_tasks_count' => count($completedTasks),
            ],
        ]);

        // Broadcast live leaderboard update
        $this->broadcastLeaderboardUpdate($session);

        $studentEvaluation = Arr::except($evaluation, [
            'ai_grade_summary',
            'competencies',
            'code_quality_notes',
            'summary',
        ]);

        return response()->json([
            'status' => 'success',
            'completed_tasks' => $completedTasks,
            'performance_score' => $session->performance_score,
            'evaluation' => $studentEvaluation,
        ]);
    }

    /**
     * Submit session, grade, map competencies, and mark completed.
     */
    public function submitSession(Request $request, int $sessionId)
    {
        $session = LabSession::with('laboratory')->findOrFail($sessionId);

        // A finished, timed-out or live-closed attempt keeps its grade: no regrading
        if (! $session->acceptsWork()) {
            return $this->attemptClosedResponse($session);
        }

        if ($refusal = $this->refuseOtherStudent($request, $session)) {
            return $refusal;
        }

        // A team hands in one piece of work, and its leader is the one who hands it in
        if ($session->group && $session->user) {
            $leader = app(LabTeams::class)->ensureLeader($session->group, $session->user);
            if ($leader?->id !== $session->user_id) {
                $who = $leader ? "your team leader, {$leader->name}," : 'your team leader';

                return response()->json([
                    'error' => 'not_team_leader',
                    'message' => "Only {$who} can submit this lab. Update the CertiCode Labs extension if you don't see who leads your team.",
                    'leader_id' => $leader?->id,
                ], 403);
            }
        }

        $this->validateSubmission($request);

        // The team's lock on top of the attempt's own: the submit closes every teammate's
        // attempt, and the leader can change while one is being graded
        $teamLock = $session->submitLock();
        if ($teamLock && ! $teamLock->get()) {
            return $this->gradingInProgressResponse();
        }

        try {
            return $this->whileGrading($session, fn () => $this->gradeSubmission($request, $session));
        } finally {
            $teamLock?->release();
        }
    }

    /**
     * Teammates can read each other's attempts, but grading one is its own student's to ask
     * for: otherwise a teammate could hand in the team's work through the leader's attempt.
     */
    private function refuseOtherStudent(Request $request, LabSession $session): ?JsonResponse
    {
        $caller = $request->user();
        if (! $caller || $caller->role !== 'student' || $caller->id === $session->user_id) {
            return null;
        }

        return response()->json([
            'error' => 'not_your_attempt',
            'message' => 'This is a teammate\'s attempt. Only they can have it graded.',
        ], 403);
    }

    private function gradingInProgressResponse(): JsonResponse
    {
        return response()->json([
            'error' => 'grading_in_progress',
            'message' => 'This lab is already being graded. Wait for that result before trying again.',
        ], 409);
    }

    /**
     * Give a teammate's attempt the result of the team's submit. Only an attempt that is
     * still open, or was closed for inactivity or during this grading, takes it. One that
     * had already ended keeps its own end time, so the time they spent isn't stretched.
     */
    private function closeWithTeamResult(LabSession $mate, LabSession $graded, CarbonInterface $gradingStartedAt): ?LabSession
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($mate, $graded, $gradingStartedAt) {
            $current = LabSession::whereKey($mate->id)->lockForUpdate()->first();

            $takesResult = $current && ($current->status === 'in_progress'
                || $current->status === 'abandoned'
                || ($current->ended_at && $current->ended_at->gte($gradingStartedAt)));
            if (! $takesResult) {
                return null;
            }

            $result = $graded->only(['status', 'completed_tasks', 'performance_score', 'ai_grade_summary', 'submitted_code', 'submitted_files']);
            if ($current->status === 'in_progress' || ! $current->ended_at) {
                $result['ended_at'] = $graded->ended_at;
            }

            $current->setRelation('laboratory', $graded->laboratory);
            $current->update($result);

            return $current;
        });
    }

    private function gradeSubmission(Request $request, LabSession $session)
    {
        // When the attempt ends: grading time isn't the student's. Whole seconds, to compare
        // with the stored ended_at
        $gradingStartedAt = now()->startOfSecond();

        $code = $request->code;
        if (empty($code) && ! empty($request->input('files')) && is_array($request->input('files'))) {
            foreach ($request->input('files') as $f) {
                if (! empty($f['is_primary']) && ! empty($f['content'])) {
                    $code = $f['content'];
                    break;
                }
            }
            if (empty($code) && count($request->input('files')) > 0) {
                $code = $request->input('files')[0]['content'] ?? '';
            }
        }
        $code = $code ?? '';

        // Keep the code before grading, so a request cut off mid-grade doesn't lose it.
        // The attempt stays open, so the student can submit again.
        if (! $this->updateIfInProgress($session, null, ['submitted_code' => $code, 'submitted_files' => $request->input('files')])) {
            return $this->attemptClosedResponse($session->refresh());
        }

        // AI task-completion evaluation
        $diagnostics = $this->submittedFileDiagnostics($request);
        $evaluationService = app(LlmEvaluationService::class);
        $evaluation = $evaluationService->evaluate($session, $code, $request->language, $diagnostics, $this->otherCodeFiles($request, $code));

        $completedTasks = [];
        if (isset($evaluation['tasks']) && is_array($evaluation['tasks'])) {
            foreach ($evaluation['tasks'] as $taskEval) {
                if (! empty($taskEval['completed'])) {
                    $completedTasks[] = (int) $taskEval['id'];
                }
            }
        }

        $finalScore = (float) ($evaluation['correctness_score'] ?? 0.0);
        $completed = $this->updateIfInProgress($session, $gradingStartedAt, [
            'status' => 'completed',
            'ended_at' => $gradingStartedAt,
            'completed_tasks' => $completedTasks,
            'performance_score' => $finalScore,
            'ai_grade_summary' => $this->withStudentFeedback($evaluation, $session, $completedTasks),
            'submitted_code' => $code,
            'submitted_files' => $request->input('files'),
        ]);

        if (! $completed) {
            return $this->attemptClosedResponse($session->refresh());
        }
        $session = $completed;

        // Competency scores follow from the update above (LabSession's save hook)

        // On a group lab the leader's submit is the team's: every teammate who took part gets
        // the same result, saved before the code run like the leader's own.
        $graded = collect([$session]);
        if ($session->group_id) {
            foreach ($session->teamAttemptSessions($gradingStartedAt)->where('id', '!=', $session->id) as $mate) {
                if ($closed = $this->closeWithTeamResult($mate, $session, $gradingStartedAt)) {
                    $graded->push($closed);
                }
            }
        }

        foreach ($graded as $gradedSession) {
            TelemetryLog::create([
                'lab_session_id' => $gradedSession->id,
                'event_type' => 'session_completed',
                'payload' => [
                    'language' => $request->language,
                    'final_score' => $finalScore,
                    'completed_tasks_count' => count($completedTasks),
                    // On a group lab: the leader who handed the team's work in
                    ...($session->group_id ? ['submitted_by' => $session->user_id] : []),
                ],
            ]);
        }

        // Broadcast live leaderboard update
        $this->broadcastLeaderboardUpdate($session);

        // The team's shared document is done with: the submitted files are the record now
        if ($session->group_id && $session->team_started_at) {
            TeamDoc::where('group_id', $session->group_id)->where('lab_id', $session->lab_id)
                ->where('team_started_at', $session->team_started_at)->delete();
        }

        // Compare the new submission with the cohort once, here, rather than on every view
        // of the monitoring page
        app(CodeSimilarityService::class)->refreshLabReportQuietly($session->lab_id);

        $labTitle = $session->laboratory->title ?? 'your lab';
        foreach ($graded as $gradedSession) {
            $gradedSession->notifyStudents(
                "Lab submitted: {$labTitle}",
                ($session->group_id ? "Your team's submission" : 'Your submission')." for '{$labTitle}' was received and graded. Score: {$finalScore}% (".count($completedTasks).' tasks passed).'
                    .(! empty($evaluation['provisional']) ? ' This grade is provisional until your instructor reviews it.' : ''),
                type: 'grade',
                wholeTeam: false,
            );
        }
        $session->notifyInstructorOfSubmission();

        $studentEvaluation = Arr::except($evaluation, [
            'ai_grade_summary',
            'competencies',
            'code_quality_notes',
            'summary',
        ]);

        return response()->json([
            'status' => 'success',
            'completed_tasks' => $completedTasks,
            'performance_score' => $session->performance_score,
            'evaluation' => $studentEvaluation,
            'summary' => $this->submissionSummary($session->fresh('laboratory')),
            ...($session->group_id ? ['team' => [
                'submitted_by' => $session->user_id,
                'graded_user_ids' => $graded->pluck('user_id')->sort()->values()->all(),
            ]] : []),
        ]);
    }

    /** Files kept in a diff's per-file list. */
    private const MAX_DIFF_FILES = 50;

    /**
     * The answer to grading or submitting an attempt that is no longer open.
     */
    private function attemptClosedResponse(LabSession $session)
    {
        // Paused, not closed: the student waits for the instructor, and the work stays
        if ($session->isPaused()) {
            return response()->json([
                'error' => 'attempt_paused',
                'message' => 'Your attempt is paused after '.AnomalyWarnings::MAX_WARNINGS.' anomaly warnings. Your instructor will resume or stop it.',
                'session_status' => $session->status,
                'anomaly_warnings' => AnomalyWarnings::forStudent($session),
            ], 409);
        }

        return response()->json([
            'error' => 'session_not_in_progress',
            'message' => $session->status === 'in_progress'
                ? 'Time is up for this lab, so it can no longer be graded.'
                : 'This lab attempt has already ended, so it can no longer be graded.',
            'session_status' => $session->status,
        ], 409);
    }

    /**
     * Grade while holding the session's grading lock (LabSession::gradingLock), so a
     * check-progress and a submit (or two of either) never grade one attempt at once.
     */
    private function whileGrading(LabSession $session, \Closure $grade)
    {
        $lock = $session->gradingLock();

        if (! $lock->get()) {
            return $this->gradingInProgressResponse();
        }

        try {
            return $grade();
        } finally {
            $lock->release();
        }
    }

    /**
     * Save a grade only while the attempt is still open, checked under a row lock. A submit
     * also lands if the attempt was closed after its grading began (time ran out or the live
     * lab ended mid-grade), since it was sent in time. Returns null when nothing was saved.
     */
    private function updateIfInProgress(LabSession $session, ?CarbonInterface $acceptClosedSince, array $attributes): ?LabSession
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($session, $acceptClosedSince, $attributes) {
            $current = LabSession::whereKey($session->id)->lockForUpdate()->first();

            $open = $current && ($current->status === 'in_progress'
                || ($acceptClosedSince && $current->ended_at && $current->ended_at->gte($acceptClosedSince)));
            if (! $open) {
                return null;
            }

            $current->setRelation('laboratory', $session->laboratory);
            $current->update($attributes);

            return $current;
        });
    }

    /**
     * The grade record to store, with the feedback the student is shown added under
     * 'student_feedback', so their results page can show it again later. The rest of the
     * record stays the instructor's (see LabSession::studentFeedback).
     */
    private function withStudentFeedback(array $evaluation, LabSession $session, array $completedTasks): ?array
    {
        $gradeSummary = $evaluation['ai_grade_summary'] ?? null;
        if (! is_array($gradeSummary)) {
            return null;
        }

        $taskFeedback = [];
        foreach (is_array($evaluation['tasks'] ?? null) ? $evaluation['tasks'] : [] as $task) {
            if (isset($task['id']) && is_string($task['feedback'] ?? null)) {
                $taskFeedback[(int) $task['id']] = $task['feedback'];
            }
        }

        // The checklist as it was graded, task text included: editing the lab later renumbers
        // its tasks, and the results page must still match each result to the right task
        $checklist = [];
        foreach ($session->laboratory?->studentTasks() ?? [] as $task) {
            $id = (int) $task['id'];
            $checklist[] = [
                'id' => $id,
                'task' => (string) $task['task'],
                'done' => in_array($id, $completedTasks, true),
                'feedback' => $taskFeedback[$id] ?? '',
            ];
        }

        // A provisional grade's feedback opens with a note saying so (markProvisional). The
        // results page shows that from needs_review instead, so it goes once the instructor regrades.
        $overall = (string) ($evaluation['overall_feedback'] ?? '');
        if (! empty($evaluation['provisional'])) {
            $overall = (string) preg_replace('/^Provisional grade[^.]*\.\s*/', '', $overall);
        }

        $gradeSummary['student_feedback'] = [
            'overall' => $overall,
            'code_quality' => (string) ($evaluation['code_quality_feedback'] ?? ''),
            'tasks' => $checklist,
        ];

        return $gradeSummary;
    }

    /**
     * What the student sees once a lab is submitted: time spent, score, tasks, typing
     * speed, and, in a live lab, their place on the leaderboard.
     */
    private function submissionSummary(LabSession $session): array
    {
        $lab = $session->laboratory;
        $isLive = $lab && $lab->isLiveLab();
        $elapsed = $session->timeSpentSeconds();

        $place = null;
        $participants = null;
        if ($isLive) {
            $board = collect($this->getLeaderboard($session->id)->getData(true)['leaderboard'] ?? []);
            $entry = $board->firstWhere('id', $session->id) ?? $board->firstWhere('user_id', $session->user_id);
            $place = $entry['rank'] ?? null;
            $participants = $board->count();
        }

        return [
            'time_spent_seconds' => $elapsed,
            'score' => (float) $session->performance_score,
            'tasks_completed' => is_array($session->completed_tasks) ? count($session->completed_tasks) : 0,
            'tasks_total' => is_array($lab?->tasks_definition) ? count($lab->tasks_definition) : 0,
            'wpm' => (int) ($session->calculateOverallWpm() ?: $session->wpm),
            'is_live' => $isLive,
            'place' => $place,
            'participants' => $participants,
        ];
    }

    /**
     * Record real-time line diffs and contribution metrics.
     */
    public function recordDiff(Request $request, int $sessionId)
    {
        $session = LabSession::with(['laboratory', 'user'])->findOrFail($sessionId);

        $validated = $request->validate([
            'lines_added' => 'required|integer|min:0',
            'lines_deleted' => 'required|integer|min:0',
            'lines_modified' => 'nullable|integer|min:0',
            'files' => 'nullable|array',
            'files.*.name' => 'required|string|max:255',
            'files.*.added' => 'nullable|integer|min:0',
            'files.*.deleted' => 'nullable|integer|min:0',
            'files.*.modified' => 'nullable|integer|min:0',
            'blame_blocks' => 'nullable|array',
        ]);

        $currentUser = $request->user() ?? $session->user;
        if (! $currentUser) {
            return response()->json(['error' => 'no_student', 'message' => 'This session has no student to credit.'], 403);
        }
        $userId = $currentUser->id;
        $userName = $currentUser->name;
        $colors = ['#3ecf8e', '#38bdf8', '#f59e0b', '#a855f7', '#ec4899', '#10b981', '#6366f1'];
        $userColor = $colors[$userId % count($colors)];

        $diffStats = [
            'lines_added' => (int) $request->lines_added,
            'lines_deleted' => (int) $request->lines_deleted,
            'lines_modified' => (int) ($request->lines_modified ?? 0),
            // Capped, not rejected: the totals above still count, and this goes out in a broadcast
            'files' => array_slice($validated['files'] ?? [], 0, self::MAX_DIFF_FILES),
            'updated_at' => now()->toIso8601String(),
        ];

        // Maintain contribution aggregation per student
        $contributions = $session->code_contributions ?? [];
        $existingIndex = -1;
        foreach ($contributions as $idx => $c) {
            if (($c['user_id'] ?? null) == $userId) {
                $existingIndex = $idx;
                break;
            }
        }

        $userContrib = [
            'user_id' => $userId,
            'name' => $userName,
            'avatar_color' => $userColor,
            'lines_added' => (int) $request->lines_added,
            'lines_deleted' => (int) $request->lines_deleted,
            'lines_modified' => (int) ($request->lines_modified ?? 0),
            'last_active_at' => now()->toIso8601String(),
            'edit_count' => ($existingIndex >= 0 ? ($contributions[$existingIndex]['edit_count'] ?? 1) + 1 : 1),
        ];

        if ($existingIndex >= 0) {
            $contributions[$existingIndex] = $userContrib;
        } else {
            $contributions[] = $userContrib;
        }

        $session->update([
            'diff_stats' => $diffStats,
            'code_contributions' => $contributions,
        ]);

        // Percentages are shares of the whole team's lines, which span every teammate's session
        $contributions = $session->teamContributions();
        $session->update(['code_contributions' => $contributions]);

        if ($session->group_id) {
            foreach ($contributions as $c) {
                \DB::table('group_members')
                    ->where('group_id', $session->group_id)
                    ->where('user_id', $c['user_id'])
                    ->update(['contribution_score' => $c['contribution_percent']]);
            }
        }

        // Broadcast real-time line diff update
        try {
            event(new DiffUpdated($session->id, $diffStats, $contributions));
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast DiffUpdated: '.$e->getMessage());
        }

        return response()->json([
            'status' => 'success',
            'diff_stats' => $diffStats,
            'code_contributions' => $contributions,
        ]);
    }

    /**
     * What a teammate's extension needs to type in the team's shared document: where the
     * team's channel is and the key its edits are encrypted with.
     */
    public function teamDoc(Request $request, int $sessionId)
    {
        $session = LabSession::with('laboratory')->findOrFail($sessionId);
        if ($refusal = $this->refuseAllButTheTeammate($request, $session)) {
            return $refusal;
        }

        $doc = TeamDoc::forSession($session);
        if (! $doc) {
            return response()->json(['enabled' => false]);
        }

        return response()->json([
            'enabled' => true,
            'topic' => $doc->topic,
            'key' => $doc->key,
            ...TeamSync::clientConfig(),
            'last_update_id' => $doc->lastUpdateId(),
        ]);
    }

    /**
     * The edits stored for the team's document, oldest first, for a teammate who joins late
     * or has nobody online to catch up from.
     */
    public function teamDocUpdates(Request $request, int $sessionId)
    {
        $session = LabSession::with('laboratory')->findOrFail($sessionId);
        if ($refusal = $this->refuseAllButTheTeammate($request, $session)) {
            return $refusal;
        }
        if (! $doc = TeamDoc::forSession($session)) {
            return $this->teamSyncOffResponse();
        }

        $updates = $doc->updates()->where('id', '>', (int) $request->query('after', 0))->orderBy('id')->get(['id', 'payload']);

        return response()->json([
            'updates' => $updates->map(fn (TeamDocUpdate $update) => ['id' => $update->id, 'payload' => $update->payload])->all(),
            'last_update_id' => $updates->last()?->id ?? $doc->lastUpdateId(),
        ]);
    }

    /**
     * Keep a batch of edits to the team's document. The server stores it as it came and never
     * reads it. "seed" is the starter files, kept only if nothing was stored yet, so two
     * teammates opening the lab together don't both put them in. "replaces_through" is a
     * teammate folding everything up to that update into this one.
     */
    public function storeTeamDocUpdate(Request $request, int $sessionId)
    {
        $session = LabSession::with('laboratory')->findOrFail($sessionId);
        if ($refusal = $this->refuseAllButTheTeammate($request, $session)) {
            return $refusal;
        }
        if (! $doc = TeamDoc::forSession($session)) {
            return $this->teamSyncOffResponse();
        }

        $data = $request->validate([
            'payload' => ['required', 'string', 'max:'.TeamDocUpdate::MAX_PAYLOAD_CHARS, 'regex:/^[A-Za-z0-9+\/]+={0,2}$/'],
            'seed' => 'nullable|boolean',
            'replaces_through' => 'nullable|integer|min:1',
        ]);
        $author = ($request->user() ?? $session->user)?->id;

        // Only this team's document row is locked, so teams don't wait on each other
        return \Illuminate\Support\Facades\DB::transaction(function () use ($doc, $data, $author) {
            $doc = TeamDoc::whereKey($doc->id)->lockForUpdate()->first();
            if (! $doc) {
                // The leader submitted a moment ago, and the document went with it
                return $this->teamSyncOffResponse();
            }
            if (! empty($data['seed']) && $doc->updates()->exists()) {
                return response()->json(['error' => 'already_seeded', 'last_update_id' => $doc->lastUpdateId()], 409);
            }
            if (empty($data['replaces_through']) && $doc->needsCompaction()) {
                return response()->json(['error' => 'compaction_needed', 'last_update_id' => $doc->lastUpdateId()], 409);
            }

            $update = $doc->updates()->create(['user_id' => $author, 'payload' => $data['payload']]);
            $chars = (int) $doc->payload_chars + strlen($data['payload']);
            if (! empty($data['replaces_through'])) {
                $replaced = $doc->updates()->where('id', '<=', $data['replaces_through'])->whereKeyNot($update->id);
                $chars -= (int) (clone $replaced)->get(['payload'])->sum(fn (TeamDocUpdate $old) => strlen($old->payload));
                $replaced->delete();
            }
            $doc->update(['payload_chars' => max(0, $chars)]);

            return response()->json(['id' => $update->id], 201);
        });
    }

    /**
     * The team's channel, key and edits go to its members' extensions only: the session's own
     * student, signed in or by the session's token. Not to teammates through someone else's
     * session, and not to instructors or admins, who can read the submitted work instead.
     */
    private function refuseAllButTheTeammate(Request $request, LabSession $session): ?JsonResponse
    {
        $caller = $request->user();
        if (! $caller || $caller->id === $session->user_id) {
            return null;
        }

        return response()->json([
            'error' => 'not_your_attempt',
            'message' => 'Only the student working in this attempt can use its shared files.',
        ], 403);
    }

    private function teamSyncOffResponse(): JsonResponse
    {
        return response()->json(['error' => 'team_sync_off', 'message' => 'Shared typing is not on for this attempt.'], 409);
    }

    /**
     * Choose the team's leader from the extension. The leader hands over; anyone else votes.
     */
    public function chooseLeader(Request $request, int $sessionId)
    {
        $session = LabSession::with('group')->findOrFail($sessionId);
        $team = $session->group;
        if (! $team) {
            return response()->json(['error' => 'no_team', 'message' => 'This attempt has no team.'], 403);
        }

        $actor = $request->user() ?? $session->user;
        if (! $actor) {
            return response()->json(['error' => 'no_student', 'message' => 'This session has no student to act as.'], 403);
        }

        $candidate = User::findOrFail((int) $request->validate(['candidate_id' => 'required|integer'])['candidate_id']);
        $teams = app(LabTeams::class);
        $changed = $teams->chooseLeader($team, $actor, $candidate);

        return response()->json([
            'status' => 'success',
            'changed' => $changed,
            'leader_id' => $team->fresh()->leader_id,
            'votes' => $this->leaderVotesPayload($team),
        ]);
    }

    /**
     * @return array<int, array{voter_id: int, candidate_id: int}>
     */
    private function leaderVotesPayload(Group $team): array
    {
        $votes = app(LabTeams::class)->leaderVotes($team);

        return array_map(fn ($voter, $candidate) => ['voter_id' => $voter, 'candidate_id' => $candidate], array_keys($votes), $votes);
    }

    /**
     * Chat is for teammates, so solo labs have none.
     */
    private function refuseChatForSoloLab(LabSession $session): ?JsonResponse
    {
        if ($session->laboratory?->is_group_lab) {
            return null;
        }

        return response()->json(['error' => 'chat_disabled', 'message' => 'Chat is only available in group labs.'], 403);
    }

    /**
     * Get ephemeral team chats for active session.
     */
    public function getChats(Request $request, int $sessionId)
    {
        $session = LabSession::findOrFail($sessionId);
        if ($refusal = $this->refuseChatForSoloLab($session)) {
            return $refusal;
        }

        // Teammates each have their own session, so the team's chat spans all of them
        $chats = LabSessionChat::whereIn('lab_session_id', $session->teamSessionIds())
            ->orderBy('id', 'asc')
            ->limit(100)
            ->get()
            ->map(fn (LabSessionChat $chat) => $chat->toPayload());

        return response()->json([
            'status' => 'success',
            'chats' => $chats,
        ]);
    }

    /**
     * Send an ephemeral team chat message.
     */
    public function sendChat(Request $request, int $sessionId)
    {
        $session = LabSession::findOrFail($sessionId);
        if ($refusal = $this->refuseChatForSoloLab($session)) {
            return $refusal;
        }

        $request->validate([
            'message' => 'required|string|max:2000',
            'code_snippet' => 'nullable|string|max:5000',
        ]);

        $currentUser = $request->user() ?? $session->user;
        if (! $currentUser) {
            return response()->json(['error' => 'no_student', 'message' => 'This session has no student to post as.'], 403);
        }
        $userId = $currentUser->id;
        $userName = $currentUser->name;

        $chat = LabSessionChat::create([
            'lab_session_id' => $session->id,
            'user_id' => $userId,
            'user_name' => $userName,
            'avatar_color' => LabSessionChat::AVATAR_COLORS[$userId % count(LabSessionChat::AVATAR_COLORS)],
            'message' => $request->message,
            'code_snippet' => $request->code_snippet,
        ]);

        $chatPayload = $chat->toPayload();

        // Broadcast real-time ephemeral chat to every teammate's session channel
        try {
            foreach ($session->teamSessionIds() as $teamSessionId) {
                event(new ChatMessageSent($teamSessionId, $chatPayload));
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast ChatMessageSent: '.$e->getMessage());
        }

        return response()->json([
            'status' => 'success',
            'chat' => $chatPayload,
        ]);
    }

    /**
     * Retrieve live leaderboard rankings for the laboratory session.
     */
    public function getLeaderboard(int $sessionId)
    {
        $session = LabSession::with('laboratory')->findOrFail($sessionId);
        $lab = $session->laboratory;
        $timeLimitSeconds = $lab ? ($lab->isLiveLab() ? $lab->getLiveTotalDurationSeconds() : ($lab->time_limit ?? 0) * 60) : 0;

        $sessions = LabSession::with(['user', 'group'])
            ->where('lab_id', $session->lab_id)
            ->get()
            ->filter(fn ($s) => $s->user !== null)
            ->groupBy(function ($s) {
                return $s->group_id ? 'g_'.$s->group_id : 'u_'.$s->user_id;
            })
            ->map(function ($userSessions) use ($timeLimitSeconds) {
                $bestSession = $userSessions->sort(function ($a, $b) {
                    $aTasks = is_array($a->completed_tasks) ? count($a->completed_tasks) : 0;
                    $bTasks = is_array($b->completed_tasks) ? count($b->completed_tasks) : 0;
                    if ($aTasks !== $bTasks) {
                        return $bTasks <=> $aTasks;
                    }
                    $aEnd = $a->ended_at ?: now();
                    $bEnd = $b->ended_at ?: now();
                    $aDur = $a->started_at ? max(0, abs((int) $a->started_at->diffInSeconds($aEnd, true))) : 9999999;
                    $bDur = $b->started_at ? max(0, abs((int) $b->started_at->diffInSeconds($bEnd, true))) : 9999999;
                    if ($aDur !== $bDur) {
                        return $aDur <=> $bDur;
                    }

                    return $b->id <=> $a->id;
                })->first();

                $s = $bestSession;
                $tasksCount = is_array($s->completed_tasks) ? count($s->completed_tasks) : 0;
                $duration = 0;
                if ($s->started_at) {
                    $end = $s->ended_at ?: now();
                    $duration = max(0, abs((int) $s->started_at->diffInSeconds($end, true)));
                    if ($timeLimitSeconds > 0 && $duration > $timeLimitSeconds) {
                        $duration = $timeLimitSeconds;
                    }
                }

                $name = $s->user->name ?? 'Student';
                $nameParts = explode(' ', $name);
                $initials = strtoupper(substr($nameParts[0], 0, 1).(isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));

                $hours = floor($duration / 3600);
                $mins = floor(($duration % 3600) / 60);
                $secs = $duration % 60;
                $elapsedTime = $hours > 0
                    ? sprintf('%d:%02d:%02d', $hours, $mins, $secs)
                    : sprintf('%02d:%02d', $mins, $secs);

                return [
                    'id' => $s->id,
                    'user_id' => $s->user_id,
                    'name' => $name,
                    'initials' => $initials ?: 'ST',
                    'is_team' => (bool) $s->group_id,
                    'group_name' => $s->group->name ?? null,
                    'tasks_completed' => $tasksCount,
                    'status' => $s->status,
                    'elapsed_seconds' => $duration,
                    'elapsed_time' => $elapsedTime,
                    'wpm' => $s->wpm ?? 0,
                    'focus_lost_count' => $s->focus_lost_count ?? 0,
                    'paste_anomaly_count' => $s->paste_anomaly_count ?? 0,
                    // A team's row is shown by its best session, which may be a teammate's
                    'is_current' => (bool) auth()->id() && $userSessions->contains('user_id', auth()->id()),
                ];
            })
            ->sort(function ($a, $b) {
                // Priority 1: Tasks completed desc
                if ($a['tasks_completed'] !== $b['tasks_completed']) {
                    return $b['tasks_completed'] <=> $a['tasks_completed'];
                }

                // Priority 2: Elapsed time asc
                return $a['elapsed_seconds'] <=> $b['elapsed_seconds'];
            })
            ->values()
            ->map(function ($item, $index) {
                $item['rank'] = $index + 1;

                return $item;
            });

        $lab = $session->laboratory;
        $sharedRemaining = null;
        $sharedRemainingFormatted = null;
        if ($lab && $lab->isLiveLab()) {
            $lab->checkAndAutoCloseLive();
            $sharedRemaining = $lab->getRemainingLiveSeconds();
            $sharedRemainingFormatted = sprintf('%02d:%02d', floor($sharedRemaining / 60), $sharedRemaining % 60);
        }

        return response()->json([
            'status' => 'success',
            'availability_mode' => $lab ? ($lab->availability_mode ?? 'open') : 'open',
            'live_status' => $lab ? $lab->live_status : null,
            'shared_time_remaining' => $sharedRemaining,
            'shared_time_remaining_formatted' => $sharedRemainingFormatted,
            'leaderboard' => $sessions,
        ]);
    }

    /**
     * Broadcast live leaderboard data over WebSocket.
     */
    protected function broadcastLeaderboardUpdate(LabSession $session)
    {
        try {
            $lbResponse = $this->getLeaderboard($session->id);
            $lbData = $lbResponse->getData(true);
            event(new LeaderboardUpdated($session->id, $lbData));
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast LeaderboardUpdated: '.$e->getMessage());
        }
    }

    /**
     * Leave a lab session (the extension's Exit, the lab page's "stop proctoring").
     *
     * For the student this only records that they left: the attempt stays open, so they can
     * come back and submit, and it ends through submit, time running out or the instructor.
     * Ending it here used to finalize it ungraded, which cost students their only attempt.
     * Staff still end the session outright, as from the monitoring page.
     */
    public function endSession(Request $request, int $sessionId)
    {
        $session = LabSession::findOrFail($sessionId);

        if (! in_array($request->user()?->role, ['admin', 'instructor'], true)) {
            if ($session->status === 'in_progress') {
                TelemetryLog::create([
                    'lab_session_id' => $session->id,
                    'event_type' => 'session_left',
                    'payload' => ['timestamp' => now()->toIso8601String()],
                ]);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'You left the lab. Your attempt stays open until you submit it or time runs out.',
                'session' => $session,
            ]);
        }

        $session->update([
            'status' => 'completed',
            'ended_at' => $session->ended_at ?: now(),
            'closed_at' => now(),
        ]);

        // Purge ephemeral chat
        LabSessionChat::where('lab_session_id', $session->id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Lab session completed and ephemeral records purged.',
            'session' => $session,
        ]);
    }

    /**
     * Reopen an individual lab session.
     */
    public function reopenSession(Request $request, int $sessionId)
    {
        // Reopening a completed session allows resubmission, so only staff may do it.
        if (! in_array($request->user()?->role, ['admin', 'instructor'], true)) {
            return response()->json([
                'error' => 'Unauthorized action. Only instructors or admins can reopen a session.',
            ], 403);
        }

        $session = LabSession::findOrFail($sessionId);
        if ($session->hasOtherOpenAttempt()) {
            return response()->json([
                'error' => 'other_attempt_open',
                'message' => 'This student has another attempt open on this lab. End that one before reopening this one.',
            ], 409);
        }
        // The time limit counts from now, or the attempt would time out again at once
        $session->reopen();

        return response()->json([
            'status' => 'success',
            'message' => 'Lab session reopened.',
            'session' => $session,
        ]);
    }

    /**
     * Heartbeat / Liveness ping from student browser or VS Code workspace.
     */
    public function pingSession(Request $request, int $sessionId)
    {
        $session = LabSession::with('laboratory')->find($sessionId);
        if (! $session) {
            return response()->json(['error' => 'Session not found'], 404);
        }

        $lab = $session->laboratory;

        // A live lab is timed by its shared countdown: once that runs out the lab closes,
        // which submits the attempt
        if ($session->status === 'in_progress' && $lab && $lab->isLiveLab() && $lab->checkAndAutoCloseLive()) {
            $session->refresh();
        }

        // An open lab's attempt times out once its time limit (a team's shared clock) and the
        // grace period have passed, unless a submit sent in time is still grading
        if ($session->status === 'in_progress' && $session->isPastTimeLimit()
            && $session->abandonUnlessGrading(['last_ping_at' => now()])) {
            return response()->json([
                'status' => 'abandoned',
                'is_active' => false,
                'message' => 'Laboratory session time limit has expired.',
                'time_remaining_seconds' => 0,
            ]);
        }

        if ($session->status !== 'in_progress') {
            return response()->json([
                'status' => $session->status,
                'is_active' => false,
                'message' => "Session is {$session->status}.",
                'time_remaining_seconds' => 0,
                'anomaly_warnings' => AnomalyWarnings::forStudent($session),
            ]);
        }

        $isVscode = $request->input('source') === 'vscode'
            || $request->header('X-Client') === 'vscode'
            || $request->input('client') === 'vscode_extension';

        if ($isVscode) {
            TelemetryLog::create([
                'lab_session_id' => $session->id,
                'event_type' => 'vscode_ping',
                'payload' => [
                    'source' => 'vscode',
                    'extension_version' => $this->extensionVersionFrom($request),
                    'timestamp' => now()->toIso8601String(),
                ],
            ]);
        }

        $updateData = ['last_ping_at' => now()];
        if ($request->has('wpm')) {
            $updateData['wpm'] = (int) $request->input('wpm');
        }
        if ($request->has('keystroke_count')) {
            $updateData['keystroke_count'] = (int) $request->input('keystroke_count');
        }
        $session->update($updateData);

        $timeLimitSec = $session->timeLimitSeconds();
        // Stands still while the attempt is paused
        $elapsed = $session->clockStartedAt() ? $session->clockElapsedSeconds() : 0;
        $remainingSeconds = $timeLimitSec !== null ? max(0, $timeLimitSec - $elapsed) : 0;
        if ($lab && $lab->isLiveLab()) {
            $remainingSeconds = $lab->getRemainingLiveSeconds();
        }

        return response()->json([
            'status' => 'success',
            'session_id' => $session->id,
            'session_status' => $session->status,
            'connection_state' => 'active',
            'is_active' => true,
            'time_remaining_seconds' => $remainingSeconds,
            'anomaly_warnings' => AnomalyWarnings::forStudent($session),
            'timestamp' => now()->toIso8601String(),
            ...$this->extensionVersionStatus(
                $isVscode ? $this->extensionVersionFrom($request) : $this->vscodeConnection($session->id)['extension_version']
            ),
        ]);
    }

    /**
     * The extension build making this request. Builds before version reporting send no
     * header, which counts as an empty version.
     */
    private function extensionVersionFrom(Request $request): string
    {
        $version = trim((string) $request->header('X-Extension-Version', ''));

        return preg_match('/^\d+(\.\d+){0,3}$/', $version) ? $version : '';
    }

    /**
     * What the extension last told the server about this session, from the telemetry rows
     * (the cache is per request on Vercel): its last ping time, the build that sent it, and
     * whether a clean shutdown came after it.
     *
     * @return array{last_ping: ?Carbon, extension_version: ?string, disconnected: bool, reconnecting: bool}
     */
    private function vscodeConnection(int $sessionId): array
    {
        $lastPing = TelemetryLog::where('lab_session_id', $sessionId)
            ->where('event_type', 'vscode_ping')
            ->latest('id')
            ->first();
        // Leaving the session stops the pings just like closing VS Code does
        $lastDisconnect = TelemetryLog::where('lab_session_id', $sessionId)
            ->whereIn('event_type', ['vscode_disconnected', 'session_left'])
            ->latest('id')
            ->first(['id', 'event_type', 'created_at']);

        $disconnected = $lastDisconnect !== null && (! $lastPing || $lastDisconnect->id > $lastPing->id);
        // A window reload shuts the extension down too, and it resumes within seconds.
        // Leaving on purpose is not a reload, so nothing is coming back to wait for.
        $reconnecting = $disconnected
            && $lastDisconnect->event_type === 'vscode_disconnected'
            && Carbon::parse($lastDisconnect->created_at)->diffInSeconds(now(), true) < self::VSCODE_RELOAD_GRACE_SECONDS;

        return [
            // created_at is filled in by the database, so the model holds it as a string
            'last_ping' => $disconnected || ! $lastPing ? null : Carbon::parse($lastPing->created_at),
            // Pings logged before versions were recorded say nothing about the build
            'extension_version' => $lastPing && is_array($lastPing->payload) && array_key_exists('extension_version', $lastPing->payload)
                ? (string) $lastPing->payload['extension_version']
                : null,
            'disconnected' => $disconnected,
            'reconnecting' => $reconnecting,
        ];
    }

    /** How long after a clean shutdown the extension may resume before VS Code counts as closed. */
    private const VSCODE_RELOAD_GRACE_SECONDS = 12;

    /**
     * Whether the extension connected to this session is older than the minimum supported build.
     * Null until the extension has pinged at least once.
     */
    private function extensionVersionStatus(?string $version): array
    {
        $minVersion = (string) config('services.vscode_extension.min_version', '0.0.0');

        return [
            'extension_version' => $version ?: null,
            'extension_min_version' => $minVersion,
            'extension_outdated' => $version === null ? null : ($version === '' || version_compare($version, $minVersion, '<')),
            'extension_download_url' => ExtensionDownload::url(),
        ];
    }

    /**
     * The VS Code extension reports that its window is closing, so the browser page
     * can leave camera mode without waiting for the ping to go stale.
     */
    public function vscodeDisconnect(int $sessionId)
    {
        $session = LabSession::find($sessionId);
        if (! $session) {
            return response()->json(['error' => 'Session not found'], 404);
        }

        // Counts as closed until the next ping (see vscodeConnection)
        TelemetryLog::create([
            'lab_session_id' => $session->id,
            'event_type' => 'vscode_disconnected',
            'payload' => [
                'source' => 'vscode',
                'timestamp' => now()->toIso8601String(),
            ],
        ]);

        if ($session->status === 'in_progress' && $session->group && $session->user) {
            app(LabTeams::class)->notice($session->group, "{$session->user->name} left the lab.", $session->user);
        }

        return response()->json(['status' => 'success', 'vscode_connected' => false]);
    }

    /**
     * Manually trigger open Live Lab via API (Feature 9).
     */
    public function openLive(Request $request, int $labId)
    {
        $user = $request->user();
        if (! $user || ! in_array($user->role, ['admin', 'instructor'])) {
            return response()->json([
                'error' => 'Unauthorized action. Only instructors or admins can manage Live Labs.',
            ], 403);
        }

        $lab = Laboratory::findOrFail($labId);
        $this->authorizeLabManager($lab);
        $duration = $request->input('duration_minutes') ? (int) $request->input('duration_minutes') : null;
        $lab->openLive($duration);

        return response()->json([
            'status' => 'success',
            'message' => 'Live Lab opened and shared countdown started.',
            'laboratory' => $lab,
            'remaining_seconds' => $lab->getRemainingLiveSeconds(),
        ]);
    }

    /**
     * Manually end Live Lab via API, auto-submitting student work (Feature 9 & 7A).
     */
    public function endLive(Request $request, int $labId)
    {
        $user = $request->user();
        if (! $user || ! in_array($user->role, ['admin', 'instructor'])) {
            return response()->json([
                'error' => 'Unauthorized action. Only instructors or admins can manage Live Labs.',
            ], 403);
        }

        $lab = Laboratory::findOrFail($labId);
        $this->authorizeLabManager($lab);
        $lab->closeLive();

        return response()->json([
            'status' => 'success',
            'message' => 'Live Lab ended and all active student sessions auto-submitted.',
            'laboratory' => $lab,
        ]);
    }

    /**
     * Reopen Live Lab via API with leftover remaining duration (Feature 9).
     */
    public function reopenLive(Request $request, int $labId)
    {
        $user = $request->user();
        if (! $user || ! in_array($user->role, ['admin', 'instructor'])) {
            return response()->json([
                'error' => 'Unauthorized action. Only instructors or admins can manage Live Labs.',
            ], 403);
        }

        $lab = Laboratory::findOrFail($labId);
        $this->authorizeLabManager($lab);
        $extendMinutes = $request->input('extend_minutes') ?? $request->input('add_minutes');
        $extendMinutes = $extendMinutes ? (int) $extendMinutes : null;
        $success = $lab->reopenLive($extendMinutes);

        if (! $success) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot reopen Live Lab: countdown duration has already fully expired. Live Labs do not grant a fresh duration.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Live Lab reopened with remaining leftover countdown.',
            'laboratory' => $lab,
            'remaining_seconds' => $lab->getRemainingLiveSeconds(),
        ]);
    }

    /**
     * Feature 8: Pre-Lab Camera Permission & AI Presence Verification Gate (Session Level)
     */
    public function verifyCamera(Request $request, int $sessionId)
    {
        $session = LabSession::findOrFail($sessionId);

        if ($refusal = $this->monitoringConsentRefusal($request->user() ?? $session->user)) {
            return $refusal;
        }

        $status = $request->input('status', 'granted'); // granted, denied, blocked
        $faceCount = (int) $request->input('face_count', 0); // A check that reports nothing found nothing
        $imageBase64 = $request->input('image_base64');

        if ($status === 'denied' || $status === 'blocked') {
            TelemetryLog::create([
                'lab_session_id' => $session->id,
                'event_type' => 'webcam_permission_denied',
                'payload' => [
                    'reason' => $request->input('reason', 'Camera access was denied by the user.'),
                    'timestamp' => now()->toISOString(),
                ],
            ]);

            return response()->json([
                'status' => 'error',
                'verified' => false,
                'error' => 'permission_denied',
                'message' => 'Camera permission is required to access and unlock this laboratory workspace.',
            ], 403);
        }

        if ($faceCount === 0) {
            Anomaly::create([
                'lab_session_id' => $session->id,
                'type' => 'no_face',
                'severity' => 'high',
                'description' => 'Pre-lab facial verification failed: No face detected in frame.',
            ] + $this->cameraSnapshotAttributes(['image_base64' => $imageBase64], ['pre_lab' => true]));

            return response()->json([
                'status' => 'error',
                'verified' => false,
                'error' => 'no_face_detected',
                'message' => 'No face detected in camera reference frame. Please look directly at the webcam.',
            ], 422);
        }

        if ($faceCount > 1) {
            Anomaly::create([
                'lab_session_id' => $session->id,
                'type' => 'multiple_faces',
                'severity' => 'medium',
                'description' => 'Pre-lab facial verification failed: Multiple faces detected.',
            ] + $this->cameraSnapshotAttributes(['image_base64' => $imageBase64], ['pre_lab' => true, 'face_count' => $faceCount]));

            return response()->json([
                'status' => 'error',
                'verified' => false,
                'error' => 'multiple_faces',
                'message' => 'Multiple faces detected in frame. Only the enrolled student may be present.',
            ], 422);
        }

        $frame = CameraCheckFrame::inspect($imageBase64);
        if ($frame->isUnreadable()) {
            return $this->unreadableCameraFrameResponse();
        }

        $blockMinutes = LabAttemptController::cameraBlockMinutesLeft($request, $session->lab_id);
        if ($blockMinutes > 0) {
            return $this->cameraBlockedResponse($blockMinutes);
        }

        $student = $request->user() ?? $session->user;
        if ($refusal = $this->cameraFrameRefusal($frame, $student)) {
            return response()->json(['status' => 'error', 'verified' => false] + $refusal, 422);
        }

        // An enrolled student resuming a lab scans their face again, matched with the enrolled
        // one. A student with no enrollment yet (a lab started before face scans) carries on
        // with the face count: the scan is asked of them before their next lab.
        $faceMatch = null;
        $enrollment = FaceScan::appliesTo($student) ? $student->currentFaceEnrollment() : null;
        if ($enrollment) {
            $face = $this->checkFaceScan($request, $enrollment, $session->lab_id);
            if (isset($face['error'])) {
                if ($face['error'] === 'face_mismatch' && $face['frame']) {
                    $this->recordCameraAnomaly($session, ['image_base64' => $face['frame']->dataUri()], [
                        'type' => 'face_mismatch',
                        'severity' => 'high',
                        'description' => 'Resuming the lab, the face scan did not match the face enrolled on this account.',
                    ], ['pre_lab' => true, 'face_match' => $face['face_match']]);
                }

                return response()->json(['status' => 'error', 'verified' => false, 'error' => $face['error'], 'message' => $face['message']], 422);
            }
            $frame = $face['frame'];
            $faceMatch = $face['face_match'];
        }

        // Successfully verified. The picture is kept for the class instructor: the face count
        // is the browser's claim, and the picture is what they can check it against. With the
        // server count on, a different count flags the attempt (ServerFaceCount). A face scan
        // counted the faces in all its pictures already.
        $serverCheck = $faceMatch ? null : ServerFaceCount::check($frame, $faceCount);
        $framePayload = LabAttemptController::cameraFramePayload($frame, $serverCheck) + ($faceMatch ? ['face_match' => $faceMatch] : []);
        TelemetryLog::create([
            'lab_session_id' => $session->id,
            'event_type' => TelemetryLog::CAMERA_CHECK_EVENT,
            'payload' => [
                'verified' => true,
                'face_count' => $faceCount,
                'low_light' => $request->boolean('low_light'),
                'verified_at' => now()->toISOString(),
            ] + $framePayload,
        ]);
        LabAttemptController::flagUnusualCameraCheck($session, $framePayload);

        LabAttemptController::rememberCameraCheck($request, $session->lab_id, $request->boolean('low_light'), $frame, $serverCheck, $faceMatch);
        if ($request->hasSession()) {
            // This attempt already has the picture; the login session needn't carry it too
            $request->session()->forget("camera_verified_lab_{$session->lab_id}.frame");
        }

        return response()->json([
            'status' => 'success',
            'verified' => true,
            'message' => 'Camera permission and AI presence verified successfully. Workspace unlocked.',
        ]);
    }

    /**
     * Feature 8: Pre-Lab Camera Permission & AI Presence Verification Gate (Lab Level)
     */
    public function verifyCameraLab(Request $request, int $labId)
    {
        $lab = Laboratory::findOrFail($labId);
        $this->authorizeLabViewer($lab);

        if ($refusal = $this->monitoringConsentRefusal($request->user())) {
            return $refusal;
        }

        $status = $request->input('status', 'granted'); // granted, denied, blocked
        $faceCount = (int) $request->input('face_count', 0); // A check that reports nothing found nothing

        if ($status === 'denied' || $status === 'blocked') {
            return response()->json([
                'status' => 'error',
                'verified' => false,
                'error' => 'permission_denied',
                'message' => 'Camera permission is required to start this laboratory exercise.',
            ], 403);
        }

        $blockMinutes = LabAttemptController::cameraBlockMinutesLeft($request, $labId);
        if ($blockMinutes > 0) {
            return $this->cameraBlockedResponse($blockMinutes);
        }

        if ($faceCount === 0) {
            return $this->failedCameraCheckResponse(
                $request, $lab, 'no_face_detected',
                'No face detected in camera reference frame. Please face the webcam directly.',
            );
        }

        if ($faceCount > 1) {
            return $this->failedCameraCheckResponse(
                $request, $lab, 'multiple_faces',
                'Multiple faces detected in frame. Only one student is permitted.',
            );
        }

        $frame = CameraCheckFrame::inspect($request->input('image_base64'));
        if ($frame->isUnreadable()) {
            return $this->unreadableCameraFrameResponse();
        }

        if ($refusal = $this->cameraFrameRefusal($frame, $request->user())) {
            return $this->failedCameraCheckResponse($request, $lab, $refusal['error'], $refusal['message']);
        }

        // With face scans on, a student's check is a live face scan matched with their
        // enrolled face; its front picture is the one kept, and its own face count stands in
        // for the server count
        if (FaceScan::appliesTo($request->user())) {
            $enrollment = $request->user()->currentFaceEnrollment();
            if (! $enrollment) {
                return $this->faceEnrollmentRequiredResponse();
            }

            $face = $this->checkFaceScan($request, $enrollment, $labId);
            if (isset($face['error'])) {
                return $face['counts']
                    ? $this->failedCameraCheckResponse($request, $lab, $face['error'], $face['message'])
                    : response()->json(['status' => 'error', 'verified' => false, 'error' => $face['error'], 'message' => $face['message']], 422);
            }

            LabAttemptController::rememberCameraCheck($request, $labId, $request->boolean('low_light'), $face['frame'], null, $face['face_match']);

            return response()->json([
                'status' => 'success',
                'verified' => true,
                'message' => 'Face scan matched. Workspace unlocked.',
            ]);
        }

        // The attempt doesn't exist yet: the server count rides along with the picture and
        // flags the attempt when the lab starts (LabAttemptController::recordCameraCheckOn)
        LabAttemptController::rememberCameraCheck($request, $labId, $request->boolean('low_light'), $frame, ServerFaceCount::check($frame, $faceCount));

        return response()->json([
            'status' => 'success',
            'verified' => true,
            'message' => 'Camera permission and AI presence verified. Workspace unlocked.',
        ]);
    }

    /**
     * The face scan for a pre-lab camera check (or a resume): the steps to follow and the
     * browser's targets. `required: false` when this student's checks don't scan faces.
     */
    public function faceChallenge(Request $request, int $labId): JsonResponse
    {
        $lab = Laboratory::findOrFail($labId);
        $this->authorizeLabViewer($lab);
        $user = $request->user();

        if (! FaceScan::appliesTo($user)) {
            return response()->json(['required' => false]);
        }
        if (! $user->currentFaceEnrollment()) {
            // A lab started before the student enrolled resumes on the face count (verifyCamera)
            return $lab->openAttemptOf($user)
                ? response()->json(['required' => false])
                : $this->faceEnrollmentRequiredResponse();
        }

        return response()->json(['required' => true] + FaceScan::issueChallenge($request, FaceScan::labPurpose($labId)));
    }

    /**
     * The in-lab face check: every couple of minutes the lab page sends the fingerprint of the
     * face on camera. When it isn't the enrolled student's, the page sends that picture too,
     * the face scan function measures it, and a confirmed mismatch flags the attempt.
     */
    public function faceMatch(Request $request, int $sessionId): JsonResponse
    {
        $session = LabSession::findOrFail($sessionId);
        $student = $session->user;
        $enrollment = FaceScan::appliesTo($student) ? $student->currentFaceEnrollment() : null;
        if ($session->status !== 'in_progress' || ! $enrollment) {
            return response()->json(['status' => 'skipped']);
        }

        $descriptor = $request->input('descriptor');
        if (! FaceIdentity::isDescriptor($descriptor)) {
            return response()->json(['status' => 'error', 'error' => 'invalid_descriptor'], 422);
        }

        $browser = FaceScan::match($enrollment, $descriptor);
        if ($browser['result'] !== FaceIdentity::MISMATCH) {
            $enrollment->forceFill(['last_matched_at' => now()])->save();

            return response()->json(['status' => 'success', 'match' => true]);
        }

        $frame = CameraCheckFrame::inspect($request->input('image_base64'));
        if (! $frame->passes()) {
            return response()->json(['status' => 'success', 'match' => false, 'send_picture' => true]);
        }

        $measured = FaceAnalyzer::analyze([$frame]);
        $faceMatch = ['result' => FaceIdentity::MISMATCH, 'distance' => $browser['distance'], 'server_check' => FaceScan::SERVER_UNAVAILABLE];
        if ($measured !== null) {
            $m = $measured[0];
            // Nobody, or several people, on the server's count: the presence checks cover that
            if ($m['face_count'] !== 1 || ! $m['descriptor']) {
                return response()->json(['status' => 'success', 'match' => false, 'flagged' => false]);
            }
            $server = FaceScan::match($enrollment, $m['descriptor']);
            if ($server['result'] !== FaceIdentity::MISMATCH) {
                return response()->json(['status' => 'success', 'match' => true]);
            }
            $faceMatch = $server + ['server_check' => FaceScan::SERVER_VERIFIED];
        }

        $this->recordCameraAnomaly($session, ['image_base64' => $frame->dataUri()], [
            'type' => 'face_mismatch',
            // The browser's word alone is weaker than the server's measure
            'severity' => $faceMatch['server_check'] === FaceScan::SERVER_VERIFIED ? 'high' : 'medium',
            'description' => 'During the lab, the face on camera did not match the face enrolled on this account.',
        ], ['face_match' => $faceMatch]);

        return response()->json([
            'status' => 'success',
            'match' => false,
            'flagged' => true,
            // Fresh: a confirmed mismatch gives a warning and may stop the attempt
            'anomaly_warnings' => AnomalyWarnings::forStudent($session->fresh('laboratory')),
        ]);
    }

    /**
     * Run the face scan sent with a pre-lab check and match it with the enrolled face. Either
     * the kept picture and the match (`frame`, `face_match`), or a refusal (`error`, `message`,
     * and `counts` when it uses up one of the student's attempts).
     *
     * @return array{frame?: CameraCheckFrame|null, face_match?: array<string, mixed>, error?: string, message?: string, counts?: bool}
     */
    private function checkFaceScan(Request $request, FaceEnrollment $enrollment, int $labId): array
    {
        $scan = FaceScan::verify($request, $enrollment->user, FaceScan::labPurpose($labId), acceptBrowserMeasures: true);

        if ($scan['status'] === FaceScan::EXPIRED) {
            return ['error' => 'face_scan_expired', 'message' => $scan['message'], 'counts' => false];
        }
        if ($scan['status'] !== FaceScan::PASSED) {
            return ['error' => 'face_scan_'.$scan['status'], 'message' => $scan['message'], 'counts' => true];
        }

        $faceMatch = FaceScan::match($enrollment, $scan['descriptor']) + ['server_check' => $scan['server_check']];
        if ($faceMatch['result'] === FaceIdentity::MISMATCH) {
            return [
                'error' => 'face_mismatch',
                'message' => "The face on camera doesn't match the face enrolled on this account. Only the account's student can take this lab.",
                'counts' => true,
                'frame' => $scan['front_frame'],
                'face_match' => $faceMatch,
            ];
        }

        $enrollment->forceFill(['last_matched_at' => now()])->save();

        return ['frame' => $scan['front_frame'], 'face_match' => $faceMatch];
    }

    private function faceEnrollmentRequiredResponse(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'verified' => false,
            'error' => 'face_enrollment_required',
            'message' => 'Scan your face before your first lab, so the camera check can tell it is you.',
            'url' => route('face-enrollment.show'),
        ], 409);
    }

    /** Count a failed pre-lab check, locking the student out when it was their last attempt. */
    /**
     * The refusal for a camera check from someone who hasn't agreed to monitoring, or null when
     * it can go ahead. Every way into a lab needs a camera check, so this covers them all.
     */
    private function monitoringConsentRefusal(?User $user): ?JsonResponse
    {
        if (! config('legal.enforce') || ! $user || $user->hasMonitoringConsent()) {
            return null;
        }

        return response()->json([
            'status' => 'error',
            'verified' => false,
            'error' => 'monitoring_consent_required',
            'message' => 'Agree to camera and activity monitoring before the camera check. Reload this page to see the notice.',
        ], 403);
    }

    private function failedCameraCheckResponse(Request $request, Laboratory $lab, string $error, string $message): JsonResponse
    {
        $failure = LabAttemptController::recordFailedCameraCheck($request, $lab->id);

        if ($failure['blocked']) {
            $this->reportCameraBlock($request, $lab, $error);

            return $this->cameraBlockedResponse(LabAttemptController::CAMERA_BLOCK_MINUTES);
        }

        return response()->json([
            'status' => 'error',
            'verified' => false,
            'error' => $error,
            'message' => $message,
            'attempts_used' => $failure['attempts_used'],
        ], 422);
    }

    private function cameraBlockedResponse(int $minutes): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'verified' => false,
            'error' => 'camera_check_blocked',
            'message' => "Too many failed camera checks. Contact your instructor. You can try again in {$minutes} ".Str::plural('minute', $minutes).'.',
            'attempts_used' => LabAttemptController::CAMERA_MAX_ATTEMPTS,
        ], 423);
    }

    /**
     * Tell the instructor a student was locked out. A flag needs an attempt to sit on, and a
     * student who never got past the check has none, so they get a notification instead.
     */
    private function reportCameraBlock(Request $request, Laboratory $lab, string $error): void
    {
        $student = $request->user();
        $attempts = LabAttemptController::CAMERA_MAX_ATTEMPTS;

        $session = $student ? $lab->openAttemptOf($student) : null;
        if ($session) {
            [$type, $reason] = match ($error) {
                'multiple_faces' => ['multiple_faces', 'Multiple faces detected.'],
                'invalid_camera_frame' => ['camera_check_invalid', 'The picture sent was not one the lab page takes from a camera.'],
                'reused_camera_frame' => ['camera_check_invalid', 'The picture sent was one already used for an earlier check.'],
                'face_mismatch' => ['face_mismatch', 'The face did not match the face enrolled on this account.'],
                'face_scan_failed', 'face_scan_invalid' => ['face_scan_failed', 'The face scan did not show a live face turning and blinking.'],
                default => ['no_face', 'No face detected.'],
            };
            $this->recordCameraAnomaly($session, ['image_base64' => $request->input('image_base64')], [
                'type' => $type,
                'severity' => 'high',
                'description' => "Pre-lab camera presence verification failed after {$attempts} attempts: {$reason}",
            ], ['pre_lab' => true]);

            return;
        }

        try {
            $lab->loadMissing('module.schoolClass.instructor');
            $lab->module?->schoolClass?->instructor?->notify(new CameraFlagNotification(
                "Camera check failed: {$lab->title}",
                ($student->name ?? 'A student')." failed the camera check {$attempts} times in '{$lab->title}' and can't start the lab for ".LabAttemptController::CAMERA_BLOCK_MINUTES.' minutes.',
                route('classes.telemetry', ['class_id' => $lab->module->class_id, 'lab' => $lab->id])
            ));
        } catch (\Throwable $e) {
            Log::warning('Camera block notification failed: '.$e->getMessage());
        }
    }

    /**
     * Why a passing check's picture is refused, as `error` and `message`, or null to accept it:
     * a picture the lab page can't have taken (see CameraCheckFrame), or one that already passed
     * an earlier check of the student's.
     *
     * @return array{error: string, message: string}|null
     */
    private function cameraFrameRefusal(CameraCheckFrame $frame, ?User $student): ?array
    {
        if (! $frame->passes()) {
            return [
                'error' => 'invalid_camera_frame',
                'message' => 'Your camera picture could not be used for the check. Make sure nothing covers the camera and your face is lit, then retry.',
            ];
        }

        if (LabAttemptController::cameraFrameUsedBefore($student, $frame)) {
            return [
                'error' => 'reused_camera_frame',
                'message' => 'This camera picture was already used for an earlier check. Retry to take a new one.',
            ];
        }

        return null;
    }

    /**
     * Faces are counted in the browser, so the count is only a claim. A check must at least
     * come with the real camera frame it was made on.
     */
    private function unreadableCameraFrameResponse(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'verified' => false,
            'error' => 'unreadable_camera_frame',
            'message' => 'Your camera image could not be read. Please try again.',
        ], 422);
    }
}
