<?php

namespace App\Models;

use App\Events\AnomalyDetected;
use App\Notifications\ClassActivityNotification;
use App\Services\TypingEffortCheck;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LabSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'lab_id',
        'user_id',
        'group_id',
        'team_started_at',
        'github_repo_url',
        'started_at',
        'ended_at',
        'status',
        'performance_score',
        'completed_tasks',
        'diff_stats',
        'code_contributions',
        'wpm',
        'keystroke_count',
        'focus_lost_count',
        'paste_anomaly_count',
        'submitted_code',
        'submitted_files',
        'ai_grade_summary',
        'instructor_grade_override',
        'instructor_override_reason',
        'instructor_overridden_at',
        'overridden_by',
        'closed_at',
        'last_ping_at',
        'anomaly_warning_count',
        'anomaly_limit_reached_at',
        'anomaly_stopped_at',
        'anomaly_stopped_by',
        'anomaly_deduction',
        'anomaly_deduction_reason',
        'anomaly_deducted_at',
        'anomaly_deducted_by',
        'paused_at',
        'paused_by',
        'paused_seconds',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'team_started_at' => 'datetime',
        'ended_at' => 'datetime',
        'closed_at' => 'datetime',
        'last_ping_at' => 'datetime',
        'extension_token' => 'encrypted',
        'instructor_overridden_at' => 'datetime',
        'performance_score' => 'float',
        'instructor_grade_override' => 'float',
        'completed_tasks' => 'array',
        'submitted_files' => 'array',
        'ai_grade_summary' => 'array',
        'diff_stats' => 'array',
        'code_contributions' => 'array',
        'wpm' => 'integer',
        'keystroke_count' => 'integer',
        'focus_lost_count' => 'integer',
        'paste_anomaly_count' => 'integer',
        'anomaly_warning_count' => 'integer',
        'anomaly_limit_reached_at' => 'datetime',
        'anomaly_stopped_at' => 'datetime',
        'anomaly_deduction' => 'float',
        'anomaly_deducted_at' => 'datetime',
        'paused_at' => 'datetime',
        'paused_seconds' => 'integer',
    ];

    protected $hidden = [
        'extension_token',
    ];

    /**
     * Return this session's VS Code extension token, generating it on first use.
     * The token travels in the vscode:// deep link and authorizes /api/v1 calls for this session only.
     */
    public function issueExtensionToken(): string
    {
        $token = $this->currentExtensionToken();
        if (! $token) {
            $token = Str::random(48);
            // Written with a query rather than save(): save() decrypts the old value to detect changes,
            // which throws when that value was encrypted with a previous APP_KEY.
            $encrypted = Crypt::encryptString($token);
            static::whereKey($this->getKey())->update(['extension_token' => $encrypted]);
            $this->setRawAttributes(['extension_token' => $encrypted] + $this->getAttributes(), true);
        }

        return $token;
    }

    /**
     * The stored extension token, or null when there is none or it was encrypted with a
     * previous APP_KEY (after a key rotation the student simply reconnects from the website).
     */
    public function currentExtensionToken(): ?string
    {
        try {
            return $this->extension_token ?: null;
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * The code saved for this attempt, one entry per file, main file first. The extension's
     * files aren't validated one by one, so entries without text are skipped. A submission
     * taken from the open editor has no files at all, only submitted_code.
     *
     * @return list<array{name: string, content: string, is_primary: bool}>
     */
    public function submittedFileList(): array
    {
        $files = self::normalizeSubmittedFiles($this->submitted_files);

        if ($files === [] && filled($this->submitted_code)) {
            return [['name' => 'Submitted code', 'content' => (string) $this->submitted_code, 'is_primary' => true]];
        }

        return $files;
    }

    /**
     * A submission's files as the extension sent them, in a reliable shape, main file first.
     *
     * @return list<array{name: string, content: string, is_primary: bool}>
     */
    public static function normalizeSubmittedFiles(mixed $files): array
    {
        return collect(is_array($files) ? $files : [])
            ->filter(fn ($file) => is_array($file) && is_string($file['content'] ?? null))
            ->map(fn ($file) => [
                'name' => is_string($file['name'] ?? null) && $file['name'] !== '' ? $file['name'] : 'Untitled file',
                'content' => $file['content'],
                'is_primary' => ! empty($file['is_primary']),
            ])
            ->sortByDesc('is_primary')
            ->values()
            ->all();
    }

    /**
     * Whether a file is code, as opposed to notes and data. Same list as isNonCodeDoc in the
     * extension.
     */
    public static function isCodeFile(string $name): bool
    {
        return preg_match('/\.(md|txt|json|env|log|lock|ya?ml)$/i', $name) !== 1;
    }

    /**
     * Whether a user may act on this session: its owner, a teammate in the same group,
     * an admin, or the instructor who owns the class the lab belongs to. A teammate is a
     * member of the group, or anyone with their own session in it.
     */
    public function isAccessibleBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ((int) $this->user_id === (int) $user->id || $user->role === 'admin') {
            return true;
        }

        if ($user->role === 'instructor') {
            $classId = Module::whereKey(Laboratory::whereKey($this->lab_id)->value('module_id'))->value('class_id');

            return $user->canManageClass($classId);
        }

        return $this->group_id && (
            static::where('group_id', $this->group_id)->where('user_id', $user->id)->exists()
            || Group::whereKey($this->group_id)->whereHas('members', fn ($q) => $q->where('users.id', $user->id))->exists()
        );
    }

    /**
     * Ids of the sessions that make up this attempt's team on the lab: every teammate starts
     * their own session, so team chat and contributions span all of them. A solo attempt is
     * just itself.
     */
    public function teamSessionIds(): array
    {
        if (! $this->group_id) {
            return [$this->id];
        }

        return static::where('lab_id', $this->lab_id)
            ->where('group_id', $this->group_id)
            ->pluck('id')
            ->push($this->id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The attempts the team's one submit is graded for: this one, and for each teammate their
     * attempt in the same team attempt, whether still open or closed for inactivity (that
     * teammate took part). Earlier team attempts are never included. A solo attempt is just
     * itself.
     *
     * @return Collection<int, LabSession>
     */
    public function teamAttemptSessions(?CarbonInterface $closedSince = null): Collection
    {
        if (! $this->group_id) {
            return new Collection([$this]);
        }

        // Sessions of one team attempt share team_started_at. Without it (attempts opened
        // before the column existed) only attempts still open are known to belong together.
        $mates = static::where('lab_id', $this->lab_id)
            ->where('group_id', $this->group_id)
            ->where('user_id', '!=', $this->user_id)
            ->when(
                $this->team_started_at,
                fn ($q) => $q->where('team_started_at', $this->team_started_at),
                fn ($q) => $q->whereNull('team_started_at'),
            )
            ->where(function ($q) use ($closedSince) {
                $q->where('status', 'in_progress');
                if ($this->team_started_at) {
                    $q->orWhere('status', 'abandoned');
                }
                // Closed by something else (a live lab ending, say) while the submit was grading
                if ($closedSince) {
                    $q->orWhere(fn ($q) => $q->where('status', 'completed')->where('ended_at', '>=', $closedSince));
                }
            })
            ->get();

        // One attempt per teammate: the open one if they dropped out and came back
        $rank = ['in_progress' => 0, 'completed' => 1, 'abandoned' => 2];
        $onePerTeammate = $mates->groupBy('user_id')
            ->map(fn ($theirs) => $theirs->sortBy(fn ($s) => [$rank[$s->status] ?? 3, -$s->id])->first());

        return (new Collection([$this]))->merge($onePerTeammate->values())->sortBy('id')->values();
    }

    /**
     * When this attempt's time limit started counting. A team shares one clock, which starts
     * when its first teammate opens the lab, so nobody gains time by joining late. It is
     * stored on each session, so it doesn't move when a teammate's session closes.
     *
     * A teammate can only join while the team's time runs, so a session started after that
     * time ran out was reopened by the instructor once the team's attempt was over. It goes
     * on alone, on its own clock from the reopen.
     */
    public function clockStartedAt(): ?CarbonInterface
    {
        if (! $this->group_id || ! $this->team_started_at) {
            return $this->started_at;
        }

        $limit = $this->timeLimitSeconds();
        if ($limit !== null && $this->started_at && $this->started_at->gte($this->team_started_at->copy()->addSeconds($limit))) {
            return $this->started_at;
        }

        return $this->team_started_at;
    }

    /**
     * Code contributions for the whole team, one entry per student with their share of the
     * team's lines. Each session keeps the entries it has seen; the newest entry per student wins.
     * Until the team has changed a line there is nothing to share, so everyone is at 0%.
     */
    public function teamContributions(): array
    {
        $entries = static::whereIn('id', $this->teamSessionIds())
            ->get(['id', 'code_contributions'])
            ->flatMap(fn ($s) => $s->code_contributions ?? [])
            ->filter(fn ($c) => isset($c['user_id']))
            ->sortByDesc(fn ($c) => $c['last_active_at'] ?? '')
            ->unique('user_id')
            ->values()
            ->all();

        $totalLines = array_sum(array_map(fn ($c) => ($c['lines_added'] ?? 0) + ($c['lines_modified'] ?? 0), $entries));
        foreach ($entries as &$c) {
            $lines = ($c['lines_added'] ?? 0) + ($c['lines_modified'] ?? 0);
            $c['contribution_percent'] = $totalLines > 0 ? round(($lines / $totalLines) * 100, 1) : 0.0;
        }

        return $entries;
    }

    /**
     * Keep figures derived from completed sessions in step with them, whichever path changed
     * the session (extension, website, instructor, live-lab close, override):
     * - cached progress is dropped whenever the completed state can have changed, since
     *   certificate checks read it;
     * - competency scores are recalculated whenever a completed session is created,
     *   regraded, reopened or deleted.
     */
    protected static function booted()
    {
        static::saved(function (LabSession $session) {
            if ($session->status === 'completed' || $session->wasChanged('status')) {
                $session->forgetCachedProgress();
            }
        });
        static::created(function (LabSession $session) {
            if ($session->status === 'completed') {
                StudentCompetency::refreshFor($session->user, $session->laboratory);
            }
        });
        static::updated(function (LabSession $session) {
            // After the commit, so a problem here can't undo the grade that was just saved
            if ($session->status === 'completed' && $session->wasChanged('status')) {
                DB::afterCommit(fn () => app(TypingEffortCheck::class)->flagQuietly($session));
            }
        });
        static::updated(function (LabSession $session) {
            if (! $session->changesCompetencyEvidence()) {
                return;
            }
            // A session moved to another student or lab no longer counts for the old one either
            if ($session->wasChanged(['user_id', 'lab_id'])) {
                StudentCompetency::refreshFor(
                    User::find($session->getOriginal('user_id')),
                    Laboratory::find($session->getOriginal('lab_id'))
                );
                $session->unsetRelation('user')->unsetRelation('laboratory');
            }
            StudentCompetency::refreshFor($session->user, $session->laboratory);
        });
        static::deleted(function (LabSession $session) {
            $session->forgetCachedProgress();
            if ($session->status === 'completed') {
                StudentCompetency::refreshFor($session->user, $session->laboratory);
            }
        });
    }

    /**
     * Whether the update just made changes what competency scoring sees: the session is, or
     * was until this update, completed, and its status or grade moved. (Called from the
     * `updated` event, where getOriginal() still holds the values from before the update.)
     */
    private function changesCompetencyEvidence(): bool
    {
        if (! $this->wasChanged(['status', 'performance_score', 'instructor_grade_override', 'anomaly_deduction', 'lab_id', 'user_id'])) {
            return false;
        }

        return $this->status === 'completed' || $this->getOriginal('status') === 'completed';
    }

    private function forgetCachedProgress(): void
    {
        $lab = $this->laboratory ?: Laboratory::find($this->lab_id);
        if (! $lab || ! $lab->module_id) {
            return;
        }

        Cache::forget("user_{$this->user_id}_module_{$lab->module_id}_progress");
        $module = $lab->module ?: Module::find($lab->module_id);
        if ($module) {
            if ($module->parent_id) {
                Cache::forget("user_{$this->user_id}_module_{$module->parent_id}_progress");
            }
            if ($module->class_id) {
                Cache::forget("user_{$this->user_id}_class_{$module->class_id}_progress");
            }
        }
    }

    /**
     * Get the laboratory.
     */
    public function laboratory()
    {
        return $this->belongsTo(Laboratory::class, 'lab_id');
    }

    /**
     * Get the student/user who started this session.
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the group associated with this session (if group lab).
     */
    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * Send a lab notification to whoever owns this attempt: the student, plus every
     * member of the team on a group lab. It opens the attempt's results page unless
     * another link is given. A failed send never breaks the caller. With $wholeTeam off only
     * this attempt's student is told: a team's grade is sent per graded attempt, so a
     * teammate who never took part isn't told they were graded.
     */
    public function notifyStudents(string $title, string $message, ?string $url = null, string $type = 'lab', bool $wholeTeam = true): void
    {
        $recipients = collect([$this->user])
            ->merge($wholeTeam && $this->group_id ? ($this->group?->members ?? collect()) : collect())
            ->filter()
            ->unique('id');

        foreach ($recipients as $student) {
            try {
                $student->notify(new ClassActivityNotification(
                    $title,
                    $message,
                    $url ?? route('sessions.show', $this->id),
                    $type
                ));
            } catch (\Throwable $e) {
                Log::warning('Lab notification failed: '.$e->getMessage());
            }
        }
    }

    /** Submissions in a lab within this many minutes of the last one don't notify again. */
    private const SUBMISSION_NOTIFY_QUIET_MINUTES = 15;

    /**
     * Tell the class instructor about the first submission in a lab after a quiet spell, so a
     * class submitting together sends one notification. It opens this attempt's code. Later ones
     * show on the dashboard and the monitoring page.
     *
     * Only earlier submissions count, with the session ID breaking a tie. Two students
     * submitting at once can't each wait for the other, so the first always notifies. This reads
     * the sessions rather than the cache, because production's cache lasts one request.
     */
    public function notifyInstructorOfSubmission(): void
    {
        $endedAt = $this->ended_at;
        $hadEarlierSubmission = $endedAt && self::where('lab_id', $this->lab_id)
            ->where('status', 'completed')
            ->whereKeyNot($this->id)
            ->where('ended_at', '>=', $endedAt->copy()->subMinutes(self::SUBMISSION_NOTIFY_QUIET_MINUTES))
            ->where(fn ($q) => $q->where('ended_at', '<', $endedAt)
                ->orWhere(fn ($tie) => $tie->where('ended_at', $endedAt)->where('id', '<', $this->id)))
            ->exists();
        if ($hadEarlierSubmission) {
            return;
        }

        $lab = $this->laboratory;
        $who = $this->group?->name ?? $this->user?->name ?? 'A student';
        $lab?->notifyInstructor(
            "New submission: {$lab->title}",
            "{$who} submitted '{$lab->title}'. Open this to read their code. Submissions that follow are on your dashboard.",
            route('sessions.show', $this->id).'#submitted-files',
        );
    }

    /**
     * Get the telemetry logs.
     */
    public function telemetryLogs()
    {
        return $this->hasMany(TelemetryLog::class);
    }

    /**
     * Get the anomalies detected during this session.
     */
    public function anomalies()
    {
        return $this->hasMany(Anomaly::class);
    }

    /**
     * Get ephemeral team chats for this session.
     */
    public function chats()
    {
        return $this->hasMany(LabSessionChat::class, 'lab_session_id');
    }

    /**
     * Get the instructor who performed a grade override.
     */
    public function overriddenByUser()
    {
        return $this->belongsTo(User::class, 'overridden_by');
    }

    /**
     * The grade rule in SQL, matching getEffectiveScoreAttribute: the instructor's override if
     * set, else the AI score, less any anomaly deduction, never below 0. Pass the table name or
     * alias the query uses. Unlike the PHP form, a session with neither score stays NULL, so
     * avg() and max() skip it.
     */
    public static function effectiveGradeSql(string $table = 'lab_sessions'): string
    {
        $grade = "coalesce({$table}.instructor_grade_override, {$table}.performance_score)";
        $final = "({$grade} - coalesce({$table}.anomaly_deduction, 0))";

        return "(case when {$grade} is null then null when {$final} < 0 then 0 else {$final} end)";
    }

    /**
     * The final grade: the instructor's override if set, else the AI score, less any points
     * the instructor deducted for anomaly warnings, never below 0.
     */
    public function getEffectiveScoreAttribute(): float
    {
        return max(0.0, round($this->gradeBeforeDeduction() - (float) ($this->anomaly_deduction ?? 0), 2));
    }

    /** The override if set, else the AI score: the grade an anomaly deduction is taken from. */
    public function gradeBeforeDeduction(): float
    {
        return $this->instructor_grade_override !== null
            ? (float) $this->instructor_grade_override
            : (float) ($this->performance_score ?? 0.0);
    }

    /** The relationship for whoever deducted points for anomaly warnings. */
    public function anomalyDeductedByUser()
    {
        return $this->belongsTo(User::class, 'anomaly_deducted_by');
    }

    /**
     * Whether the student reached the warning limit in a manual-mode lab and the instructor
     * hasn't stopped the attempt or deducted points yet.
     */
    public function needsAnomalyDecision(): bool
    {
        return $this->anomaly_limit_reached_at !== null
            && $this->anomaly_stopped_at === null
            && $this->anomaly_deduction === null;
    }

    /**
     * The lock held while this attempt is graded (check-progress or submit), so two gradings
     * never run at once. It is in the database cache store, shared by every serverless
     * instance, and expires on its own if a request dies.
     */
    public function gradingLock(): Lock
    {
        return Cache::store('database')->lock("lab_session_{$this->id}_grading", 90);
    }

    /**
     * The lock held while a team's submit is graded, shared by the whole team: the submit
     * closes every teammate's attempt, so two must never run at once (the leader can change
     * mid-grade). A teammate's check-progress doesn't take it, so it can't hold a submit up.
     * Null on a solo attempt, where gradingLock() already covers the submit.
     */
    public function submitLock(): ?Lock
    {
        return $this->group_id
            ? Cache::store('database')->lock("lab_team_{$this->group_id}_{$this->lab_id}_submit", 90)
            : null;
    }

    /**
     * Whether a submit is still being graded. A submit sent just before the attempt ended (time
     * ran out, the live lab closed) is still graded and saved, so until then the attempt's
     * result isn't final. Only for an attempt that has ended: no new grading can start on it,
     * so briefly taking the lock to check can't hold one up.
     */
    public function isBeingGraded(): bool
    {
        $lock = $this->gradingLock();
        if (! $lock->get()) {
            return true;
        }
        $lock->release();

        return false;
    }

    /**
     * Whether the grade is still the provisional one from automatic checks, waiting for the
     * instructor. An instructor's grade replaces it.
     */
    public function needsGradeReview(): bool
    {
        return ! $this->isGradeOverridden() && ! empty($this->ai_grade_summary['needs_review']);
    }

    /**
     * The grader's feedback as the student saw it when they submitted: overall, code quality,
     * and the task checklist as it was graded (text, done, note). It is kept in
     * ai_grade_summary under 'student_feedback' and is the only part of that field students
     * may see; the rest is the instructor's. 'tasks' is empty for an attempt never submitted.
     *
     * @return array{overall: string, code_quality: string, tasks: list<array{id: int, task: string, done: bool, feedback: string}>}
     */
    public function studentFeedback(): array
    {
        $feedback = $this->ai_grade_summary['student_feedback'] ?? null;
        $feedback = is_array($feedback) ? $feedback : [];

        $tasks = [];
        foreach (is_array($feedback['tasks'] ?? null) ? $feedback['tasks'] : [] as $task) {
            if (is_array($task) && is_string($task['task'] ?? null)) {
                $tasks[] = [
                    'id' => (int) ($task['id'] ?? 0),
                    'task' => $task['task'],
                    'done' => (bool) ($task['done'] ?? false),
                    'feedback' => is_string($task['feedback'] ?? null) ? $task['feedback'] : '',
                ];
            }
        }

        return [
            'overall' => is_string($feedback['overall'] ?? null) ? $feedback['overall'] : '',
            'code_quality' => is_string($feedback['code_quality'] ?? null) ? $feedback['code_quality'] : '',
            'tasks' => $tasks,
        ];
    }

    /**
     * Seconds spent on the attempt, from start to finish (or now, while it is open), less the
     * time it was paused, capped at the time limit or a live lab's countdown, the same way the
     * leaderboard counts it.
     */
    public function timeSpentSeconds(): int
    {
        $lab = $this->laboratory;
        $isLive = $lab && $lab->isLiveLab();
        $timeLimitSeconds = $lab ? ($isLive ? $lab->getLiveTotalDurationSeconds() : ($lab->time_limit ?? 0) * 60) : 0;

        $elapsed = $this->started_at
            ? max(0, (int) $this->started_at->diffInSeconds($this->ended_at ?: now(), true) - $this->pausedSeconds())
            : 0;

        return $timeLimitSeconds > 0 ? min($elapsed, $timeLimitSeconds) : $elapsed;
    }

    /** Whether the attempt is open and paused after anomaly warnings (pauseForAnomalies). */
    public function isPaused(): bool
    {
        return $this->status === 'in_progress' && $this->paused_at !== null;
    }

    /**
     * Seconds the attempt has been paused: the pauses already ended, and the one going on up to
     * now (or to when the attempt ended, if it ended while paused).
     */
    public function pausedSeconds(): int
    {
        $current = $this->paused_at
            ? (int) $this->paused_at->diffInSeconds($this->ended_at ?: now(), true)
            : 0;

        return (int) ($this->paused_seconds ?? 0) + $current;
    }

    /**
     * Seconds on the attempt's clock (clockStartedAt) up to its end or now, less the time it
     * was paused. What an open lab's time limit is measured against.
     */
    public function clockElapsedSeconds(): int
    {
        $clockStart = $this->clockStartedAt() ?: $this->created_at;
        $end = $this->ended_at ?? now();
        if (! $clockStart || $end->lt($clockStart)) {
            return 0;
        }

        return max(0, (int) $clockStart->diffInSeconds($end, true) - $this->pausedSeconds());
    }

    /**
     * The labs a student has completed at least once, keyed by lab id. A retaken lab appears
     * once, so progress can't be pushed up by completing the same lab again.
     */
    public static function completedLabIdsFor(int $userId, ?array $labIds = null): array
    {
        return static::where('user_id', $userId)
            ->where('status', 'completed')
            ->when($labIds !== null, fn ($q) => $q->whereIn('lab_id', $labIds))
            ->distinct()
            ->pluck('lab_id', 'lab_id')
            ->toArray();
    }

    /**
     * Attempts started from $from up to, not including, $until; null leaves that side open.
     * The start is started_at, which a reopen can move, not the day the row was added. An
     * attempt with no start recorded counts by that day instead.
     */
    public function scopeStartedWithin($query, ?DateTimeInterface $from, ?DateTimeInterface $until)
    {
        return $query
            ->when($from, fn ($q) => $q->whereRaw('coalesce(started_at, created_at) >= ?', [$from]))
            ->when($until, fn ($q) => $q->whereRaw('coalesce(started_at, created_at) < ?', [$until]));
    }

    /**
     * Ids of the labs the user has a session open in, keyed by lab id.
     */
    public static function activeLabIdsFor(int $userId): array
    {
        return static::where('user_id', $userId)
            ->where('status', 'in_progress')
            ->distinct()
            ->pluck('lab_id', 'lab_id')
            ->toArray();
    }

    /**
     * Progress over a set of labs: how many of them are in $completedLabIds (keyed by lab id).
     */
    public static function progressOver(array $labIds, array $completedLabIds): array
    {
        $total = count($labIds);
        $completed = count(array_intersect($labIds, array_keys($completedLabIds)));

        return [
            'completed' => $completed,
            'total' => $total,
            'percent' => $total > 0 ? round(($completed / $total) * 100) : 0,
        ];
    }

    /**
     * Check if grade has been overridden by an instructor.
     */
    public function isGradeOverridden(): bool
    {
        return $this->instructor_grade_override !== null;
    }

    /**
     * How long after the time limit or live countdown runs out work is still taken, so a
     * submit sent just before the end isn't lost to network lag.
     */
    public const LATE_GRACE_SECONDS = 60;

    /**
     * Whether the same student has another attempt open on this lab. Only one may be open at
     * a time (a partial unique index), so this one can't be reopened until that one ends.
     */
    public function hasOtherOpenAttempt(): bool
    {
        return $this->user_id !== null && static::where('lab_id', $this->lab_id)
            ->where('user_id', $this->user_id)
            ->where('status', 'in_progress')
            ->whereKeyNot($this->id)
            ->exists();
    }

    /**
     * Whether this attempt can still be graded: it is in progress, not paused, and its time
     * limit (or, in a live lab, the shared countdown) hasn't run out beyond the grace period.
     */
    public function acceptsWork(): bool
    {
        if ($this->status !== 'in_progress' || $this->paused_at !== null) {
            return false;
        }

        $lab = $this->laboratory;
        if (! $lab) {
            return true;
        }

        if ($lab->isLiveLab()) {
            if ($lab->live_status === 'closed') {
                return false;
            }
            if ($lab->live_status === 'active') {
                return $lab->getLiveElapsedSeconds() < $lab->getLiveTotalDurationSeconds() + self::LATE_GRACE_SECONDS;
            }

            return true;
        }

        return ! $this->isPastTimeLimit();
    }

    /**
     * The attempt's own time limit in seconds, counted from clockStartedAt(), or null when it
     * has none. Only open labs have one. A live lab is timed by its shared countdown alone,
     * which submits everyone's work when it ends (Laboratory::closeLive), so the lab's time
     * per student doesn't apply there. A lab with no time limit set has none either.
     */
    public function timeLimitSeconds(): ?int
    {
        $lab = $this->laboratory;
        if (! $lab || $lab->isLiveLab() || ! ($lab->time_limit > 0)) {
            return null;
        }

        return (int) $lab->time_limit * 60;
    }

    /**
     * Whether the attempt's time limit ran out more than LATE_GRACE_SECONDS ago. That is when
     * acceptsWork stops taking work, and so when the attempt may be ended as timed out. The
     * clock stands still while the attempt is paused, so a paused attempt never times out and
     * the time it was paused is added back.
     */
    public function isPastTimeLimit(): bool
    {
        $limit = $this->timeLimitSeconds();
        $clockStart = $this->clockStartedAt() ?: $this->created_at;
        if ($limit === null || ! $clockStart || $this->isPaused()) {
            return false;
        }

        return $clockStart->diffInSeconds(now(), true) - $this->pausedSeconds() >= $limit + self::LATE_GRACE_SECONDS;
    }

    /**
     * End the attempt as abandoned (timed out or left), unless it is being graded: a submit
     * sent in time can still be grading after the grace period, and its grade must land
     * instead. The grading lock is held meanwhile, so no grading starts in between, and the
     * row is read again under a row lock, so a grade that just landed isn't overwritten.
     * Returns whether the attempt was abandoned.
     */
    public function abandonUnlessGrading(array $attributes = []): bool
    {
        $lock = $this->gradingLock();
        if (! $lock->get()) {
            return false;
        }

        try {
            return DB::transaction(function () use ($attributes) {
                $current = static::whereKey($this->id)->lockForUpdate()->first();
                if (! $current || $current->status !== 'in_progress') {
                    return false;
                }

                $current->setRelation('laboratory', $this->laboratory);
                $current->update($attributes + [
                    'status' => 'abandoned',
                    'ended_at' => $current->ended_at ?: now(),
                    'closed_at' => now(),
                ]);
                $this->setRawAttributes($current->getAttributes(), true);

                return true;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Stop the attempt for anomaly warnings and submit it as it stands, as the instructor's End
     * does (Feature 7A): no new AI grading, the last graded score kept, else the share of tasks
     * done. $stoppedBy is the instructor, or null when the lab's automatic mode stopped it. A
     * submit still grading is left to land instead, as in abandonUnlessGrading. Returns whether
     * the attempt was stopped.
     */
    public function stopForAnomalies(?int $stoppedBy = null): bool
    {
        $lock = $this->gradingLock();
        if (! $lock->get()) {
            return false;
        }

        try {
            $stopped = DB::transaction(function () use ($stoppedBy) {
                $current = static::whereKey($this->id)->lockForUpdate()->first();
                if (! $current || $current->status !== 'in_progress') {
                    return false;
                }

                $current->setRelation('laboratory', $this->laboratory);
                $current->update([
                    'status' => 'completed',
                    'ended_at' => $current->ended_at ?: now(),
                    'closed_at' => now(),
                    'performance_score' => $current->performance_score > 0 ? $current->performance_score : $current->taskShareScore(),
                    'anomaly_stopped_at' => now(),
                    'anomaly_stopped_by' => $stoppedBy,
                    // A paused attempt ends its pause here, so time spent leaves it out
                    'paused_seconds' => $current->pausedSeconds(),
                    'paused_at' => null,
                ]);
                $this->setRawAttributes($current->getAttributes(), true);

                return true;
            });
        } finally {
            $lock->release();
        }

        if ($stopped) {
            LabSessionChat::where('lab_session_id', $this->id)->delete();
        }

        return $stopped;
    }

    /** The share of the lab's tasks done, as a score: what an attempt closed ungraded gets. */
    public function taskShareScore(): float
    {
        $done = is_array($this->completed_tasks) ? count($this->completed_tasks) : 0;
        $tasks = is_array($this->laboratory?->tasks_definition) ? count($this->laboratory->tasks_definition) : 1;

        return $tasks > 0 ? round(($done / $tasks) * 100, 2) : 0.0;
    }

    /**
     * Pause the attempt after anomaly warnings: it takes no grading (acceptsWork) and its time
     * limit stands still until the instructor resumes or stops it. $pausedBy is the instructor,
     * or null when the lab's pause mode paused it. Returns whether it was paused: an attempt
     * that has ended or is paused already isn't.
     */
    public function pauseForAnomalies(?int $pausedBy = null): bool
    {
        return DB::transaction(function () use ($pausedBy) {
            $current = static::whereKey($this->id)->lockForUpdate()->first();
            if (! $current || $current->status !== 'in_progress' || $current->paused_at !== null) {
                return false;
            }

            $changes = ['paused_at' => now(), 'paused_by' => $pausedBy];
            static::whereKey($this->id)->update($changes);
            $this->forceFill($changes)->syncOriginalAttributes(array_keys($changes));

            return true;
        });
    }

    /**
     * Resume a paused attempt. The pause is added to paused_seconds, so the time limit carries
     * on from where it stood, and the anomaly warnings start over: three more pause it again.
     * The flags and any deduction stay. Returns whether it was resumed.
     */
    public function resumeFromPause(): bool
    {
        return DB::transaction(function () {
            $current = static::whereKey($this->id)->lockForUpdate()->first();
            if (! $current || ! $current->isPaused()) {
                return false;
            }

            $changes = [
                'paused_seconds' => $current->pausedSeconds(),
                'paused_at' => null,
                'paused_by' => null,
                'anomaly_warning_count' => 0,
                'anomaly_limit_reached_at' => null,
            ];
            static::whereKey($this->id)->update($changes);
            $this->forceFill($changes)->syncOriginalAttributes(array_keys($changes));

            return true;
        });
    }

    /**
     * Reopen the attempt so the student can work on it and submit again. In an open lab its
     * time limit then counts from the reopen: counted from the first start it has usually run
     * out, and the attempt would time out again at once. Time spent and the leaderboard count
     * from the reopen too; created_at keeps the first start. A team attempt reopened after the
     * team's time ran out goes on alone on that new clock (clockStartedAt). A live lab's
     * attempt keeps its start, since the shared countdown times it. The old heartbeat is
     * cleared, or the inactivity sweep would take the reopened attempt for a dead one. A
     * reopened attempt isn't paused; the time it was paused is forgotten with the old clock,
     * and kept in a live lab, whose start stays.
     */
    public function reopen(): void
    {
        $isLive = (bool) $this->laboratory?->isLiveLab();

        $this->update([
            'status' => 'in_progress',
            'ended_at' => null,
            'closed_at' => null,
            'last_ping_at' => null,
            // A reopened attempt starts its anomaly warnings over. The flags and any deduction stay.
            'anomaly_warning_count' => 0,
            'anomaly_limit_reached_at' => null,
            'anomaly_stopped_at' => null,
            'anomaly_stopped_by' => null,
            'paused_seconds' => $isLive ? $this->pausedSeconds() : 0,
            'paused_at' => null,
            'paused_by' => null,
            ...($isLive ? [] : ['started_at' => now()]),
        ]);
    }

    /**
     * Check if the session is currently actively connected with a recent heartbeat.
     * Pings are dispatched every 15-20s. A 75-second window accommodates minor network jitter.
     */
    public function isActivelyConnected(): bool
    {
        if ($this->status !== 'in_progress') {
            return false;
        }

        if ($this->last_ping_at) {
            return $this->last_ping_at->diffInSeconds(now()) <= 75;
        }

        // If newly started without ping yet, allow 60s grace period from started_at
        return $this->started_at ? $this->started_at->diffInSeconds(now()) <= 60 : false;
    }

    /**
     * Check if session has not pinged recently (75s to 5 mins).
     */
    public function isIdle(): bool
    {
        if ($this->status !== 'in_progress') {
            return false;
        }

        if ($this->last_ping_at) {
            $diff = $this->last_ping_at->diffInSeconds(now());

            return $diff > 75 && $diff <= 300;
        }

        if ($this->started_at) {
            $diff = $this->started_at->diffInSeconds(now());

            return $diff > 60 && $diff <= 300;
        }

        return false;
    }

    /**
     * Check if session has had no heartbeat for more than 5 minutes.
     */
    public function isOffline(): bool
    {
        if ($this->status !== 'in_progress') {
            return false;
        }

        return ! $this->isActivelyConnected() && ! $this->isIdle();
    }

    /**
     * Get a human-readable connectivity state string for telemetry and views.
     */
    public function getConnectionState(): string
    {
        if ($this->status === 'completed') {
            return 'completed';
        }
        if ($this->status === 'abandoned') {
            return 'abandoned';
        }
        if ($this->status === 'in_progress') {
            if ($this->isActivelyConnected()) {
                return 'active';
            }
            if ($this->isIdle()) {
                return 'idle';
            }

            return 'offline';
        }

        return $this->status;
    }

    /**
     * Automatically sweep and expire abandoned or time-limit-exceeded in-progress sessions.
     * An attempt that is being graded is left alone (abandonUnlessGrading). A live lab whose
     * shared countdown ran out is closed instead, which submits its attempts.
     */
    public static function autoExpireStaleSessions(?int $labId = null, ?int $userId = null): int
    {
        $query = static::where('status', 'in_progress')->with('laboratory');
        if ($labId) {
            $query->where('lab_id', $labId);
        }
        if ($userId) {
            $query->where('user_id', $userId);
        }

        $sessions = $query->get();
        $expiredCount = 0;

        foreach ($sessions as $session) {
            $lab = $session->laboratory;
            if ($lab && $lab->isLiveLab() && $lab->checkAndAutoCloseLive()) {
                continue;
            }
            $startedAt = $session->started_at ?: $session->created_at;

            // 1. Exceeded an open lab's time limit (a team's shared clock), beyond the grace period
            $exceededTimeLimit = $session->isPastTimeLimit();

            // 2. Dead/abandoned session: no ping or telemetry in over 30 minutes. A paused attempt
            // waits for its instructor, so a student who closed the page meanwhile isn't gone.
            $lastActivity = $session->last_ping_at ?: $session->updated_at ?: $startedAt;
            $abandoned = ! $session->isPaused() && $lastActivity && $lastActivity->diffInMinutes(now(), true) >= 30;

            if (($exceededTimeLimit || $abandoned) && $session->abandonUnlessGrading()) {
                $expiredCount++;
            }
        }

        return $expiredCount;
    }

    /**
     * Record an idle timeout anomaly and broadcast it in real time (Feature 11).
     *
     * In a Live Lab, notification includes shared countdown context:
     * "Student X has been idle for {N} min; {M} min remain in this Live Lab"
     * In an Open Lab, notification is without countdown context:
     * "Student X has been idle for {N} min"
     */
    public function recordIdleAnomaly(int $idleMinutes = 10, ?array $additionalMetadata = []): Anomaly
    {
        $lab = $this->laboratory;
        $isLive = $lab && $lab->isLiveLab();
        $studentName = $this->user ? $this->user->name : 'Student';

        if ($isLive) {
            $remainingSec = $lab->getRemainingLiveSeconds();
            $remMin = max(0, (int) floor($remainingSec / 60));
            $description = "Student {$studentName} has been idle for {$idleMinutes} min; {$remMin} min remain in this Live Lab";
        } else {
            $description = "Student {$studentName} has been idle for {$idleMinutes} min";
        }

        $severity = $idleMinutes >= 20 ? 'high' : 'medium';

        $metadata = array_merge([
            'idle_minutes' => $idleMinutes,
            'is_live' => (bool) $isLive,
            'shared_remaining_minutes' => $isLive ? ($remMin ?? 0) : null,
        ], $additionalMetadata ?? []);

        $anomaly = Anomaly::create([
            'lab_session_id' => $this->id,
            'type' => 'idle_timeout',
            'severity' => $severity,
            'description' => $description,
            'metadata' => $metadata,
        ]);

        try {
            event(new AnomalyDetected($this->id, [
                'id' => $anomaly->id,
                'type' => $anomaly->type,
                'severity' => $anomaly->severity,
                'description' => $anomaly->description,
                'image_path' => null,
                'warning_number' => $anomaly->warning_number,
                'created_at' => $anomaly->created_at ? $anomaly->created_at->toIso8601String() : now()->toIso8601String(),
                'user_id' => $this->user_id,
                'student_name' => $studentName,
            ]));
        } catch (\Throwable $e) {
            Log::warning('Failed to broadcast AnomalyDetected: '.$e->getMessage());
        }

        return $anomaly;
    }

    /**
     * Calculate overall session average WPM without excluding idle intervals.
     * Keeps idle time as part of the student's overall session average divisor.
     */
    public function calculateOverallWpm(): int
    {
        $keystrokes = (int) ($this->keystroke_count ?? 0);
        if ($keystrokes <= 0) {
            return 0;
        }

        $started = $this->started_at ?: $this->created_at ?: now();
        $ended = $this->ended_at ?: now();
        $elapsedMinutes = max($started->diffInSeconds($ended, true) / 60, 0.1);

        $words = $keystrokes / 5.0;

        return (int) round($words / $elapsedMinutes);
    }
}
