<?php

use App\Http\Controllers\Admin\CompetencyController;
use App\Http\Controllers\Admin\InstructorRequestController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SystemSettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AnomalySnapshotController;
use App\Http\Controllers\Api\LabSessionController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\CameraCheckPictureController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\ClassController;
use App\Http\Controllers\ClassReportController;
use App\Http\Controllers\ClassToolController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FaceEnrollmentController;
use App\Http\Controllers\GradebookController;
use App\Http\Controllers\InstructorMonitoringController;
use App\Http\Controllers\LabAttemptController;
use App\Http\Controllers\LaboratoryController;
use App\Http\Controllers\LabTeamController;
use App\Http\Controllers\LabTeamPickController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StudentProfileController;
use App\Models\User;
use App\Support\NotificationFeed;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// High-performance cached favicon routes
Route::get('/favicon.ico', function () {
    return response()->file(public_path('favicon.ico'), [
        'Content-Type' => 'image/x-icon',
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
})->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class]);

Route::get('/favicon.svg', function () {
    return response()->file(public_path('favicon.svg'), [
        'Content-Type' => 'image/svg+xml',
        'Cache-Control' => 'public, max-age=31536000, immutable',
    ]);
})->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class]);

// Diagnostic Health Check for Serverless & Monitoring (bypasses session/cookie middleware)
Route::get('/health-check', function () {
    $dbOk = false;
    $dbError = null;
    $sampleTables = [];
    try {
        DB::connection()->getPdo();
        $dbOk = true;
        if (config('database.default') === 'pgsql') {
            $tables = DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' LIMIT 5");
            $sampleTables = array_column($tables, 'table_name');
        }
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }

    return response()->json([
        'status' => $dbOk ? 'healthy' : 'degraded',
        'php_version' => PHP_VERSION,
        'app_key_configured' => ! empty(config('app.key')),
        'db_connection' => config('database.default'),
        'db_connected' => $dbOk,
        'db_error' => $dbError,
        'sample_tables' => $sampleTables,
        'storage_writable' => is_writable(storage_path()),
        'storage_path' => storage_path(),
        'session_driver' => config('session.driver'),
        'session_lifetime' => config('session.lifetime'),
    ]);
})->withoutMiddleware([
    EncryptCookies::class,
    StartSession::class,
    ShareErrorsFromSession::class,
    VerifyCsrfToken::class,
]);

Route::get('/', function () {
    return view('welcome');
});

// Public Certificate Verification
Route::get('/verify-certificate/{code}', [CertificateController::class, 'verify'])->name('certificates.verify');

// Legal pages
Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');
Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/cookies', [LegalController::class, 'cookies'])->name('legal.cookies');

Route::middleware('auth')->group(function () {
    Route::get('/legal/accept', [LegalController::class, 'showAcceptance'])->name('legal.accept.show');
    Route::post('/legal/accept', [LegalController::class, 'accept'])->name('legal.accept.store');
    Route::post('/legal/monitoring-consent', [LegalController::class, 'grantMonitoring'])->name('legal.monitoring.store');
    Route::delete('/legal/monitoring-consent', [LegalController::class, 'withdrawMonitoring'])->name('legal.monitoring.destroy');
});

// Public Google Authentication Mock
Route::get('/auth/google', [LoginController::class, 'redirectToGoogle'])->name('auth.google');
Route::post('/auth/google/email', [LoginController::class, 'submitGoogleEmail'])->name('auth.google.email')->middleware('throttle:auth-mail');
Route::get('/auth/google/verify', [LoginController::class, 'showGoogleVerify'])->name('auth.google.verify');
Route::post('/auth/google/callback', [LoginController::class, 'handleGoogleCallback'])->name('auth.google.callback')->middleware('throttle:code-verify');
Route::get('/auth/google/password', [LoginController::class, 'showGooglePassword'])->name('auth.google.password');
Route::post('/auth/google/password', [LoginController::class, 'handleGooglePassword'])->name('auth.google.password.submit')->middleware('throttle:login');
Route::post('/auth/google/forgot-password', [LoginController::class, 'sendGoogleResetLink'])->name('auth.google.forgot')->middleware('throttle:auth-mail');

