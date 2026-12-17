<?php

namespace App\Support;

use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\SchoolClass;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * A class's report for its instructor, as a PDF: student performance, laboratory grades and
 * proctoring activity, for the whole class or one date range.
 *
 * Grades come from ClassGradebook, so the report, the gradebook page and its Excel export
 * always agree. A date range counts the attempts started and the flags raised on those days,
 * in the viewer's time zone. Results that span the whole class (the average over every lab
 * and the certificate) are left out of a report on a date range, where they would mislead.
 *
 * Only students enrolled now are counted, as in the gradebook.
 */
class ClassReport
{
    public const SECTIONS = [
        'performance' => 'Student performance',
        'grades' => 'Laboratory grades',
        'proctoring' => 'Proctoring activity',
    ];

    /** Labs side by side in one grades table; more labs go in further tables below it */
    public const LABS_PER_TABLE = 8;

    /**
     * @param  list<string>  $sections  keys of SECTIONS, in their order there
     * @param  ?string  $from  first day, Y-m-d
     * @param  ?string  $to  last day, Y-m-d
     * @param  list<array{lab: Laboratory, submitted: int, average: ?float, highest: ?float, lowest: ?float, passed: int, review: int}>  $labStats
     * @param  list<array{student: User, submitted: int, passed: int, average: ?float, overall: ?float, meets: bool}>  $studentStats
     * @param  array{students: int, labs: int, submitted: int, average: ?float, passed: int, review: int, eligible: ?int}  $summary
     * @param  ?array<string, mixed>  $proctoring  null unless that section was chosen
     */
    private function __construct(
        public readonly SchoolClass $class,
        public readonly array $sections,
        public readonly ?string $from,
        public readonly ?string $to,
        public readonly ClassGradebook $gradebook,
        public readonly array $labStats,
        public readonly array $studentStats,
        public readonly array $summary,
        public readonly ?array $proctoring,
    ) {}

    /**
     * @param  array<int, string>  $sections
     */
    public static function for(SchoolClass $class, array $sections, ?string $from = null, ?string $to = null): self
    {
        $sections = array_values(array_intersect(array_keys(self::SECTIONS), $sections));
        $since = DisplayTime::fromInput($from);
        $until = $to ? Carbon::parse($to, DisplayTime::zone())->addDay()->utc() : null;

        $gradebook = ClassGradebook::for($class, $since, $until);
        $labStats = self::labStats($gradebook);
        $studentStats = self::studentStats($gradebook);
        $scores = self::scores($gradebook);

        return new self($class, $sections, $from, $to, $gradebook, $labStats, $studentStats, [
            'students' => count($gradebook->rows),
            'labs' => $gradebook->labs->count(),
            'submitted' => count($scores),
            'average' => self::average($scores),
            'passed' => array_sum(array_column($studentStats, 'passed')),
            'review' => array_sum(array_column($labStats, 'review')),
            'eligible' => $from || $to ? null : count(array_filter(array_column($studentStats, 'meets'))),
        ], in_array('proctoring', $sections, true) ? self::proctoring($gradebook, $since, $until) : null);
    }

    public function hasRange(): bool
    {
        return $this->from !== null || $this->to !== null;
    }

    /** The period in words, such as "Dec 1, 2026 to Dec 18, 2026" */
    public function period(): string
    {
        // Already days in the viewer's time zone, so only the date style applies
        $day = fn (string $date) => Carbon::parse($date)->format(DisplayTime::DATE_STYLES[DisplayTime::style() ?? 'mdy']['date']);

        return match (true) {
            $this->from && $this->to => $day($this->from).' to '.$day($this->to),
            $this->from !== null => 'From '.$day($this->from),
            $this->to !== null => 'Up to '.$day($this->to),
            default => 'All time',
        };
    }

