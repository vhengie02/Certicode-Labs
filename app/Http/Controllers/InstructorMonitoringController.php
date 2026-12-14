<?php

namespace App\Http\Controllers;

use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Services\AnomalyWarnings;
use App\Services\CodeSimilarityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class InstructorMonitoringController extends Controller
{
    use Concerns\AuthorizesClassAccess;

    /**
     * Lab monitoring now lives on the class monitoring page; keep old links working.
     */
    public function show(Request $request, int $labId)
    {
        $this->authorizeInstructor();

        $laboratory = Laboratory::with('module:id,class_id')->findOrFail($labId);
        abort_unless($laboratory->module?->class_id, 404);
        $this->authorizeClassManager($laboratory->module->class_id);

        return redirect()->route('classes.telemetry', array_filter([
            'class_id' => $laboratory->module->class_id,
            'lab' => $laboratory->id,
            'sort' => $request->query('sort'),
        ]));
    }

    /**
     * Everything the live lab panel shows: roster, KPIs and the cohort similarity analysis.
     * Used by the class monitoring page when a lab is selected.
     */
    public function labPanelData(Request $request, Laboratory $laboratory): array
    {
        $laboratory->checkAndAutoCloseLive();
        LabSession::autoExpireStaleSessions($laboratory->id);
        $schoolClass = $laboratory->module ? $laboratory->module->schoolClass : null;

        $sortBy = $laboratory->is_group_lab ? $request->query('sort', 'name') : 'name'; // 'name' or 'group'

        $sessions = LabSession::with(['user', 'group', 'anomalies' => fn ($q) => $q->withoutSnapshotData(), 'overriddenByUser'])
            ->where('lab_id', $laboratory->id)
            ->get();

        // Sort collection
        if ($sortBy === 'group') {
            $sessions = $sessions->sortBy(function ($s) {
                return $s->group ? $s->group->name : ($s->user ? $s->user->name : '');
            })->values();
        } else {
            $sessions = $sessions->sortBy(function ($s) {
                if (! $s->user) {
                    return '';
                }
                $parts = explode(' ', trim($s->user->name));

                return end($parts); // sort by last name
            })->values();
        }

        $totalStudents = $sessions->count();
        $activeSessions = $sessions->filter(fn ($s) => $s->status === 'in_progress' && $s->isActivelyConnected())->count();
        $completedSessions = $sessions->where('status', 'completed')->count();
        $totalAnomalies = $sessions->sum(fn ($s) => $s->anomalies->count());
        $avgWpm = $sessions->count() > 0 ? round($sessions->avg('wpm')) : 0;

        // Stored at each submit; comparing every pair on each page view was O(n²) per load
        $similarityService = app(CodeSimilarityService::class);
        $plagiarismAnalysis = $similarityService->labReport($laboratory->id);

        $outdatedExtensions = $this->outdatedExtensions($sessions);
        $extensionMinVersion = (string) config('services.vscode_extension.min_version', '0.0.0');
        $teams = $this->teamsOverview($laboratory, $sessions);
        $attemptNumbers = self::attemptNumbers($sessions);

        return compact(
            'teams',
            'attemptNumbers',
            'laboratory',
            'schoolClass',
            'sessions',
            'sortBy',
            'totalStudents',
            'activeSessions',
            'completedSessions',
            'totalAnomalies',
            'avgWpm',
            'plagiarismAnalysis',
            'outdatedExtensions',
            'extensionMinVersion'
        );
    }

    /**
     * Which of the student's attempts each session is, keyed by session ID. Attempts are
     * counted per student, oldest first, as the attempt limit and the student's own pages
     * count them. Expects every session of the lab, not a filtered subset.
     *
     * @return array<int, array{number: int, of: int}>
     */
    public static function attemptNumbers($sessions): array
    {
        $numbers = [];
        foreach ($sessions->groupBy('user_id') as $own) {
            foreach ($own->sortBy('id')->values() as $index => $session) {
                $numbers[$session->id] = ['number' => $index + 1, 'of' => $own->count()];
            }
        }

        return $numbers;
    }

    /**
     * A group lab's teams: who leads each, and which members never opened the lab. Those
     * members have no attempt, so they would otherwise not show on the roster at all.
     *
     * @return array<int, array{id: int, name: string, leader_id: ?int, leader_name: ?string, absent: array<int, array{id: int, name: string}>}>
     */
    protected function teamsOverview(Laboratory $laboratory, $sessions): array
    {
        if (! $laboratory->is_group_lab) {
            return [];
        }

        $tookPart = $sessions->pluck('user_id')->filter()->unique();

        return $laboratory->groups()->with(['leader:id,name', 'members:id,name'])->orderBy('name')->get()
            ->map(fn ($team) => [
                'id' => $team->id,
                'name' => $team->name,
                'leader_id' => $team->leader_id,
                'leader_name' => $team->leader?->name,
                'absent' => $team->members->whereNotIn('id', $tookPart)->sortBy('name')
                    ->map(fn ($member) => ['id' => $member->id, 'name' => $member->name])->values()->all(),
            ])->all();
    }

    /**
     * In-progress sessions whose VS Code extension last pinged from a build below the minimum
     * version, keyed by session ID. The value is that build, or '' for builds too old to
     * report one. Sessions with no versioned ping yet aren't listed.
     *
     * @return array<int, string>
     */
    protected function outdatedExtensions($sessions): array
    {
        $sessionIds = $sessions->where('status', 'in_progress')->pluck('id');
        if ($sessionIds->isEmpty()) {
            return [];
        }

        $minVersion = (string) config('services.vscode_extension.min_version', '0.0.0');
        $latestPingIds = TelemetryLog::whereIn('lab_session_id', $sessionIds)
            ->where('event_type', 'vscode_ping')
            ->groupBy('lab_session_id')
            ->selectRaw('MAX(id) as id')
            ->pluck('id');

        return TelemetryLog::whereIn('id', $latestPingIds)
            ->get(['id', 'lab_session_id', 'payload'])
            // Pings logged before versions were recorded say nothing about the build
            ->filter(fn ($ping) => is_array($ping->payload) && array_key_exists('extension_version', $ping->payload))
            ->mapWithKeys(fn ($ping) => [$ping->lab_session_id => (string) $ping->payload['extension_version']])
            ->filter(fn ($version) => $version === '' || version_compare($version, $minVersion, '<'))
            ->all();
    }

    /**
     * Run on-demand cohort plagiarism and code similarity analysis.
     */
    public function checkPlagiarism(Request $request, int $labId)
    {
        $this->authorizeInstructor();

        $laboratory = Laboratory::findOrFail($labId);
        $this->authorizeLabManager($laboratory);
        $threshold = (float) $request->query('threshold', 75.0);

        // "Compare again": the default comparison also replaces the stored one
        $similarityService = app(CodeSimilarityService::class);
        $results = $threshold === 75.0
            ? $similarityService->refreshLabReport($laboratory->id)
            : $similarityService->analyzeLabCohort($laboratory->id, $threshold, 50.0);

        return response()->json([
            'status' => 'success',
            'analysis' => $results,
        ]);
    }

    /**
     * One attempt's full code, for the compare view. It is fetched on demand because the stored
     * similarity report keeps only a short preview of each student's code.
     */
    public function sessionFiles(int $id)
    {
        $this->authorizeInstructor();

        $session = LabSession::findOrFail($id);
        $this->authorizeSessionManager($session);

        return response()->json(['files' => $session->submittedFileList()]);
    }

    /**
     * Download one of an attempt's files, or all of them as a zip when no file is given.
     */
    public function downloadSessionFiles(int $id, ?int $file = null)
    {
        $this->authorizeInstructor();

        $session = LabSession::with(['user', 'group', 'laboratory'])->findOrFail($id);
        $this->authorizeSessionManager($session);

        $files = $session->submittedFileList();
        abort_if($files === [], 404);

        if ($file !== null) {
            abort_unless(isset($files[$file]), 404);
            $content = $files[$file]['content'];

            return response()->streamDownload(function () use ($content) {
                echo $content;
            }, basename($this->downloadPath($files[$file]['name'])), [
                'Content-Type' => 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $owner = $session->group?->name ?? $session->user?->name ?? 'student';
        $zipName = Str::slug("{$session->laboratory->title} {$owner}").'-files.zip';
        $tempPath = tempnam(sys_get_temp_dir(), 'certicode_zip_');
        $zip = new \ZipArchive;

        if ($zip->open($tempPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return back()->with('error', 'The files could not be packed into a zip. Try again.');
        }

        $used = [];
        foreach ($files as $entry) {
            $path = $this->downloadPath($entry['name']);
            $copy = $used[strtolower($path)] = ($used[strtolower($path)] ?? 0) + 1;
            // Two files can share a name once cleaned; a zip entry would overwrite the first
            $zip->addFromString($copy > 1 ? preg_replace('/(\.[^.\/]+)?$/', " ({$copy})$1", $path, 1) : $path, $entry['content']);
        }
        $zip->close();

        return response()->download($tempPath, $zipName)->deleteFileAfterSend(true);
    }

    /**
     * A file's relative path, safe to save. The name comes from the student's computer, so a
     * name like ../../run.sh must not unpack outside the folder the instructor chose.
     */
    private function downloadPath(string $name): string
    {
        // Stand-in names from LabSession, for code that came without a file name
        if (in_array($name, ['Submitted code', 'Untitled file'], true)) {
            return Str::slug($name).'.txt';
        }

        $path = collect(explode('/', str_replace('\\', '/', $name)))
            ->map(fn ($part) => rtrim(preg_replace('/[\x00-\x1F\x7F<>:"|?*]/', '_', $part), ' .'))
            ->filter(fn ($part) => $part !== '')
            ->implode('/');

        return $path !== '' ? $path : 'file.txt';
    }

    /**
     * Stream live telemetry JSON data for AJAX polling or dashboard update.
     */
    public function streamData(int $labId)
    {
        $this->authorizeInstructor();

        $laboratory = Laboratory::findOrFail($labId);
        $this->authorizeLabManager($laboratory);
        $laboratory->checkAndAutoCloseLive();
        LabSession::autoExpireStaleSessions($laboratory->id);

        $sharedCountdown = null;
        if ($laboratory->isLiveLab()) {
            $remaining = $laboratory->getRemainingLiveSeconds();
            $sharedCountdown = [
                'remaining_seconds' => $remaining,
                'remaining_formatted' => sprintf('%02d:%02d', floor($remaining / 60), $remaining % 60),
                'live_status' => $laboratory->live_status,
                'is_expired' => $laboratory->isLiveClosed(),
            ];
        }

        $sessions = LabSession::with(['user', 'group', 'anomalies' => fn ($q) => $q->withoutSnapshotData(), 'overriddenByUser'])
            ->where('lab_id', $laboratory->id)
            ->get()
            ->map(function ($s) {
                $tasksCount = is_array($s->completed_tasks) ? count($s->completed_tasks) : 0;
                $duration = 0;
                if ($s->started_at) {
                    $end = $s->ended_at ?: now();
                    $duration = $end->diffInSeconds($s->started_at);
                }

                return [
                    'id' => $s->id,
                    'user_id' => $s->user_id,
                    'user_name' => $s->user->name ?? 'Student',
                    'email' => $s->user->email ?? '',
                    'group_name' => $s->group->name ?? null,
                    'is_team' => (bool) $s->group_id,
                    'status' => $s->status,
                    'connection_state' => $s->getConnectionState(),
                    'is_connected' => $s->isActivelyConnected(),
                    'is_idle' => $s->isIdle(),
                    'is_offline' => $s->isOffline(),
                    'last_ping_human' => $s->last_ping_at ? $s->last_ping_at->diffForHumans() : ($s->started_at ? $s->started_at->diffForHumans() : 'Never'),
                    'wpm' => $s->wpm ?? 0,
                    'keystroke_count' => $s->keystroke_count ?? 0,
                    'focus_lost_count' => $s->focus_lost_count ?? 0,
                    'paste_anomaly_count' => $s->paste_anomaly_count ?? 0,
                    'tasks_completed' => $tasksCount,
                    'elapsed_time' => sprintf('%02d:%02d', floor($duration / 60), $duration % 60),
                    'diff_stats' => $s->diff_stats ?? ['added' => 0, 'deleted' => 0],
                    'code_contributions' => $s->code_contributions ?? [],
                    'performance_score' => $s->performance_score,
                    'instructor_grade_override' => $s->instructor_grade_override,
                    'effective_score' => $s->effective_score,
                    'is_overridden' => $s->isGradeOverridden(),
                    'ai_grade_summary' => $s->ai_grade_summary,
                    'override_reason' => $s->instructor_override_reason,
                    'overridden_at' => $s->instructor_overridden_at ? $s->instructor_overridden_at->diffForHumans() : null,
                    'overridden_by_name' => $s->overriddenByUser->name ?? null,
                    'anomaly_warning_count' => (int) $s->anomaly_warning_count,
                    'needs_anomaly_decision' => $s->needsAnomalyDecision(),
                    'paused' => $s->isPaused(),
                    'anomaly_stopped_at' => $s->anomaly_stopped_at?->toIso8601String(),
                    'anomaly_deduction' => $s->anomaly_deduction,
                    'anomalies' => $s->anomalies->map(function ($a) {
                        return [
                            'id' => $a->id,
                            'type' => $a->type,
                            'severity' => $a->severity,
                            'description' => $a->description,
                            'metadata' => $a->metadata,
                            'snapshot_url' => $a->snapshot_url,
                            'warning_number' => $a->warning_number,
                            'created_at' => $a->created_at ? $a->created_at->diffForHumans() : '',
                        ];
                    }),
                ];
            });

        return response()->json([
            'status' => 'success',
            'availability_mode' => $laboratory->availability_mode ?? 'open',
            'shared_countdown' => $sharedCountdown,
            'active_workspaces_count' => $sessions->where('is_connected', true)->count(),
            'total_students_count' => $sessions->count(),
            'sessions' => $sessions,
            'teams' => $this->teamsOverview($laboratory, $sessions->map(fn ($s) => (object) ['user_id' => $s['user_id']])),
        ]);
    }

    /**
     * Override grade for a student/team lab session.
     */
    public function overrideGrade(Request $request, int $id)
    {
        $this->authorizeInstructor();

        $session = LabSession::with(['user', 'laboratory'])->findOrFail($id);
        $this->authorizeSessionManager($session);

        $request->validate([
            'override_score' => 'required|numeric|min:0|max:100',
            'override_reason' => 'nullable|string|max:1000',
            'apply_to_team' => 'nullable|boolean',
        ]);

        $overrideScore = round((float) $request->input('override_score'), 2);
        $reason = $request->input('override_reason');

        // A team shares its grade: the teammates graded by the same submit get the change
        // too, unless the instructor is singling this student out
        $teammates = $session->group_id && $request->boolean('apply_to_team', true)
            ? LabSession::with(['user', 'laboratory'])
                ->where('group_id', $session->group_id)
                ->where('lab_id', $session->lab_id)
                ->where('status', $session->status)
                // The same team attempt. Attempts from before team_started_at existed are
                // matched by the moment the one submit closed them all.
                ->when(
                    $session->team_started_at,
                    fn ($q) => $q->where('team_started_at', $session->team_started_at),
                    fn ($q) => $q->whereNull('team_started_at')->where('ended_at', $session->ended_at),
                )
                ->whereKeyNot($session->id)
                ->get()
            : collect();

        foreach ($teammates as $teammate) {
            $this->applyOverride($teammate, $overrideScore, $reason);
        }
        $this->applyOverride($session, $overrideScore, $reason);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'status' => 'success',
                'message' => 'Grade successfully overridden.',
                'team_sessions_changed' => $teammates->count() + 1,
                'session' => [
                    'id' => $session->id,
                    'performance_score' => $session->performance_score,
                    'instructor_grade_override' => $session->instructor_grade_override,
                    'effective_score' => $session->effective_score,
                    'is_overridden' => $session->isGradeOverridden(),
                    'override_reason' => $session->instructor_override_reason,
                    'overridden_at' => $session->instructor_overridden_at ? $session->instructor_overridden_at->diffForHumans() : null,
                    'overridden_by_name' => Auth::user()->name ?? 'Instructor',
                ],
            ]);
        }

        return back()->with('success', 'Grade successfully overridden.');
    }

    /**
     * Save the instructor's grade on one attempt, record it and tell that student.
     */
    private function applyOverride(LabSession $session, float $overrideScore, ?string $reason): void
    {
        $previousScore = $session->effective_score;

        $session->update([
            'instructor_grade_override' => $overrideScore,
            'instructor_override_reason' => $reason,
            'instructor_overridden_at' => now(),
            'overridden_by' => Auth::id(),
        ]);

        // Competency scores pick up the override through LabSession's save hook

        TelemetryLog::create([
            'lab_session_id' => $session->id,
            'event_type' => 'instructor_grade_override',
            'payload' => [
                'instructor_id' => Auth::id(),
                'instructor_name' => Auth::user()->name ?? 'Instructor',
                'original_score' => $session->performance_score,
                // The grade the student had just before this change, for their results page
                'previous_score' => $previousScore,
                'override_score' => $overrideScore,
                'reason' => $reason,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);

        // Opens the attempt's results page, which shows the new grade and the full reason. Saving
        // the same score confirms it (a provisional grade, say) rather than changing it.
        $labTitle = $session->laboratory->title ?? 'your lab';
        $instructorName = Auth::user()->name ?? 'Your instructor';
        $outcome = round($previousScore, 2) === $overrideScore
            ? "confirmed your score of {$overrideScore}%."
            : 'changed your score from '.rtrim(rtrim(number_format($previousScore, 2), '0'), '.')."% to {$overrideScore}%.";
        $session->notifyStudents(
            "Lab reviewed: {$labTitle}",
            "{$instructorName} reviewed your work on '{$labTitle}' and {$outcome}"
                .($reason ? " Reason: {$reason}" : ''),
            type: 'grade',
            // Each teammate is told about their own attempt
            wholeTeam: false,
        );
    }

    /**
     * Stop a student's attempt after their anomaly warnings (manual mode) and submit it as it
     * stands, as End does. Only this student's attempt: teammates keep working.
     */
    public function stopForAnomalies(Request $request, int $id)
    {
        $this->authorizeInstructor();

        $session = LabSession::with(['user', 'laboratory'])->findOrFail($id);
        $this->authorizeSessionManager($session);

        if ($session->status !== 'in_progress') {
            return $this->anomalyActionResponse($request, false, 'This attempt has already ended.', $session, 409);
        }
        if (! $session->stopForAnomalies(Auth::id())) {
            return $this->anomalyActionResponse($request, false, 'A submit is being graded for this attempt. Its grade lands instead.', $session, 409);
        }

        $this->logAnomalyAction($session, 'anomaly_stop');

        $labTitle = $session->laboratory->title ?? 'your lab';
        $session->notifyStudents(
            "Lab stopped: {$labTitle}",
            "Your instructor stopped your attempt at '{$labTitle}' after your anomaly warnings. It was submitted as it stood.",
            wholeTeam: false,
        );

        return $this->anomalyActionResponse($request, true, 'Attempt stopped and submitted.', $session);
    }

    /**
     * Pause a student's attempt after their anomaly warnings (manual mode): it takes no grading
     * and its time limit stands still until the instructor resumes or stops it. Only this
     * student's attempt: teammates keep working.
     */
    public function pauseForAnomalies(Request $request, int $id)
    {
        $this->authorizeInstructor();

        $session = LabSession::with(['user', 'laboratory'])->findOrFail($id);
        $this->authorizeSessionManager($session);

        if ($session->status !== 'in_progress') {
            return $this->anomalyActionResponse($request, false, 'This attempt has already ended.', $session, 409);
        }
        if ($session->anomaly_limit_reached_at === null) {
            return $this->anomalyActionResponse($request, false, 'An attempt can be paused once the student has '.AnomalyWarnings::MAX_WARNINGS.' anomaly warnings.', $session, 409);
        }
        if (! $session->pauseForAnomalies(Auth::id())) {
            return $this->anomalyActionResponse($request, false, 'This attempt is paused already.', $session, 409);
        }

        $this->logAnomalyAction($session, 'anomaly_pause');

        $labTitle = $session->laboratory->title ?? 'your lab';
        $session->notifyStudents(
            "Lab paused: {$labTitle}",
            "Your instructor paused your attempt at '{$labTitle}' after your anomaly warnings. Your time stands still until they resume or stop it.",
            wholeTeam: false,
        );

        return $this->anomalyActionResponse($request, true, 'Attempt paused. Its time stands still until you resume or stop it.', $session);
    }

    /**
     * Resume a paused attempt. Its time limit carries on from where it stood, and the student's
     * anomaly warnings start over.
     */
    public function resumeFromPause(Request $request, int $id)
    {
        $this->authorizeInstructor();

        $session = LabSession::with(['user', 'laboratory'])->findOrFail($id);
        $this->authorizeSessionManager($session);

        if (! $session->resumeFromPause()) {
            return $this->anomalyActionResponse($request, false, 'This attempt is not paused.', $session, 409);
        }

        $this->logAnomalyAction($session, 'anomaly_resume');

        $labTitle = $session->laboratory->title ?? 'your lab';
        $session->notifyStudents(
            "Lab resumed: {$labTitle}",
            "Your instructor resumed your attempt at '{$labTitle}'. Your time carries on from where it stopped, and your anomaly warnings start over.",
            wholeTeam: false,
        );

        return $this->anomalyActionResponse($request, true, 'Attempt resumed. The student\'s warnings start over.', $session);
    }

    /** Record an instructor's anomaly action on the attempt's timeline. */
    private function logAnomalyAction(LabSession $session, string $event): void
    {
        TelemetryLog::create([
            'lab_session_id' => $session->id,
            'event_type' => $event,
            'payload' => [
                'instructor_id' => Auth::id(),
                'instructor_name' => Auth::user()->name ?? 'Instructor',
                'warning_count' => $session->anomaly_warning_count,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);
    }

    /**
     * Deduct points from a student's grade after their anomaly warnings (manual mode). The
     * deduction is taken off the AI grade or the instructor's override, whichever counts, and
     * is kept apart from both. Zero points removes it. Only this student, never the team.
     */
    public function deductForAnomalies(Request $request, int $id)
    {
        $this->authorizeInstructor();

        $session = LabSession::with(['user', 'laboratory'])->findOrFail($id);
        $this->authorizeSessionManager($session);

        if ($session->anomaly_limit_reached_at === null && $session->anomaly_deduction === null) {
            return $this->anomalyActionResponse($request, false, 'Points can be deducted once the student has '.AnomalyWarnings::MAX_WARNINGS.' anomaly warnings.', $session, 409);
        }

        $validated = $request->validate([
            'points' => 'required|numeric|min:0|max:100',
            'reason' => 'nullable|string|max:1000',
        ]);
        $points = round((float) $validated['points'], 2);
        $reason = $validated['reason'] ?? null;
        $previous = $session->anomaly_deduction;

        $session->update($points > 0 ? [
            'anomaly_deduction' => $points,
            'anomaly_deduction_reason' => $reason,
            'anomaly_deducted_at' => now(),
            'anomaly_deducted_by' => Auth::id(),
        ] : [
            'anomaly_deduction' => null,
            'anomaly_deduction_reason' => null,
            'anomaly_deducted_at' => null,
            'anomaly_deducted_by' => null,
        ]);

        TelemetryLog::create([
            'lab_session_id' => $session->id,
            'event_type' => 'anomaly_deduction',
            'payload' => [
                'instructor_id' => Auth::id(),
                'instructor_name' => Auth::user()->name ?? 'Instructor',
                'previous_points' => $previous,
                'points' => $points,
                'reason' => $reason,
                'timestamp' => now()->toIso8601String(),
            ],
        ]);

        $labTitle = $session->laboratory->title ?? 'your lab';
        $session->notifyStudents(
            "Points deducted: {$labTitle}",
            $points > 0
                ? 'Your instructor deducted '.self::formatPoints($points)." points from your grade on '{$labTitle}' for anomaly warnings.".($reason ? " Reason: {$reason}" : '')
                : "Your instructor removed the anomaly deduction from your grade on '{$labTitle}'.",
            type: 'grade',
            wholeTeam: false,
        );

        return $this->anomalyActionResponse($request, true, $points > 0 ? 'Points deducted.' : 'Deduction removed.', $session);
    }

    private static function formatPoints(float $points): string
    {
        return rtrim(rtrim(number_format($points, 2), '0'), '.');
    }

    private function anomalyActionResponse(Request $request, bool $ok, string $message, LabSession $session, int $status = 200)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'status' => $ok ? 'success' : 'error',
                'message' => $message,
                'session' => [
                    'id' => $session->id,
                    'status' => $session->status,
                    'anomaly_warning_count' => $session->anomaly_warning_count,
                    'anomaly_stopped_at' => $session->anomaly_stopped_at?->toIso8601String(),
                    'paused' => $session->isPaused(),
                    'anomaly_deduction' => $session->anomaly_deduction,
                    'anomaly_deduction_reason' => $session->anomaly_deduction_reason,
                    'performance_score' => $session->performance_score,
                    'effective_score' => $session->effective_score,
                ],
            ], $status);
        }

        return back()->with($ok ? 'success' : 'error', $message);
    }

    /**
     * Authorize instructor or admin.
     */
    protected function authorizeInstructor()
    {
        $user = Auth::user();
        if (! $user instanceof User) {
            abort(403, 'Unauthorized action.');
        }
        $role = $user->role;
        if ($role !== 'admin' && $role !== 'instructor') {
            abort(403, 'Unauthorized action.');
        }
    }
}