// Password Reset Routes
Route::get('/forgot-password', [LoginController::class, 'showForgotPasswordForm'])->name('password.request');
Route::post('/forgot-password', [LoginController::class, 'sendResetLinkEmail'])->name('password.email')->middleware('throttle:auth-mail');
Route::get('/reset-password/{token}', [LoginController::class, 'showResetPasswordForm'])->name('password.reset');
Route::post('/reset-password', [LoginController::class, 'resetPassword'])->name('password.update')->middleware('throttle:code-verify');

// Public GitHub Authentication Mock (Local Fallback)
Route::get('/auth/github', [LoginController::class, 'redirectToGithub'])->name('auth.github');
Route::post('/auth/github/callback', [LoginController::class, 'handleGithubCallback'])->name('auth.github.callback');

// Production OAuth Routes (Laravel Socialite)
Route::get('/auth/{provider}/redirect', [LoginController::class, 'redirectToProvider'])->name('auth.provider.redirect');
Route::get('/auth/{provider}/callback', [LoginController::class, 'handleProviderCallback'])->name('auth.provider.callback');

// Authentication Routes
Route::get('/register', [RegisterController::class, 'show'])->name('register.show');
Route::post('/register', [RegisterController::class, 'store'])->name('register.store')->middleware('throttle:register');

Route::get('/login', [LoginController::class, 'show'])->name('login');
Route::post('/login', [LoginController::class, 'store'])->name('login.store')->middleware('throttle:login');

Route::post('/logout', LogoutController::class)->name('logout')->middleware('auth');

// Face enrollment: where EnsureFaceEnrolled sends a student who has never scanned their face
Route::middleware(['auth', 'legal.accepted'])->group(function () {
    Route::get('/face-enrollment', [FaceEnrollmentController::class, 'show'])->name('face-enrollment.show');
    Route::post('/face-enrollment/challenge', [FaceEnrollmentController::class, 'challenge'])->name('face-enrollment.challenge')->middleware('throttle:20,1');
    Route::post('/face-enrollment', [FaceEnrollmentController::class, 'store'])->name('face-enrollment.store')->middleware('throttle:10,1');
    Route::post('/face-enrollment/skip', [FaceEnrollmentController::class, 'skip'])->name('face-enrollment.skip');
    Route::delete('/face-enrollment', [FaceEnrollmentController::class, 'destroy'])->name('face-enrollment.destroy')->middleware('throttle:5,1');
});

