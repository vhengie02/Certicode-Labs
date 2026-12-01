<?php

use App\Models\Anomaly;
use App\Models\FaceEnrollment;
use App\Models\Laboratory;
use App\Models\SchoolClass;
use App\Models\StudentCompetency;
use App\Models\TeamDoc;
use App\Models\TelemetryLog;
use App\Models\User;
use App\Support\FaceScan;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('certicode:make-admin {email}', function (string $email) {
    $user = User::where('email', $email)->first();
    if (! $user) {
        $this->error("No user with email {$email}. Create the account first, then run this again.");

        return 1;
    }

    $user->forceFill(['role' => 'admin', 'instructor_requested_at' => null])->save();
    $this->info("{$user->name} ({$email}) is now an admin and can review instructor requests at /admin/instructor-requests.");

    return 0;
})->purpose('Make an existing user an admin');

Artisan::command('certicode:remove-admin {email} {--role= : student or instructor (default: instructor if they own a class, else student)}', function (string $email) {
    $user = User::where('email', $email)->first();
    if (! $user) {
        $this->error("No user with email {$email}.");

        return 1;
    }
    if ($user->role !== 'admin') {
        $this->error("{$user->name} ({$email}) is not an admin, so nothing changed.");

        return 1;
    }

    $role = $this->option('role');
    if ($role !== null && ! in_array($role, ['student', 'instructor'], true)) {
        $this->error("--role must be student or instructor, not \"{$role}\".");

        return 1;
    }

    // Lock the admin rows so two removals at once can't both pass the last-admin check
    $result = DB::transaction(function () use ($user, $role) {
        $admins = User::where('role', 'admin')->lockForUpdate()->pluck('id');
        if ($admins->count() <= 1) {
            return null;
        }

        // An admin who owns classes stays their instructor, so the classes keep a manager
        $role ??= SchoolClass::where('instructor_id', $user->id)->exists() ? 'instructor' : 'student';
        $user->forceFill(['role' => $role, 'instructor_requested_at' => null])->save();

        return $role;
    });

    if ($result === null) {
        $this->error("{$user->name} ({$email}) is the only admin. Make someone else an admin first with certicode:make-admin.");

        return 1;
    }

    $article = $result === 'instructor' ? 'an' : 'a';
    $this->info("{$user->name} ({$email}) is no longer an admin and is now {$article} {$result}.");

    return 0;
})->purpose('Remove admin rights from a user, keeping their account');

Artisan::command('certicode:close-expired-live-labs', function () {
    $expiredCount = 0;
    $activeLiveLabs = Laboratory::where('availability_mode', 'live')
        ->where('live_status', 'active')
        ->get();

    foreach ($activeLiveLabs as $lab) {
        if ($lab->getRemainingLiveSeconds() <= 0) {
            $lab->closeLive();
            $expiredCount++;
        }
    }

    $this->info("Checked live labs: {$expiredCount} expired live lab(s) closed.");
})->purpose('Check and auto-close expired Live Labs whose countdown reached zero');

Artisan::command('certicode:auto-conclude-expired-classes', function () {
    $expiredClasses = SchoolClass::where('status', '!=', 'completed')
        ->whereNotNull('scheduled_end_date')
        ->where('scheduled_end_date', '<=', now())
        ->get();

    $closedCount = 0;
    foreach ($expiredClasses as $class) {
        $class->concludeAndCertify();
        $closedCount++;
    }

    $this->info("Checked scheduled classes: {$closedCount} expired class(es) auto-concluded.");
})->purpose('Auto-conclude classes whose scheduled end date has arrived and issue e-certificates');

Artisan::command('certicode:refresh-competencies {--dry-run : Report what would change without saving}', function () {
    $dryRun = (bool) $this->option('dry-run');
    $totals = ['created' => 0, 'changed' => 0, 'removed' => 0, 'unchanged' => 0];

    // Every (student, competency) pair that has completed tagged work or a stored score, once
    // each: the first set finds missed credits, the second finds scores left stale by work
    // that was later reopened
    $withWork = DB::table('lab_sessions')
        ->join('laboratory_competency', 'laboratory_competency.laboratory_id', '=', 'lab_sessions.lab_id')
        ->where('lab_sessions.status', 'completed')
        ->whereNotNull('lab_sessions.user_id')
        ->select('lab_sessions.user_id', 'laboratory_competency.competency_id');
    $pairs = DB::table('student_competencies')
        ->select('user_id', 'competency_id')
        ->union($withWork)
        ->get();

    $run = function () use ($pairs, &$totals) {
        foreach ($pairs as $pair) {
            $totals[StudentCompetency::refreshCompetency((int) $pair->user_id, (int) $pair->competency_id)]++;
        }
    };

    if ($dryRun) {
        DB::beginTransaction();
        try {
            $run();
        } finally {
            DB::rollBack();
        }
    } else {
        $run();
    }

    $this->info(($dryRun ? '[dry run, nothing saved] ' : '')
        .'Checked '.$pairs->count()." student/competency pair(s): {$totals['created']} created, {$totals['changed']} changed, "
        ."{$totals['removed']} removed, {$totals['unchanged']} unchanged.");
})->purpose('Recalculate every competency score from completed lab sessions (run once after deploying the competency fix)');

Artisan::command('certicode:expire-old-snapshots', function () {
    $count = Anomaly::expireOldSnapshots();
    $checks = TelemetryLog::expireOldCameraPictures();
    $this->info("Removed the webcam snapshot from {$count} flag(s) and the picture from {$checks} camera check(s) older than "
        .config('app.snapshot_retention_days').' days.');
})->purpose('Remove webcam snapshots from old integrity flags and camera checks, keeping the records');

Artisan::command('certicode:prune-team-docs', function () {
    $count = TeamDoc::pruneEnded();
    $this->info("Removed the shared document of {$count} team attempt(s) that ended.");
})->purpose('Remove the shared documents of team attempts nobody has open any more');

Artisan::command('certicode:prune-face-enrollments', function () {
    $months = FaceEnrollment::RETENTION_MONTHS;
    $cutoff = now()->subMonths($months);

    // Kept while the student signs in; a student who never signed in since face scans began
    // counts from when they enrolled
    $stale = FaceEnrollment::whereHas('user', fn ($q) => $q->where('last_login_at', '<', $cutoff))
        ->orWhere(fn ($q) => $q->where('enrolled_at', '<', $cutoff)->whereHas('user', fn ($u) => $u->whereNull('last_login_at')))
        ->with('user')
        ->get();
    $stale->each(fn (FaceEnrollment $enrollment) => $enrollment->user->deleteFaceData());

    $frames = DB::table('face_scan_frames')->where('created_at', '<', now()->subDays(FaceScan::FRAME_HASH_DAYS))->delete();

    $this->info("Deleted the face data of {$stale->count()} student(s) with no sign-in for {$months} months, and {$frames} old scan picture fingerprint(s).");
})->purpose('Delete face data of students who have not signed in for a year, and old scan picture fingerprints');

Schedule::command('certicode:prune-face-enrollments')->daily();
Schedule::command('certicode:prune-team-docs')->hourly();
Schedule::command('certicode:close-expired-live-labs')->everyMinute();
Schedule::command('certicode:auto-conclude-expired-classes')->everyMinute();
Schedule::command('model:prune', ['--model' => [Anomaly::class, TelemetryLog::class]])->daily();
Schedule::command('certicode:expire-old-snapshots')->daily();
