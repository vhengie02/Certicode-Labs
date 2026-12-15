<?php

namespace App\Models;

use App\Notifications\ClassActivityNotification;
use App\Services\CodeSimilarityService;
use App\Services\LabTeams;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Laboratory extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'description',
        'github_repo_template',
        'tasks_definition',
        'reference_solution',
        'rubric',
        'test_cases',
        'time_limit',
        'is_group_lab',
        'team_size',
        'team_formation',
        'module_id',
        'views_count',
        'starter_files',
        'availability_mode',
        'live_duration_minutes',
        'live_status',
        'live_started_at',
        'live_elapsed_seconds',
        'max_attempts',
        'due_at',
        'anomaly_mode',
    ];

    /** After a student's third anomaly warning the instructor is alerted and decides. */
    public const ANOMALY_MODE_MANUAL = 'manual';

    /** After a student's third anomaly warning the attempt is stopped and submitted. */
    public const ANOMALY_MODE_AUTOMATIC = 'automatic';

    /**
     * After a student's third anomaly warning the attempt is paused: it takes no grading and its
     * time limit stands still until the instructor resumes or stops it.
     */
    public const ANOMALY_MODE_PAUSE = 'pause';

    public const ANOMALY_MODES = [self::ANOMALY_MODE_MANUAL, self::ANOMALY_MODE_AUTOMATIC, self::ANOMALY_MODE_PAUSE];

    protected $casts = [
        'max_attempts' => 'integer',
        'due_at' => 'datetime',
        'tasks_definition' => 'array',
        'test_cases' => 'array',
        'is_group_lab' => 'boolean',
        'team_size' => 'integer',
        'starter_files' => 'array',
        'live_duration_minutes' => 'integer',
        'live_started_at' => 'datetime',
        'live_elapsed_seconds' => 'integer',
    ];

    /** The grading key. Never serialized, so a lab sent as JSON can't hand it to a student. */
    protected $hidden = [
        'reference_solution',
        'rubric',
        'test_cases',
    ];

    /**
     * Get normalized starter files with backward-compatibility fallback. The fallback is a
     * neutral stub, never the reference solution: that is the grading key.
     */
    public function getStarterFilesList(): array
    {
        if (! empty($this->starter_files) && is_array($this->starter_files) && count($this->starter_files) > 0) {
            return $this->starter_files;
        }

        $defaultContent = "// CertiCode Labs - Starter Code\npublic class TaskManager {\n    public static void main(String[] args) {\n        System.out.println(\"Hello, CertiCode Labs!\");\n    }\n}\n";

        return [
            [
                'name' => 'TaskManager.java',
                'content' => $defaultContent,
                'is_primary' => true,
                'is_readonly' => false,
            ],
        ];
    }

    /**
     * The task checklist as students may see it: id and text only. Each task's 'command' is a
     * grading check, and showing it tells the student exactly what string to write.
     */
    public function studentTasks(): array
    {
        return collect(is_array($this->tasks_definition) ? $this->tasks_definition : [])
            ->filter(fn ($task) => is_array($task))
            ->map(fn ($task) => ['id' => $task['id'] ?? null, 'task' => $task['task'] ?? ''])
            ->values()
            ->all();
    }

    /** The lab as the student-facing API sends it: no grading key, no task checks. */
    public function studentPayload(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'is_group_lab' => (bool) $this->is_group_lab,
            'availability_mode' => $this->availability_mode ?? 'open',
            'live_status' => $this->live_status ?? 'not_started',
            'live_duration_minutes' => $this->live_duration_minutes ?? $this->time_limit ?? 60,
            'time_limit' => $this->time_limit,
            'tasks_definition' => $this->studentTasks(),
            'starter_files' => $this->getStarterFilesList(),
        ];
    }

    public function isAutomaticAnomalyMode(): bool
    {
        return $this->anomaly_mode === self::ANOMALY_MODE_AUTOMATIC;
    }

    public function isPauseAnomalyMode(): bool
    {
        return $this->anomaly_mode === self::ANOMALY_MODE_PAUSE;
    }

    /**
     * Check if this laboratory is set to Live Lab availability mode.
     */
    public function isLiveLab(): bool
    {
        return ($this->availability_mode ?? 'open') === 'live';
    }

    /**
     * Check if this laboratory is set to Open Lab availability mode.
     */
    public function isOpenLab(): bool
    {
        return ! $this->isLiveLab();
    }

    /**
     * Check if live lab is active with countdown running.
     */
    public function isLiveActive(): bool
    {
        return $this->isLiveLab() && $this->live_status === 'active' && $this->getRemainingLiveSeconds() > 0;
    }

    /**
     * Check if live lab has not yet been opened by instructor.
     */
    public function isLiveNotStarted(): bool
    {
        return $this->isLiveLab() && ($this->live_status === 'not_started' || empty($this->live_status));
    }

    /**
     * Check if live lab is closed or expired.
     */
    public function isLiveClosed(): bool
    {
        if (! $this->isLiveLab()) {
            return false;
        }

        return $this->live_status === 'closed' || ($this->live_status === 'active' && $this->getRemainingLiveSeconds() <= 0);
    }

    /**
     * The badge on a student's syllabus row as ['label', 'class'], or null for none. A due date
     * is only a label: late work is still accepted.
     */
    public function studentStatus(bool $isDone = false): ?array
    {
        if ($this->isLiveLab()) {
            return match (true) {
                $this->isLiveActive() => ['label' => 'Ongoing', 'class' => 'ui-badge-brand'],
                $this->isLiveNotStarted() => ['label' => 'Locked', 'class' => ''],
                default => ['label' => 'Live lab', 'class' => ''],
            };
        }

        if ($isDone || ! $this->due_at) {
            return null;
        }

        $gap = $this->due_at->diffForHumans(now(), CarbonInterface::DIFF_ABSOLUTE, false, 1);

        return $this->due_at->isFuture()
            ? ['label' => "Due in {$gap}", 'class' => 'ui-badge-warn']
            : ['label' => "Late by {$gap}", 'class' => 'ui-badge-danger'];
    }

    /**
     * Get the total duration window in seconds for the live lab.
     */
    public function getLiveTotalDurationSeconds(): int
    {
        $minutes = $this->live_duration_minutes ?: $this->time_limit ?: 60;

        return (int) ($minutes * 60);
    }

    /**
     * Get the total elapsed seconds across all runs for this live lab window.
     */
    public function getLiveElapsedSeconds(): int
    {
        if (! $this->isLiveLab()) {
            return 0;
        }

        if ($this->isLiveNotStarted()) {
            return 0;
        }

        $baseElapsed = (int) ($this->live_elapsed_seconds ?? 0);

        if ($this->live_status === 'active' && $this->live_started_at) {
            $currentRun = (int) $this->live_started_at->diffInSeconds(now(), true);

            return min($this->getLiveTotalDurationSeconds(), $baseElapsed + $currentRun);
        }

        return min($this->getLiveTotalDurationSeconds(), $baseElapsed);
    }

    /**
     * Get the remaining seconds of the shared live lab countdown.
     */
    public function getRemainingLiveSeconds(): int
    {
        if (! $this->isLiveLab()) {
            return ($this->time_limit ?? 0) * 60;
        }

        if ($this->isLiveNotStarted()) {
            return $this->getLiveTotalDurationSeconds();
        }

        $totalDuration = $this->getLiveTotalDurationSeconds();
        $elapsed = $this->getLiveElapsedSeconds();

        return max(0, $totalDuration - $elapsed);
    }

    /**
     * Manually open the live lab and start the shared countdown.
     */
    public function openLive(?int $durationMinutes = null): bool
    {
        if ($durationMinutes && $durationMinutes > 0) {
            $this->live_duration_minutes = $durationMinutes;
        } elseif (! $this->live_duration_minutes) {
            $this->live_duration_minutes = $this->time_limit ?: 60;
        }

        $this->live_status = 'active';
        $this->live_started_at = now();
        $this->live_elapsed_seconds = 0;
        $this->save();

        return true;
    }

    /**
     * Close/End the live lab session, auto-submitting in-progress sessions.
     *
     * @return int How many in-progress sessions were submitted
     */
    public function closeLive(): int
    {
        $this->live_elapsed_seconds = $this->getLiveElapsedSeconds();
        $this->live_status = 'closed';
        $this->live_started_at = null;
        $this->save();

        // Auto-close and assess all in-progress student sessions for this lab (Feature 7A sequence)
        // Users eager-loaded and the lab set directly, so the session's save hook (progress
        // cache, competency scores) doesn't look either up again per student
        $inProgressSessions = $this->labSessions()->where('status', 'in_progress')->with('user')->get();
        foreach ($inProgressSessions as $session) {
            $session->setRelation('laboratory', $this);

            $session->update([
                'status' => 'completed',
                'ended_at' => $session->ended_at ?: now(),
                'closed_at' => now(),
                'performance_score' => $session->performance_score > 0 ? $session->performance_score : $session->taskShareScore(),
            ]);

            // Purge ephemeral chat
            LabSessionChat::where('lab_session_id', $session->id)->delete();
        }

        // Those attempts are submissions now: compare them once for the monitoring page
        if ($inProgressSessions->isNotEmpty()) {
            app(CodeSimilarityService::class)->refreshLabReportQuietly($this->id);
        }

        return $inProgressSessions->count();
    }

    /**
     * Send the class instructor a notification that opens this lab's monitoring page unless
     * another link is given. It is skipped when the instructor caused the event. A failed send
     * never breaks the caller.
     */
    public function notifyInstructor(string $title, string $message, ?string $url = null): void
    {
        try {
            $instructor = $this->module?->schoolClass?->instructor;
            if (! $instructor || $instructor->is(auth()->user())) {
                return;
            }

            $instructor->notify(new ClassActivityNotification(
                $title,
                $message,
                $url ?? route('classes.telemetry', ['class_id' => $this->module->class_id, 'lab' => $this->id]),
                'lab'
            ));
        } catch (\Throwable $e) {
            Log::warning('Instructor lab notification failed: '.$e->getMessage());
        }
    }

    /**
     * Reopen a closed live lab.
     * Note: Does NOT grant a fresh duration. Only leftover remaining seconds carry forward.
     */
    public function reopenLive(?int $extendMinutes = null): bool
    {
        $remaining = $this->getRemainingLiveSeconds();

        if ($remaining <= 0) {
            if ($extendMinutes && $extendMinutes > 0) {
                $this->live_duration_minutes = ($this->live_duration_minutes ?? 60) + $extendMinutes;
            } else {
                return false; // Time fully exhausted, cannot reopen without extension
            }
        }

        $this->live_status = 'active';
        $this->live_started_at = now();
        $this->save();

        return true;
    }

    /**
     * Automatically close the live lab if its countdown has reached zero.
     */
    public function checkAndAutoCloseLive(): bool
    {
        if ($this->isLiveLab() && $this->live_status === 'active' && $this->getRemainingLiveSeconds() <= 0) {
            $submitted = $this->closeLive();

            // The timer did this, so unlike ending a lab by hand, nobody may be watching
            if ($submitted > 0) {
                $attempts = $submitted === 1 ? '1 open attempt was' : "{$submitted} open attempts were";
                $this->notifyInstructor(
                    "Live lab ended: {$this->title}",
                    "Time ran out on '{$this->title}', so {$attempts} submitted. Open monitoring to review them.",
                );
            }

            return true;
        }

        return false;
    }

    /**
     * Get the module this laboratory belongs to.
     */
    /**
     * Competencies this lab assesses (managed by admins, chosen per lab by instructors).
     */
    public function competencies()
    {
        return $this->belongsToMany(Competency::class, 'laboratory_competency');
    }

    public function module()
    {
        return $this->belongsTo(Module::class, 'module_id');
    }

    /**
     * Get unique views for this laboratory.
     */
    public function views()
    {
        return $this->hasMany(LaboratoryView::class);
    }

    /**
     * Count a student's first view of this lab. Staff views and repeat views aren't counted.
     */
    public function recordViewBy(?User $user): void
    {
        if (! $user || $user->role !== 'student') {
            return;
        }

        $view = LaboratoryView::firstOrCreate(['laboratory_id' => $this->id, 'user_id' => $user->id]);
        if ($view->wasRecentlyCreated) {
            $this->increment('views_count');
        }
    }

    /**
     * Get the lab sessions associated with this laboratory.
     */
    public function labSessions()
    {
        return $this->hasMany(LabSession::class, 'lab_id');
    }

    /**
     * Sessions a student may start on this lab; null means unlimited. Stored as 0 for unlimited,
     * and a lab saved before the column existed allows one.
     */
    public function attemptLimit(): ?int
    {
        $limit = $this->max_attempts ?? 1;

        return $limit > 0 ? $limit : null;
    }

    /**
     * Every session the student has started counts, whether it was finished, timed out or
     * left: otherwise abandoning a lab would be a free retake.
     */
    public function attemptsUsedBy(User $user): int
    {
        return $this->labSessions()->where('user_id', $user->id)->count();
    }

    /** Remaining new sessions for the student, or null when unlimited. */
    public function attemptsLeftFor(User $user): ?int
    {
        $limit = $this->attemptLimit();

        return $limit === null ? null : max(0, $limit - $this->attemptsUsedBy($user));
    }

    /**
     * Whether the user may start a fresh session (resuming an unfinished one is always allowed).
     * Only students are limited; instructors and admins can try their own labs freely.
     */
    public function canStartNewAttempt(User $user): bool
    {
        return $user->role !== 'student' || $this->attemptsLeftFor($user) !== 0;
    }

    /**
     * The user's open attempt on this lab, or a new one if they may start one; null when they
     * have used all their attempts. An open attempt past its time limit and the grace period
     * is abandoned first, unless a submit is still grading it (LabSession::isPastTimeLimit).
     * The database allows one open attempt per user and lab (a partial unique index), so two
     * starts at once (a double click, the page and the extension together) both end up with
     * the same attempt instead of two.
     */
    public function findOrStartAttemptFor(User $user): ?LabSession
    {
        $session = $this->openAttemptOf($user);
        $team = $this->teamOf($user);

        // Only this student's own attempt is closed here. On a team its clock is the team's
        // (LabSession::clockStartedAt); teammates' attempts are left to the time-out sweep.
        if ($session) {
            $session->setRelation('laboratory', $this);
            if ($session->isPastTimeLimit() && $session->abandonUnlessGrading()) {
                $session = null;
            }
        }

        // Whoever opens the lab first leads a team that has no leader yet
        if ($team) {
            app(LabTeams::class)->ensureLeader($team, $user);
        }

        if ($session) {
            return $session;
        }
        if (! $this->canStartNewAttempt($user)) {
            return null;
        }

        $create = fn () => LabSession::create([
            'lab_id' => $this->id,
            'user_id' => $user->id,
            'group_id' => $team?->id,
            // Join the team's attempt if one is under way, else begin a new one
            'team_started_at' => $team ? ($this->openTeamAttemptStart($team) ?? now()->startOfSecond()) : null,
            'status' => 'in_progress',
            'started_at' => now(),
            'performance_score' => 0.0,
        ]);

        try {
            // A savepoint when already inside a transaction, so a lost race doesn't abort it.
            // With the lab row locked on a team, two teammates opening the lab at once join
            // one attempt instead of each beginning their own.
            $session = $team ? app(LabTeams::class)->locked($this, $create) : DB::transaction($create);
        } catch (UniqueConstraintViolationException $e) {
            // Another request opened it a moment ago
            return $this->openAttemptOf($user);
        }

        if ($team) {
            app(LabTeams::class)->notice($team, "{$user->name} joined the lab.", $user);
        }

        return $session;
    }

    /**
     * When the team attempt now under way on this lab began, or null if the team has none: a
     * teammate opening the lab then begins a new one. An attempt whose time has run out is
     * over, and so is not joined. A teammate's reopened earlier attempt doesn't count either:
     * the latest start among the open sessions is the attempt the team is working on.
     */
    public function openTeamAttemptStart(Group $team): ?CarbonInterface
    {
        $start = $this->labSessions()
            ->where('group_id', $team->id)
            ->where('status', 'in_progress')
            ->whereNotNull('team_started_at')
            ->latest('team_started_at')
            ->first()
            ?->team_started_at;

        $timed = $this->time_limit > 0 && ! $this->isLiveLab();
        if (! $start || ($timed && $start->diffInSeconds(now(), true) >= $this->time_limit * 60)) {
            return null;
        }

        return $start;
    }

    public function openAttemptOf(User $user): ?LabSession
    {
        return $this->labSessions()
            ->where('user_id', $user->id)
            ->where('status', 'in_progress')
            ->latest()
            ->latest('id')
            ->first();
    }

    /**
     * Get the groups created for this laboratory.
     */
    public function groups()
    {
        return $this->hasMany(Group::class, 'lab_id');
    }

    /**
     * The team this student is in, on a group lab. Null on solo labs and for students who
     * have no team yet: they work alone.
     */
    public function teamOf(User $user): ?Group
    {
        if (! $this->is_group_lab) {
            return null;
        }

        return $this->groups()->whereHas('members', fn ($q) => $q->where('users.id', $user->id))->first();
    }

    /** Whether students form this lab's teams themselves. */
    public function studentsPickTeams(): bool
    {
        return $this->is_group_lab && $this->team_formation === 'students';
    }
}