// Protected Routes
Route::middleware(['auth', 'legal.accepted', 'face.enrolled'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'show'])->name('dashboard');
    Route::get('/dashboard/sections', [DashboardController::class, 'sections'])->name('dashboard.sections');

    // Settings & Account preferences
    Route::get('/settings', [SettingsController::class, 'show'])->name('settings.show');
    Route::put('/settings/profile', [SettingsController::class, 'updateProfile'])->name('settings.profile.update');
    Route::put('/settings/password', [SettingsController::class, 'updatePassword'])->name('settings.password.update');
    Route::post('/settings/notifications', [SettingsController::class, 'updateNotifications'])->name('settings.notifications.update');
    Route::put('/settings/date-time', [SettingsController::class, 'updateDateTime'])->name('settings.datetime.update');
    Route::post('/settings/sessions/sign-out-others', [SettingsController::class, 'signOutOtherSessions'])->name('settings.sessions.signout')->middleware('throttle:10,1');
    Route::get('/settings/export', [SettingsController::class, 'exportData'])->name('settings.export')->middleware('throttle:3,10');
    Route::delete('/settings/account', [SettingsController::class, 'destroyAccount'])->name('settings.account.destroy')->middleware('throttle:5,1');
    Route::post('/settings/gmail/connect', [SettingsController::class, 'sendGmailCode'])->name('settings.gmail.connect')->middleware('throttle:auth-mail');
    Route::post('/settings/gmail/verify', [SettingsController::class, 'verifyGmailCode'])->name('settings.gmail.verify')->middleware('throttle:code-verify');
    Route::post('/settings/gmail/disconnect', [SettingsController::class, 'disconnectGmail'])->name('settings.gmail.disconnect')->middleware('throttle:5,1');
    Route::post('/settings/github/disconnect', [SettingsController::class, 'disconnectGithub'])->name('settings.github.disconnect');

    // Certificates
    Route::post('/classes/{class_id}/claim-certificate', [CertificateController::class, 'claim'])->name('classes.claim-certificate');
    Route::get('/certificates/{id}', [CertificateController::class, 'show'])->name('certificates.show');

    // Class tools in the instructor's menu: pick a class, then its monitoring, gradebook or reports
    Route::get('/monitoring', ClassToolController::class)->defaults('tool', 'monitoring')->name('monitoring.index');
    Route::get('/gradebook', ClassToolController::class)->defaults('tool', 'gradebook')->name('gradebook.index');
    Route::get('/reports', ClassToolController::class)->defaults('tool', 'reports')->name('reports.index');

    // Classes & Module management (NetAcad inspired)
    Route::resource('classes', ClassController::class);
    Route::get('/classes/{class_id}/card-image', [ClassController::class, 'cardImage'])->name('classes.card-image');
    Route::get('/classes/{class_id}/telemetry', [ClassController::class, 'telemetry'])->name('classes.telemetry');
    Route::get('/classes/{class_id}/gradebook', [GradebookController::class, 'show'])->name('classes.gradebook');
    Route::get('/classes/{class_id}/gradebook/export', [GradebookController::class, 'export'])->name('classes.gradebook.export')->middleware('throttle:10,1');
    Route::get('/classes/{class_id}/report', [ClassReportController::class, 'show'])->name('classes.report');
    Route::get('/classes/{class_id}/report/download', [ClassReportController::class, 'download'])->name('classes.report.download')->middleware('throttle:10,1');
    Route::get('/sessions/{id}/telemetry-timeline', [ClassController::class, 'telemetryTimeline'])->name('sessions.telemetry-timeline');
    Route::get('/integrity-flags', [ClassController::class, 'integrityFlags'])->name('anomalies.index');
    Route::post('/anomalies/{id}/resolve', [ClassController::class, 'resolveAnomaly'])->name('anomalies.resolve');
    Route::post('/classes/{class_id}/anomalies/resolve', [ClassController::class, 'resolveAnomalies'])->name('classes.anomalies.resolve');
    Route::get('/anomalies/{id}/snapshot', AnomalySnapshotController::class)->name('anomalies.snapshot');
    Route::get('/camera-checks/{id}/picture', CameraCheckPictureController::class)->name('camera-checks.picture');
    // Class roster: students enter a class only by being on it
    Route::post('/classes/{id}/students', [ClassController::class, 'addStudent'])->name('classes.students.add');
    Route::post('/classes/{id}/students/import', [ClassController::class, 'importStudents'])->name('classes.students.import');
    Route::delete('/classes/{id}/students/{student_id}', [ClassController::class, 'removeStudent'])->name('classes.students.remove');
    Route::delete('/classes/{id}/pending-students/{pending_id}', [ClassController::class, 'removePendingStudent'])->name('classes.pending-students.remove');

    // Modules routing
    Route::get('/classes/{class_id}/modules/create', [ClassController::class, 'createModule'])->name('modules.create');
    Route::post('/classes/{class_id}/modules', [ClassController::class, 'storeModule'])->name('modules.store');
    Route::post('/classes/{class_id}/modules/attachment-uploads', [ClassController::class, 'attachmentUpload'])->name('modules.attachment-uploads');
    Route::get('/classes/{class_id}/modules/{module_id}', [ClassController::class, 'showModule'])->name('modules.show');
    Route::get('/classes/{class_id}/modules/{module_id}/edit', [ClassController::class, 'editModule'])->name('modules.edit');
    Route::put('/classes/{class_id}/modules/{module_id}', [ClassController::class, 'updateModule'])->name('modules.update');
    Route::delete('/classes/{class_id}/modules/{module_id}', [ClassController::class, 'destroyModule'])->name('modules.destroy');
    Route::get('/attachments/{id}/download', [ClassController::class, 'downloadAttachment'])->name('attachments.download');

    // Laboratory (Coding Challenge) CRUD & Workspace sessions
    Route::resource('laboratories', LaboratoryController::class)->except(['index', 'create']);
    Route::get('/classes/{class_id}/laboratories/create', [LaboratoryController::class, 'create'])->name('laboratories.create');
    Route::get('/laboratories/{id}/starter-files/download', [LabAttemptController::class, 'downloadStarterFiles'])->name('laboratories.starter-files.download');
    Route::post('/laboratories/{id}/start', [LabAttemptController::class, 'startSession'])->name('laboratories.start');
    Route::get('/sessions/{id}', [LabAttemptController::class, 'showWorkspace'])->name('sessions.show');
    Route::post('/sessions/{id}/complete', [LabAttemptController::class, 'completeSession'])->name('sessions.complete');

    // Group lab teams, formed by the instructor or at random
    Route::get('/laboratories/{id}/teams', [LabTeamController::class, 'index'])->name('laboratories.teams.index');
    Route::post('/laboratories/{id}/teams', [LabTeamController::class, 'store'])->name('laboratories.teams.store');
    Route::put('/laboratories/{id}/teams/{team}', [LabTeamController::class, 'update'])->name('laboratories.teams.update');
    Route::delete('/laboratories/{id}/teams/{team}', [LabTeamController::class, 'destroy'])->name('laboratories.teams.destroy');
    Route::post('/laboratories/{id}/teams/randomize', [LabTeamController::class, 'randomize'])->name('laboratories.teams.randomize');
    Route::put('/laboratories/{id}/teams/{team}/leader', [LabTeamController::class, 'setLeader'])->name('laboratories.teams.leader');

    // Group lab teams, formed by the students
    Route::post('/laboratories/{id}/my-team', [LabTeamPickController::class, 'store'])->name('laboratories.my-team.store');
    Route::delete('/laboratories/{id}/my-team', [LabTeamPickController::class, 'destroy'])->name('laboratories.my-team.destroy');
    // The team's leader, on any group lab: the leader hands over, teammates vote
    Route::post('/laboratories/{id}/my-team/leader', [LabTeamPickController::class, 'chooseLeader'])->name('laboratories.my-team.leader');

    // Live Lab Lifecycle Controls (Feature 9)
    Route::post('/laboratories/{id}/open-live', [LaboratoryController::class, 'openLive'])->name('laboratories.open-live');
    Route::post('/laboratories/{id}/end-live', [LaboratoryController::class, 'endLive'])->name('laboratories.end-live');
    Route::post('/laboratories/{id}/reopen-live', [LaboratoryController::class, 'reopenLive'])->name('laboratories.reopen-live');

    // Instructor Live Monitoring & Lifecycle Controls (Features 6 & 7)
    Route::post('/classes/{id}/end', [ClassController::class, 'endClass'])->name('classes.end');
    Route::post('/instructor/sessions/{id}/end', [ClassController::class, 'endSession'])->name('instructor.sessions.end');
    Route::post('/instructor/sessions/{id}/reopen', [ClassController::class, 'reopenSession'])->name('instructor.sessions.reopen');
    Route::get('/laboratories/{id}/monitoring', [InstructorMonitoringController::class, 'show'])->name('instructor.monitoring.show');
    Route::get('/laboratories/{id}/monitoring/data', [InstructorMonitoringController::class, 'streamData'])->name('instructor.monitoring.data');
    Route::get('/laboratories/{id}/monitoring/plagiarism', [InstructorMonitoringController::class, 'checkPlagiarism'])->name('instructor.monitoring.plagiarism');
    Route::post('/instructor/sessions/{id}/override-grade', [InstructorMonitoringController::class, 'overrideGrade'])->name('instructor.sessions.override-grade');
    Route::post('/instructor/sessions/{id}/anomaly-stop', [InstructorMonitoringController::class, 'stopForAnomalies'])->name('instructor.sessions.anomaly-stop');
    Route::post('/instructor/sessions/{id}/anomaly-deduction', [InstructorMonitoringController::class, 'deductForAnomalies'])->name('instructor.sessions.anomaly-deduction');
    Route::post('/instructor/sessions/{id}/anomaly-pause', [InstructorMonitoringController::class, 'pauseForAnomalies'])->name('instructor.sessions.anomaly-pause');
    Route::post('/instructor/sessions/{id}/anomaly-resume', [InstructorMonitoringController::class, 'resumeFromPause'])->name('instructor.sessions.anomaly-resume');
    Route::get('/instructor/sessions/{id}/files', [InstructorMonitoringController::class, 'sessionFiles'])->name('instructor.sessions.files');
    Route::get('/instructor/sessions/{id}/files/download/{file?}', [InstructorMonitoringController::class, 'downloadSessionFiles'])->whereNumber('file')->name('instructor.sessions.files.download');

    // Student Profiles & Directory CRUD
    // The student directory became Admin > Users; keep the old address working
    Route::get('/students', fn () => redirect()->route('admin.users.index', ['role' => 'student']))->middleware('admin')->name('students.index');
    Route::get('/profiles/{id}/edit', [StudentProfileController::class, 'edit'])->name('profiles.edit');
    Route::put('/profiles/{id}', [StudentProfileController::class, 'update'])->name('profiles.update');
    Route::delete('/profiles/{id}', [StudentProfileController::class, 'destroy'])->name('profiles.destroy');

    // Admin: review instructor access requests
    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/instructor-requests', [InstructorRequestController::class, 'index'])->name('instructor-requests.index');
        Route::post('/instructor-requests/{user}/approve', [InstructorRequestController::class, 'approve'])->name('instructor-requests.approve');
        Route::post('/instructor-requests/{user}/decline', [InstructorRequestController::class, 'decline'])->name('instructor-requests.decline');

        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::patch('/users/{user}/role', [UserController::class, 'updateRole'])->name('users.role');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');

        Route::get('/competencies', [CompetencyController::class, 'index'])->name('competencies.index');
        Route::post('/competencies', [CompetencyController::class, 'store'])->name('competencies.store');
        Route::put('/competencies/{competency}', [CompetencyController::class, 'update'])->name('competencies.update');
        Route::delete('/competencies/{competency}', [CompetencyController::class, 'destroy'])->name('competencies.destroy');

        Route::get('/system', [SystemSettingsController::class, 'edit'])->name('system.edit');
        Route::put('/system', [SystemSettingsController::class, 'update'])->name('system.update');

        Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/export/{type}', [ReportController::class, 'export'])->name('reports.export');
    });

    // Global Search
    Route::get('/search', [SearchController::class, 'search'])->name('search');

    // Notifications
    Route::get('/notifications/fetch', function () {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user) {
            return response()->json(['unreadCount' => 0, 'notifications' => []]);
        }

        $cacheKey = "user_notifs_{$user->id}";
        $data = Cache::remember($cacheKey, 15, fn () => NotificationFeed::for($user));

        return response()->json($data)
            ->header('Cache-Control', 'private, max-age=15');
    })->name('notifications.fetch');

    Route::post('/notifications/mark-as-read', function () {
        /** @var User|null $user */
        $user = auth()->user();
        if ($user) {
            $user->unreadNotifications->markAsRead();
            NotificationFeed::forget($user);

            return response()->json(['status' => 'success'] + NotificationFeed::for($user));
        }

        return response()->json(['status' => 'success', 'unreadCount' => 0, 'readCount' => 0, 'notifications' => []]);
    })->name('notifications.mark-as-read');

    // Only read notifications can go: an unread id in the list is left alone, not an error,
    // because it may have arrived in another tab after this one rendered
    Route::post('/notifications/delete-read', function (Request $request) {
        $validated = $request->validate([
            'all' => ['sometimes', 'boolean'],
            'ids' => ['sometimes', 'array', 'max:100'],
            'ids.*' => ['uuid'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $notifications = $user->readNotifications();
        if (! ($validated['all'] ?? false)) {
            $notifications->whereIn('id', $validated['ids'] ?? []);
        }
        $notifications->delete();
        NotificationFeed::forget($user);

        return response()->json(['status' => 'success'] + NotificationFeed::for($user));
    })->name('notifications.delete-read');
});

// V1 lab routes. Called from the lab page in the browser (session cookie) and, on Vercel, by the
// VS Code extension too: its /api/v1/... requests arrive here because Vercel strips the "/api"
// prefix of the api/index.php function. Session routes therefore accept the extension's session
// token or a signed-in user (lab.session); lab-level routes require login.
// CSRF-exempt for client-side API & webcam verification; the session cookie is SameSite=Lax.
Route::prefix('v1')->withoutMiddleware([
    ValidateCsrfToken::class,
    VerifyCsrfToken::class,
])->group(function () {
    Route::middleware('auth')->group(function () {
        Route::post('/labs/{labId}/verify-camera', [LabSessionController::class, 'verifyCameraLab']);
        Route::post('/labs/{labId}/face-challenge', [LabSessionController::class, 'faceChallenge'])->middleware('throttle:20,1');
        Route::post('/labs/{labId}/start', [LabSessionController::class, 'startSession']);
        Route::post('/labs/{labId}/open-live', [LabSessionController::class, 'openLive']);
        Route::post('/labs/{labId}/end-live', [LabSessionController::class, 'endLive']);
        Route::post('/labs/{labId}/reopen-live', [LabSessionController::class, 'reopenLive']);
    });

    Route::middleware(['extension.supported', 'lab.session'])->group(function () {
        Route::post('/sessions/{sessionId}/verify-camera', [LabSessionController::class, 'verifyCamera']);
        Route::post('/sessions/{sessionId}/face-match', [LabSessionController::class, 'faceMatch'])->middleware('throttle:10,1');
        Route::post('/sessions/{sessionId}/telemetry', [LabSessionController::class, 'submitTelemetry']);
        Route::post('/sessions/{sessionId}/ping', [LabSessionController::class, 'pingSession']);
        Route::post('/sessions/{sessionId}/vscode-disconnect', [LabSessionController::class, 'vscodeDisconnect']);
        Route::get('/sessions/{sessionId}', [LabSessionController::class, 'getSession']);
        Route::post('/sessions/{sessionId}/check-progress', [LabSessionController::class, 'checkProgress'])->middleware('throttle:lab-grade');
        Route::post('/sessions/{sessionId}/submit', [LabSessionController::class, 'submitSession'])->middleware('throttle:lab-grade');
        Route::post('/sessions/{sessionId}/github-contributions', [LabSessionController::class, 'syncGithubContributions']);
        Route::post('/sessions/{sessionId}/diff', [LabSessionController::class, 'recordDiff']);
        Route::get('/sessions/{sessionId}/chat', [LabSessionController::class, 'getChats']);
        Route::post('/sessions/{sessionId}/chat', [LabSessionController::class, 'sendChat']);
        Route::get('/sessions/{sessionId}/leaderboard', [LabSessionController::class, 'getLeaderboard']);
        Route::post('/sessions/{sessionId}/broadcasting/auth', [LabSessionController::class, 'authorizeBroadcast']);
        Route::post('/sessions/{sessionId}/end', [LabSessionController::class, 'endSession']);
        Route::post('/sessions/{sessionId}/reopen', [LabSessionController::class, 'reopenSession']);
        Route::post('/sessions/{sessionId}/leader', [LabSessionController::class, 'chooseLeader']);
        Route::get('/sessions/{sessionId}/team-doc', [LabSessionController::class, 'teamDoc']);
        Route::get('/sessions/{sessionId}/team-doc/updates', [LabSessionController::class, 'teamDocUpdates']);
        Route::post('/sessions/{sessionId}/team-doc/updates', [LabSessionController::class, 'storeTeamDocUpdate']);
    });
});

// Scheduled tick: Vercel calls /api/cron/tick, which reaches Laravel as /cron/tick
Route::get('/cron/tick', CronController::class);
