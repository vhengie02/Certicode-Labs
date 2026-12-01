<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class SchoolClass extends Model
{
    use HasFactory;

    protected $table = 'school_classes';

    public const DEFAULT_LAB_PASS_SCORE = 75;

    /** Patterns a class card can use, each with its name in the class form */
    public const CARD_PATTERNS = [
        'contour' => 'Contour',
        'dots' => 'Dots',
        'chevrons' => 'Chevrons',
        'moons' => 'Moons',
        'triangles' => 'Triangles',
        'glyphs' => 'Glyphs',
        'scallops' => 'Waves',
        'harlequin' => 'Diamonds',
    ];

    public const CARD_IMAGE_DIRECTORY = 'class_backgrounds';

    /** Largest picture, in kilobytes. The form shrinks pictures first, so this only stops an unshrunk one. */
    public const CARD_IMAGE_MAX_KB = 2048;

    protected $fillable = [
        'name',
        'code',
        'instructor_id',
        'description',
        'passing_threshold',
        'lab_pass_score',
        'scheduled_end_date',
        'status',
        'card_pattern',
        'card_image_path',
    ];

    protected $casts = [
        'passing_threshold' => 'integer',
        'lab_pass_score' => 'integer',
        'scheduled_end_date' => 'datetime',
    ];

    /**
     * The pattern on this class's card: the instructor's choice, or one picked from the class
     * id, so a class keeps its pattern and neighbouring cards differ.
     */
    public function cardPattern(): string
    {
        if (isset(self::CARD_PATTERNS[$this->card_pattern])) {
            return $this->card_pattern;
        }

        $patterns = array_keys(self::CARD_PATTERNS);

        return $patterns[$this->id % count($patterns)];
    }

    /**
     * Where the card's picture loads from, or null without one. The URL changes with the
     * picture, so a browser never shows a cached old one.
     */
    public function cardImageUrl(): ?string
    {
        if (! $this->card_image_path) {
            return null;
        }

        return route('classes.card-image', ['class_id' => $this->id, 'v' => substr(md5($this->card_image_path), 0, 8)]);
    }

    /**
     * Check if the class is concluded/ended.
     */
    public function isEnded(): bool
    {
        if (in_array($this->status, ['completed', 'closed'], true)) {
            return true;
        }
        if ($this->scheduled_end_date && now()->gte($this->scheduled_end_date)) {
            return true;
        }

        return false;
    }

    /**
     * Get the instructor of this class.
     */
    public function instructor()
    {
        return $this->belongsTo(User::class, 'instructor_id');
    }

    /**
     * Get the students enrolled in this class.
     */
    public function students()
    {
        return $this->belongsToMany(User::class, 'class_student', 'class_id', 'student_id')
            ->withPivot('status')
            ->withTimestamps();
    }

    /**
     * Roster entries for people who have no account yet; see ClassRoster.
     */
    public function pendingStudents()
    {
        return $this->hasMany(ClassPendingStudent::class, 'class_id')->orderBy('email');
    }

    /**
     * Get the modules associated with this class.
     */
    public function modules()
    {
        return $this->hasMany(Module::class, 'class_id')->orderBy('order_index');
    }

    /**
     * Load every module of the class (with its laboratories) in two queries and wire up
     * each module's `children` relation in memory, so walking the tree at any depth
     * (e.g. Module::getAllLaboratoryIds) issues no further queries.
     */
    public function loadModuleTree(?\Closure $laboratoryConstraint = null): static
    {
        $this->load(['modules.laboratories' => $laboratoryConstraint ?? fn ($query) => $query]);

        $childrenByParent = $this->modules->groupBy('parent_id');
        foreach ($this->modules as $module) {
            $children = $childrenByParent[$module->id] ?? new Collection;
            $module->setRelation('children', $children->sortBy('order_index')->values());
        }

        return $this;
    }

    /**
     * End the class and certify every enrolled student who meets the pass mark. Used by the
     * instructor's "end class" action and the scheduled auto-conclude. Returns how many
     * certificates were newly issued.
     */
    public function concludeAndCertify(): int
    {
        $this->update(['status' => 'completed']);
        // Modules and labs in two queries, so each student's progress check walks the tree in memory
        $this->loadModuleTree();

        $issued = 0;
        foreach ($this->students()->wherePivot('status', 'enrolled')->get() as $student) {
            $result = Certificate::issueFor($this, $student);
            if ($result['created']) {
                $result['certificate']->notifyOwner(
                    "Course Completed: {$this->name}",
                    "Congratulations! You completed '{$this->name}' with {$result['progress']['percent']}% (threshold: {$result['threshold']}%) and earned your official certificate."
                );
                $issued++;
            }
        }

        return $issued;
    }

    /**
     * Conclude the class if its end date has passed and nothing has concluded it yet. The Vercel
     * cron only runs once a day, so the class page does this too. Safe to repeat: a student's
     * certificate is only ever issued once.
     */
    public function concludeIfPastEndDate(): bool
    {
        if ($this->status === 'completed' || ! $this->scheduled_end_date || now()->lt($this->scheduled_end_date)) {
            return false;
        }

        $this->concludeAndCertify();

        return true;
    }

    /**
     * Every laboratory in the modules of this class.
     */
    private function allLaboratoryIds(): array
    {
        $labIds = [];
        foreach ($this->modules as $module) {
            $labIds = array_merge($labIds, $module->getAllLaboratoryIds());
        }

        return array_unique($labIds);
    }

    /**
     * Every lab of the class in syllabus order: top-level modules by their order, each
     * module's labs before its sections' labs. Each lab has its module set. Loads the module
     * tree unless it is already loaded, so callers looping over students pay for it once.
     *
     * @return \Illuminate\Support\Collection<int, Laboratory>
     */
    public function labsInSyllabusOrder(): \Illuminate\Support\Collection
    {
        $treeLoaded = $this->relationLoaded('modules') && $this->modules->every(
            fn (Module $module) => $module->relationLoaded('laboratories') && $module->relationLoaded('children')
        );
        if (! $treeLoaded) {
            $this->loadModuleTree();
        }

        $walk = function (Module $module) use (&$walk): array {
            $labs = $module->laboratories->sortBy('id')->each(fn (Laboratory $lab) => $lab->setRelation('module', $module))->all();
            foreach ($module->children as $child) {
                $labs = array_merge($labs, $walk($child));
            }

            return $labs;
        };

        $labs = [];
        foreach ($this->modules->whereNull('parent_id')->sortBy('order_index') as $module) {
            $labs = array_merge($labs, $walk($module));
        }

        return collect($labs)->unique('id')->values();
    }

    /**
     * The labs a student still has to submit before they can get the certificate, by title in
     * syllabus order. Every lab needs a completed attempt, whatever its grade: a low grade
     * counts against the share of labs passed instead. A timed-out attempt, or one the
     * instructor reopened and the student hasn't submitted again, is not completed. A live lab
     * the instructor never opened is skipped, since no student could take it.
     *
     * @param  array<int, mixed>  $completedLabIds  ids of the labs with a completed attempt, as keys
     * @return list<string>
     */
    public function labsMissingFor(array $completedLabIds): array
    {
        return $this->labsInSyllabusOrder()
            ->reject(fn (Laboratory $lab) => $lab->isLiveNotStarted() || array_key_exists($lab->id, $completedLabIds))
            ->pluck('title')
            ->values()
            ->all();
    }

    /**
     * Whether progress over the class's labs earns the certificate: the class's share of labs
     * passed, and every lab submitted.
     */
    public function meetsCertificateRules(int $total, int|float $percent, array $missing): bool
    {
        return $total > 0 && $percent >= ($this->passing_threshold ?? 75) && $missing === [];
    }

    /**
     * Where a student stands for the certificate. A lab counts as passed once an attempt
     * reaches the class's lab pass score. A grade still waiting for the instructor doesn't
     * count yet: it comes from pattern checks, which can't tell working code from code that
     * only names the right things. On top of the share of labs passed, every lab needs a
     * completed attempt; 'missing' names the ones without (see labsMissingFor). Not cached,
     * because a grade change must show at once.
     *
     * @return array{passed: int, total: int, percent: int|float, under_review: int, missing: list<string>, eligible: bool}
     */
    public function certificateProgress(User $student): array
    {
        $labIds = $this->labsInSyllabusOrder()->pluck('id')->all();
        $attempts = LabSession::where('user_id', $student->id)
            ->where('status', 'completed')
            ->whereIn('lab_id', $labIds)
            ->get(['id', 'lab_id', 'performance_score', 'instructor_grade_override', 'anomaly_deduction', 'ai_grade_summary']);

        $passScore = $this->lab_pass_score ?? self::DEFAULT_LAB_PASS_SCORE;
        $passed = $attempts
            ->filter(fn (LabSession $attempt) => ! $attempt->needsGradeReview() && $attempt->effective_score >= $passScore)
            ->pluck('lab_id')
            ->unique();
        $underReview = $attempts
            ->filter(fn (LabSession $attempt) => $attempt->needsGradeReview())
            ->pluck('lab_id')
            ->unique()
            ->diff($passed);

        $progress = LabSession::progressOver($labIds, $passed->flip()->all());
        $missing = $this->labsMissingFor($attempts->pluck('lab_id', 'lab_id')->all());

        return [
            'passed' => $progress['completed'],
            'total' => $progress['total'],
            'percent' => $progress['percent'],
            'under_review' => $underReview->count(),
            'missing' => $missing,
            'eligible' => $this->meetsCertificateRules($progress['total'], $progress['percent'], $missing),
        ];
    }

    /**
     * Calculate aggregate student progress for the class.
     */
    public function getStudentProgress(User $student, ?array $completedLabIds = null)
    {
        $labIds = $this->allLaboratoryIds();
        $totalLabs = count($labIds);

        if ($totalLabs === 0) {
            return [
                'completed' => 0,
                'total' => 0,
                'percent' => 0,
            ];
        }

        if ($completedLabIds !== null) {
            return LabSession::progressOver($labIds, $completedLabIds);
        }

        $cacheKey = "user_{$student->id}_class_{$this->id}_progress";

        return Cache::remember($cacheKey, 180, fn () => LabSession::progressOver(
            $labIds,
            LabSession::completedLabIdsFor($student->id, $labIds)
        ));
    }
}
