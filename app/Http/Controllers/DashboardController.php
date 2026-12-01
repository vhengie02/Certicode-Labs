<?php

namespace App\Http\Controllers;

use App\Models\Anomaly;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\ExtensionDownload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The dashboard loads in two steps so the page appears at once: `show` renders the frame
 * with skeleton placeholders (no data queries), then the browser fetches `sections`,
 * which runs the queries and returns the finished HTML.
 */
class DashboardController extends Controller
{
    public function show(Request $request)
    {
        return view('dashboard', ['isNew' => $this->hasNotStarted($request->user())]);
    }

    /**
     * True until the account has done anything, so the greeting says "Welcome", not "Welcome back".
     * One cheap existence check; the full checklist is built in sections().
     */
    private function hasNotStarted(User $user): bool
    {
        return match ($user->role) {
            'admin' => false,
            'instructor' => ! $user->instructedClasses()->exists(),
            default => ! $user->classes()->exists() && ! $user->labSessions()->exists(),
        };
    }

    public function sections(Request $request)
    {
        // It's a fragment; opened directly it would render without the app layout
        if (! $request->ajax()) {
            return redirect()->route('dashboard');
        }

        /** @var User $user */
        $user = $request->user();
        $data = Cache::store('file')->remember(
            "user_dashboard_sections_v5_{$user->id}_{$user->role}",
            30,
            fn () => match ($user->role) {
                'admin' => $this->adminData(),
                'instructor' => $this->instructorData($user),
                default => $this->studentData($user),
            }
        );

        return response()
            ->view('dashboard.sections', ['role' => $user->role] + $data)
            ->header('Cache-Control', 'private, no-store');
    }

    private function studentData(User $user): array
    {
        // Close timed-out or silent sessions first, so "Continue" never offers a lab that can't resume
        LabSession::autoExpireStaleSessions(userId: $user->id);

        $classCount = $user->classes()->count();
        $hasCompletedLab = $user->labSessions()->where('status', 'completed')->exists();

        return [
            // Shown in the panel header, next to the labs they lead to
            'classCount' => $classCount,
            // Getting-started steps tick themselves off from real activity
            'setup' => [
                ['title' => 'Get on a class roster', 'body' => "Your instructor adds you to their class with your account email, {$user->email}. Ask them if a class is missing.", 'done' => $classCount > 0, 'action' => 'Open my classes', 'href' => route('classes.index')],
                ['title' => 'Install the VS Code extension', 'body' => 'Labs run inside VS Code. Install the Certicode extension and sign in with this account.', 'done' => $user->labSessions()->exists(), 'action' => 'Download the extension', 'href' => ExtensionDownload::url(), 'download' => ExtensionDownload::filename()],
                ['title' => 'Take your first lab', 'body' => 'Start a lab from your class. Your camera is checked while you work, and your code is graded when you submit.', 'done' => $hasCompletedLab, 'action' => 'Open my classes', 'href' => route('classes.index')],
            ],
            'inProgress' => $user->labSessions()
                ->where('status', 'in_progress')
                ->with('laboratory:id,title,module_id', 'laboratory.module:id,class_id', 'laboratory.module.schoolClass:id,name')
                ->latest('started_at')
                ->take(4)
                ->get(['id', 'lab_id', 'started_at', 'status']),
            'certificates' => $user->certificates()->with('schoolClass:id,name')->latest('issued_at')->get(),
        ];
    }