    public function fileName(): string
    {
        $name = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $this->class->name), '-') ?: 'class';

        return "{$name}-report-".DisplayTime::in(now())->format('Y-m-d').'.pdf';
    }

    public function html(): string
    {
        return view('reports.class-pdf', ['report' => $this])->render();
    }

    public function pdf(): string
    {
        // The vendor folder is read-only in production, so font metrics are cached in storage
        $cache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($cache);

        // The page is our own Blade view with every value escaped. It loads nothing, so remote
        // files, scripts and embedded PHP stay off (dompdf's defaults, stated here on purpose).
        $dompdf = new Dompdf(new Options([
            'fontCache' => $cache,
            // Covers names that the PDF core fonts can't print
            'defaultFont' => 'DejaVu Sans',
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
        ]));
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->loadHtml($this->html(), 'UTF-8');
        $dompdf->render();

        // Page numbers, on the line of the view's footer and against its right margin of 36pt
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $pages = $canvas->get_page_count();
        $canvas->page_text(
            $canvas->get_width() - 36 - $dompdf->getFontMetrics()->getTextWidth("Page {$pages} of {$pages}", $font, 7),
            $canvas->get_height() - 28, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, [0.4, 0.4, 0.4]
        );

        return $dompdf->output();
    }

    private static function labStats(ClassGradebook $gradebook): array
    {
        return $gradebook->labs->map(function (Laboratory $lab) use ($gradebook) {
            $scores = self::scores($gradebook, $lab->id);

            return [
                'lab' => $lab,
                'submitted' => count($scores),
                'average' => self::average($scores),
                'highest' => $scores ? max($scores) : null,
                'lowest' => $scores ? min($scores) : null,
                'passed' => count(array_filter($gradebook->rows, fn (array $row) => isset($row['passed_lab_ids'][$lab->id]))),
                'review' => count(array_filter($gradebook->rows, fn (array $row) => $row['cells'][$lab->id]['state'] === ClassGradebook::REVIEW)),
            ];
        })->all();
    }

    private static function studentStats(ClassGradebook $gradebook): array
    {
        return array_map(function (array $row) {
            $scores = self::submittedScores($row['cells']);

            return [
                'student' => $row['student'],
                'submitted' => count($scores),
                'passed' => $row['passed'],
                'average' => self::average($scores),
                'overall' => $row['average'],
                'meets' => $row['meets'],
            ];
        }, $gradebook->rows);
    }

    /**
     * Every submitted grade in the gradebook, or in one lab's column.
     *
     * @return list<float>
     */
    private static function scores(ClassGradebook $gradebook, ?int $labId = null): array
    {
        return array_merge(...array_map(
            fn (array $row) => self::submittedScores($labId === null ? $row['cells'] : [$row['cells'][$labId]]),
            $gradebook->rows
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $cells
     * @return list<float>
     */
    private static function submittedScores(array $cells): array
    {
        return array_values(array_filter(array_column($cells, 'score'), fn (?float $score) => $score !== null));
    }

    /**
     * @param  list<float>  $scores
     */
    private static function average(array $scores): ?float
    {
        return $scores ? round(array_sum($scores) / count($scores), 2) : null;
    }

    /**
     * Integrity flags by type, student and lab, and what the instructor or the lab's anomaly
     * mode did about them. Counted by the database, so a class with thousands of flags is no
     * heavier than one with ten.
     *
     * @return array{total: int, open: int, high: int, students_flagged: int, stopped: int, deducted: float, types: list<array<string, mixed>>, students: list<array<string, mixed>>, labs: list<array<string, mixed>>}
     */
    private static function proctoring(ClassGradebook $gradebook, ?CarbonInterface $since, ?CarbonInterface $until): array
    {
        $labIds = $gradebook->labs->pluck('id')->all();
        $studentIds = array_map(fn (array $row) => $row['student']->id, $gradebook->rows);

        $flags = DB::table('anomalies')
            ->join('lab_sessions', 'lab_sessions.id', '=', 'anomalies.lab_session_id')
            ->whereIn('lab_sessions.lab_id', $labIds)
            ->whereIn('lab_sessions.user_id', $studentIds)
            ->when($since, fn ($q) => $q->where('anomalies.created_at', '>=', $since))
            ->when($until, fn ($q) => $q->where('anomalies.created_at', '<', $until))
            ->groupBy('lab_sessions.user_id', 'lab_sessions.lab_id', 'anomalies.type', 'anomalies.severity', 'anomalies.resolved')
            ->selectRaw('lab_sessions.user_id, lab_sessions.lab_id, anomalies.type, anomalies.severity, anomalies.resolved, count(*) as total')
            ->get();

        $actions = LabSession::query()
            ->whereIn('lab_id', $labIds)
            ->whereIn('user_id', $studentIds)
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->when($until, fn ($q) => $q->where('created_at', '<', $until))
            ->groupBy('user_id')
            ->selectRaw('user_id, count(anomaly_stopped_at) as stopped, coalesce(sum(anomaly_deduction), 0) as deducted')
            ->toBase()
            ->get()
            ->keyBy('user_id');

        $tally = function ($rows): array {
            $counts = ['total' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'open' => 0];
            foreach ($rows as $row) {
                $counts['total'] += (int) $row->total;
                // Anything else counts as low, as the monitoring page sorts it
                $counts[in_array($row->severity, ['high', 'medium'], true) ? $row->severity : 'low'] += (int) $row->total;
                $counts['open'] += $row->resolved ? 0 : (int) $row->total;
            }

            return $counts;
        };

        $byStudent = $flags->groupBy('user_id');
        $students = [];
        foreach ($gradebook->rows as $row) {
            $id = $row['student']->id;
            $students[] = ['student' => $row['student']] + $tally($byStudent->get($id, [])) + [
                'stopped' => (int) ($actions->get($id)->stopped ?? 0),
                'deducted' => (float) ($actions->get($id)->deducted ?? 0),
            ];
        }

        $byLab = $flags->groupBy('lab_id');

        return $tally($flags) + [
            'students_flagged' => $byStudent->count(),
            'stopped' => array_sum(array_column($students, 'stopped')),
            'deducted' => (float) array_sum(array_column($students, 'deducted')),
            'types' => $flags->groupBy('type')
                ->map(fn ($rows, string $type) => ['type' => $type] + $tally($rows))
                ->sortByDesc('total')->values()->all(),
            'students' => $students,
            'labs' => $gradebook->labs->map(fn (Laboratory $lab) => ['lab' => $lab] + $tally($byLab->get($lab->id, [])))->all(),
        ];
    }
}
