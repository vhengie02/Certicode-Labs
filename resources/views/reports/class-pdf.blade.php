@use('App\Support\ClassGradebook')
@use('App\Support\ClassReport')
@use('App\Support\DisplayTime')
@php
    /** @var ClassReport $report */
    $class = $report->class;
    $gradebook = $report->gradebook;
    $summary = $report->summary;
    $proctoring = $report->proctoring;
    $pct = fn (?float $score) => $score === null ? '–' : rtrim(rtrim(number_format($score, 2, '.', ''), '0'), '.').'%';
    $points = fn (float $value) => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    $typeLabel = fn (string $type) => ucfirst(str_replace('_', ' ', $type));
    $hasGrades = $gradebook->rows && $gradebook->labs->isNotEmpty();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $class->name }} – Class report</title>
    {{-- dompdf reads CSS 2.1: tables for layout, no flex or grid, no web fonts --}}
    <style>
        @page { margin: 36pt 36pt 44pt; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8pt; line-height: 1.35; color: #1c1c1c; }
        h1 { font-size: 17pt; margin: 0; }
        h2 { font-size: 12pt; margin: 22pt 0 6pt; padding-bottom: 3pt; border-bottom: 1.5pt solid #1f9d68; page-break-after: avoid; }
        h3 { font-size: 9pt; margin: 12pt 0 4pt; page-break-after: avoid; }
        p { margin: 0 0 5pt; }
        .brand { font-size: 8pt; font-weight: bold; color: #1f9d68; }
        .muted { color: #666; }
        .facts td { padding: 1pt 14pt 1pt 0; vertical-align: top; }
        table { border-collapse: collapse; }
        .data { width: 100%; }
        .data th, .data td { border-bottom: 0.5pt solid #d8d8d8; padding: 3.5pt 5pt; text-align: right; vertical-align: top; }
        .data thead th { background-color: #eef6f2; border-bottom: 0.75pt solid #1f9d68; vertical-align: bottom; }
        .data .left { text-align: left; }
        .data tbody th { font-weight: normal; text-align: left; }
        .data tr { page-break-inside: avoid; }
        /* Never leave column headings alone at the foot of a page */
        .data thead tr { page-break-after: avoid; }
        .grades { table-layout: fixed; }
        .grades th { word-wrap: break-word; }
        .tiles { width: 100%; margin: 4pt 0 2pt; }
        .tiles td { border: 0.5pt solid #d8d8d8; padding: 6pt 8pt; }
        .tiles .figure { display: block; font-size: 14pt; font-weight: bold; }
        .regraded { background-color: #ddebf7; }
        .review { background-color: #fff2cc; }
        .pass { color: #14734b; font-weight: bold; }
        .footer { position: fixed; left: 0; right: 0; bottom: -26pt; font-size: 7pt; color: #666; }
    </style>
</head>
<body>
    <div class="footer">{{ $class->name }} ({{ $class->code }}) · Confidential: contains student records</div>

    <div class="brand">Certicode Labs</div>
    <h1>Class report: {{ $class->name }}</h1>
    <table class="facts" style="margin-top: 6pt">
        <tr>
            <td><span class="muted">Class code</span> {{ $class->code }}</td>
            <td><span class="muted">Instructor</span> {{ $class->instructor->name ?? 'Unassigned' }}</td>
            <td><span class="muted">Period</span> {{ $report->period() }}</td>
            <td><span class="muted">Generated</span> {{ DisplayTime::format(now()) }} ({{ DisplayTime::zone() ?? 'UTC' }})</td>
        </tr>
    </table>
    @if ($report->hasRange())
        <p class="muted" style="margin-top: 4pt">Covers attempts started and flags raised in this period. Days are in {{ DisplayTime::zone() ?? 'UTC' }} time.</p>
    @endif

    @if (in_array('performance', $report->sections, true))
        <h2>{{ ClassReport::SECTIONS['performance'] }}</h2>
        <table class="tiles">
            <tr>
                <td><span class="figure">{{ $summary['students'] }}</span>Students enrolled</td>
                <td><span class="figure">{{ $summary['labs'] }}</span>Labs in the class</td>
                <td><span class="figure">{{ $summary['submitted'] }} of {{ $summary['students'] * $summary['labs'] }}</span>Labs submitted, all students</td>
                <td><span class="figure">{{ $pct($summary['average']) }}</span>Average submitted grade</td>
                <td><span class="figure">{{ $summary['passed'] }}</span>Labs passed, at {{ $gradebook->labPassScore }}% or more</td>
                @if ($summary['eligible'] !== null)
                    <td><span class="figure">{{ $summary['eligible'] }}</span>Students eligible for the certificate</td>
                @endif
            </tr>
        </table>
        <p class="muted">A student's grade on a lab is their best submitted attempt, with regrades and deductions applied.@if ($summary['review']) {{ $summary['review'] }} {{ $summary['review'] === 1 ? 'grade is' : 'grades are' }} provisional and {{ $summary['review'] === 1 ? 'waits' : 'wait' }} for the instructor's review.@endif</p>

        @if (! $hasGrades)
            <p>{{ $gradebook->labs->isEmpty() ? 'This class has no labs yet.' : 'No students are enrolled in this class yet.' }}</p>
        @else
            <h3>By lab</h3>
            <table class="data">
                <thead>
                    <tr><th class="left" style="width: 40%">Lab</th><th>Submitted</th><th>Average</th><th>Highest</th><th>Lowest</th><th>Passed</th><th>To review</th></tr>
                </thead>
                <tbody>
                    @foreach ($report->labStats as $row)
                        <tr>
                            <th>{{ $row['lab']->title }}</th>
                            <td>{{ $row['submitted'] }} of {{ $summary['students'] }}</td>
                            <td>{{ $pct($row['average']) }}</td>
                            <td>{{ $pct($row['highest']) }}</td>
                            <td>{{ $pct($row['lowest']) }}</td>
                            <td>{{ $row['passed'] }}</td>
                            <td>{{ $row['review'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <h3>By student</h3>
            <table class="data">
                <thead>
                    <tr>
                        <th class="left" style="width: 40%">Student</th><th>Submitted</th><th>Passed</th><th>Average of submitted</th>
                        @unless ($report->hasRange())
                            <th>Average of all labs</th><th>Certificate</th>
                        @endunless
                    </tr>
                </thead>
                <tbody>
                    @foreach ($report->studentStats as $row)
                        <tr>
                            <th>{{ $row['student']->name }}<br><span class="muted">{{ $row['student']->email }}</span></th>
                            <td>{{ $row['submitted'] }} of {{ $summary['labs'] }}</td>
                            <td>{{ $row['passed'] }}</td>
                            <td>{{ $pct($row['average']) }}</td>
                            @unless ($report->hasRange())
                                <td>{{ $pct($row['overall']) }}</td>
                                <td>{{ $row['meets'] ? 'Eligible' : 'Not yet' }}</td>
                            @endunless
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @unless ($report->hasRange())
                <p class="muted" style="margin-top: 4pt">The average of all labs counts a lab without a grade as 0. The certificate needs {{ $gradebook->threshold }}% of labs passed and every lab submitted.</p>
            @endunless
        @endif
    @endif

    @if (in_array('grades', $report->sections, true))
        <h2>{{ ClassReport::SECTIONS['grades'] }}</h2>
        @if (! $hasGrades)
            <p>{{ $gradebook->labs->isEmpty() ? 'This class has no labs yet.' : 'No students are enrolled in this class yet.' }}</p>
        @else
            <p class="muted">Green: passed, at {{ $gradebook->labPassScore }}% or more. Blue cell: regraded by an instructor. Yellow cell: provisional, waiting for review. Dash: no attempt{{ $report->hasRange() ? ' in this period' : '' }}.</p>
            @foreach ($gradebook->labs->chunk(ClassReport::LABS_PER_TABLE) as $labs)
                {{-- The name column is two labs wide. A short last table keeps the column widths of the ones above. --}}
                @php $columns = $labs->count() + 2; @endphp
                <table class="data grades" style="margin-bottom: 12pt; width: {{ round($columns / (min(ClassReport::LABS_PER_TABLE, $gradebook->labs->count()) + 2) * 100, 2) }}%">
                    <thead>
                        <tr>
                            <th class="left" style="width: {{ round(200 / $columns, 2) }}%">Student</th>
                            @foreach ($labs as $lab)
                                <th>{{ $lab->title }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($gradebook->rows as $row)
                            <tr>
                                <th>{{ $row['student']->name }}</th>
                                @foreach ($labs as $lab)
                                    @php $cell = $row['cells'][$lab->id]; @endphp
                                    <td class="{{ $cell['overridden'] ? 'regraded' : ($cell['state'] === ClassGradebook::REVIEW ? 'review' : '') }}">
                                        @if ($cell['score'] !== null)
                                            <span class="{{ $cell['state'] === ClassGradebook::GRADED && $cell['score'] >= $gradebook->labPassScore ? 'pass' : '' }}">{{ $pct($cell['score']) }}</span>
                                        @else
                                            <span class="muted">{{ ClassGradebook::STATE_LABELS[$cell['state']] ?: '–' }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endforeach

            @if ($gradebook->hasRegrades())
                <h3>Regrades</h3>
                <table class="data">
                    <thead>
                        <tr><th class="left">Student</th><th class="left">Lab</th><th>Grade</th><th>AI score</th><th class="left">Regraded by</th><th class="left">Date</th><th class="left" style="width: 30%">Reason</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($gradebook->rows as $row)
                            @foreach ($gradebook->labs as $lab)
                                @php $cell = $row['cells'][$lab->id]; @endphp
                                @if ($cell['regrade'])
                                    <tr>
                                        <th>{{ $row['student']->name }}</th>
                                        <td class="left">{{ $lab->title }}</td>
                                        <td>{{ $pct($cell['score']) }}</td>
                                        <td>{{ $pct($cell['ai_score']) }}</td>
                                        <td class="left">{{ $cell['regrade']['by'] }}</td>
                                        <td class="left">{{ $cell['regrade']['at'] ? DisplayTime::format($cell['regrade']['at'], true) : '–' }}</td>
                                        <td class="left">{{ $cell['regrade']['reason'] ?: '–' }}</td>
                                    </tr>
                                @endif
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif
    @endif

    @if ($proctoring !== null)
        <h2>{{ ClassReport::SECTIONS['proctoring'] }}</h2>
        <table class="tiles">
            <tr>
                <td><span class="figure">{{ $proctoring['total'] }}</span>Integrity flags</td>
                <td><span class="figure">{{ $proctoring['high'] }}</span>High severity</td>
                <td><span class="figure">{{ $proctoring['open'] }}</span>Not resolved yet</td>
                <td><span class="figure">{{ $proctoring['students_flagged'] }} of {{ $summary['students'] }}</span>Students with a flag</td>
                <td><span class="figure">{{ $proctoring['stopped'] }}</span>Attempts stopped</td>
                <td><span class="figure">{{ $points($proctoring['deducted']) }}</span>Points deducted</td>
            </tr>
        </table>
        <p class="muted">A flag marks something to review. It is not proof of misconduct. Resolved flags are deleted after {{ config('app.anomaly_retention_days') }} days, so older ones are not counted here.</p>

        @if ($proctoring['total'] === 0)
            <p>No integrity flags{{ $report->hasRange() ? ' in this period' : '' }}.</p>
        @else
            @foreach ([['By type', 'Flag', 'types', fn ($row) => $typeLabel($row['type'])], ['By lab', 'Lab', 'labs', fn ($row) => $row['lab']->title]] as [$heading, $column, $key, $label])
                <h3>{{ $heading }}</h3>
                <table class="data">
                    <thead>
                        <tr><th class="left" style="width: 40%">{{ $column }}</th><th>Flags</th><th>High</th><th>Medium</th><th>Low</th><th>Not resolved</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($proctoring[$key] as $row)
                            <tr>
                                <th>{{ $label($row) }}</th>
                                <td>{{ $row['total'] }}</td>
                                <td>{{ $row['high'] }}</td>
                                <td>{{ $row['medium'] }}</td>
                                <td>{{ $row['low'] }}</td>
                                <td>{{ $row['open'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endforeach
        @endif

        @if ($proctoring['total'] || $proctoring['stopped'] || $proctoring['deducted'])
            <h3>By student</h3>
            <table class="data">
                <thead>
                    <tr><th class="left" style="width: 30%">Student</th><th>Flags</th><th>High</th><th>Medium</th><th>Low</th><th>Not resolved</th><th>Attempts stopped</th><th>Points deducted</th></tr>
                </thead>
                <tbody>
                    @foreach ($proctoring['students'] as $row)
                        <tr>
                            <th>{{ $row['student']->name }}</th>
                            <td>{{ $row['total'] }}</td>
                            <td>{{ $row['high'] }}</td>
                            <td>{{ $row['medium'] }}</td>
                            <td>{{ $row['low'] }}</td>
                            <td>{{ $row['open'] }}</td>
                            <td>{{ $row['stopped'] }}</td>
                            <td>{{ $points($row['deducted']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endif
</body>
</html>