    private function instructorData(User $user): array
    {
        $classIds = $user->instructedClasses()->pluck('id');
        // Booleans are written as SQL literals: the pgsql connection emulates prepares (needed
        // behind Supabase's pooler), which sends `false` as 0, and Postgres rejects boolean = 0.
        $ownSessions = fn ($q) => $q->whereHas('laboratory.module', fn ($m) => $m->whereIn('class_id', $classIds));

        $ownLabs = Laboratory::whereHas('module', fn ($m) => $m->whereIn('class_id', $classIds));
        $classHref = $classIds->isNotEmpty() ? route('classes.show', $classIds->first()) : route('classes.create');

        // Attempts with code to read; only the columns the panel shows, not the code itself
        $latestSubmissions = LabSession::whereIn('lab_id', (clone $ownLabs)->select('id'))
            ->where('status', 'completed')
            ->whereNotNull('ended_at')
            ->whereNotNull('submitted_code')
            ->where('submitted_code', '<>', '')
            ->with('user:id,name', 'group:id,name', 'laboratory:id,title,module_id', 'laboratory.module:id,class_id', 'laboratory.module.schoolClass:id,name')
            ->latest('ended_at')
            ->take(6)
            ->get(['id', 'lab_id', 'user_id', 'group_id', 'status', 'ended_at', 'performance_score', 'instructor_grade_override', 'anomaly_deduction']);

        return [
            'setup' => [
                ['title' => 'Create a class', 'body' => 'Give it a name and a pass mark.', 'done' => $classIds->isNotEmpty(), 'action' => 'New class', 'href' => route('classes.create')],
                ['title' => 'Add a module', 'body' => 'Modules are the chapters of your class: readings, files and the labs that go with them.', 'done' => DB::table('modules')->whereIn('class_id', $classIds)->exists(), 'action' => 'Open your class', 'href' => $classHref],
                ['title' => 'Create a lab', 'body' => "Write the task, add starter files and tests, and choose whether it runs live or on the student's own time.", 'done' => (clone $ownLabs)->exists(), 'action' => 'Open your class', 'href' => $classHref],
                ['title' => 'Bring in your students', 'body' => 'Import an Excel student list or add students by email on the class page. Only students on the roster can enter.', 'done' => DB::table('class_student')->whereIn('class_id', $classIds)->where('status', 'enrolled')->exists(), 'action' => 'Open your class', 'href' => $classHref],
                ['title' => 'Run a lab and review it', 'body' => 'Watch sessions on the monitoring page, check integrity flags and adjust grades where needed.', 'done' => LabSession::whereIn('lab_id', (clone $ownLabs)->select('id'))->exists(), 'action' => 'All classes', 'href' => route('classes.index')],
            ],
            // Shown in the panel headers, next to the lists they count
            'activeClassCount' => SchoolClass::whereIn('id', $classIds)->whereNotIn('status', ['completed', 'closed'])->count(),
            'openFlagCount' => Anomaly::whereRaw('resolved = false')->whereHas('labSession', $ownSessions)->count(),
            'latestSubmissions' => $latestSubmissions,
            'submissionAttempts' => $this->attemptNumbersFor($latestSubmissions),
            'recentAnomalies' => Anomaly::withoutSnapshotData()
                ->whereHas('labSession', $ownSessions)
                ->with('labSession:id,lab_id,user_id', 'labSession.user:id,name', 'labSession.laboratory:id,title')
                ->latest()
                ->take(6)
                ->get(),
            'classes' => SchoolClass::whereIn('id', $classIds)
                ->withCount(['students' => fn ($q) => $q->where('class_student.status', 'enrolled')])
                ->latest()
                ->take(5)
                ->get(['id', 'name', 'status', 'scheduled_end_date', 'created_at']),
        ];
    }

    /**
     * Which of the student's attempts at that lab each submission is, keyed by session ID,
     * counted as the lab monitoring page counts them. One query for every student shown.
     *
     * @return array<int, array{number: int, of: int}>
     */
    private function attemptNumbersFor($submissions): array
    {
        if ($submissions->isEmpty()) {
            return [];
        }

        $everyAttempt = LabSession::whereIn('lab_id', $submissions->pluck('lab_id')->unique())
            ->whereIn('user_id', $submissions->pluck('user_id')->unique())
            ->get(['id', 'lab_id', 'user_id']);

        $numbers = [];
        foreach ($everyAttempt->groupBy('lab_id') as $labAttempts) {
            $numbers += InstructorMonitoringController::attemptNumbers($labAttempts);
        }

        return array_intersect_key($numbers, $submissions->keyBy('id')->all());
    }

    private function adminData(): array
    {
        $roles = User::query()->selectRaw('role, count(*) as total')->groupBy('role')->pluck('total', 'role');

        return [
            'stats' => [
                ['label' => 'Students', 'value' => (int) ($roles['student'] ?? 0), 'hint' => 'accounts'],
                ['label' => 'Instructors', 'value' => (int) ($roles['instructor'] ?? 0), 'hint' => 'approved'],
                ['label' => 'Classes', 'value' => SchoolClass::count(), 'hint' => 'all time'],
                ['label' => 'Lab sessions', 'value' => LabSession::count(), 'hint' => 'all time'],
            ],
            'pendingCount' => User::where('role', 'student')->whereNotNull('instructor_requested_at')->count(),
            'pendingRequests' => User::where('role', 'student')
                ->whereNotNull('instructor_requested_at')
                ->oldest('instructor_requested_at')
                ->take(5)
                ->get(['id', 'name', 'email', 'instructor_requested_at']),
        ];
    }
}
