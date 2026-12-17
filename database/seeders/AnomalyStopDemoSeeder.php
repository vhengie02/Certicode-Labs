<?php

namespace Database\Seeders;

use App\Models\Anomaly;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Models\Module;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\AnomalyWarnings;
use Illuminate\Database\Seeder;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A demo of the instructor's anomaly stop. Alex Mercer has an attempt in progress in the lab
 * "Bank Account: Deposits and Withdrawals" (class JAVA290). The attempt already has three
 * anomaly warnings: a paste, code added without typing, and a file changed outside VS Code.
 * The lab is in manual mode, so the instructor sees "Decide" in monitoring and can stop the
 * attempt or deduct points.
 *
 * The flags go through the real warning code (AnomalyWarnings, run when a flag is created).
 * So the third one sends the instructor the real "Decision needed" notification. That
 * notification goes to the notification bell only, never by email.
 *
 * Run: php artisan db:seed --class=AnomalyStopDemoSeeder
 * Then sign in as instructor@example.com and open the lab in the class monitoring page.
 *
 * Stop the attempt within 30 minutes. After 30 minutes with no ping from the student, any
 * monitoring page load closes the attempt as abandoned (LabSession::autoExpireStaleSessions).
 * Run the seeder again for a new attempt. A rerun closes Alex's open attempt on this lab as
 * abandoned and starts a new one. Earlier attempts, flags and notifications are kept.
 *
 * The class belongs to instructor@example.com. On SQLite and in the test suite a missing
 * instructor or Alex account is created with the password "password". On any other database
 * nothing is created: both accounts must already exist, or the seeder stops before writing.
 * The run rolls back if the attempt does not end at three warnings, waiting for a decision.
 */
class AnomalyStopDemoSeeder extends Seeder
{
    public const INSTRUCTOR_EMAIL = 'instructor@example.com';

    public const STUDENT_EMAIL = 'alex.mercer@certicode.com';

    public const CLASS_CODE = 'JAVA290';

    public const LAB_TITLE = 'Bank Account: Deposits and Withdrawals';

    /** Minutes ago that each flag was raised, oldest first. Each pair is past the cooldown. */
    private const FLAG_MINUTES_AGO = [11, 7, 3];

    /** While true, the notifications of this run go to the bell only (see run()). */
    private bool $quiet = false;

    public function run(): void
    {
        // Both accounts are looked up first, so a missing one stops the run before any write
        $instructor = $this->account(self::INSTRUCTOR_EMAIL, 'Dr. Jane Smith', ['instructor', 'admin'], 'instructor');
        $alex = $this->account(self::STUDENT_EMAIL, 'Alex Mercer', ['student'], 'student');

        // The demo alert goes to the bell. An email to the instructor would be noise.
        Event::listen(NotificationSending::class, fn (NotificationSending $event) => $this->quiet && $event->channel === 'mail' ? false : null);
        $this->quiet = true;

        try {
            DB::transaction(function () use ($instructor, $alex) {
                $lab = $this->seedLab($instructor, $alex);
                $session = $this->startAttempt($lab, $alex);
                $this->raiseFlags($session);

                $session->refresh();
                if ($session->status !== 'in_progress' || $session->anomaly_warning_count !== AnomalyWarnings::MAX_WARNINGS || ! $session->needsAnomalyDecision()) {
                    throw new \RuntimeException(static::class.': the attempt must be in progress with '.AnomalyWarnings::MAX_WARNINGS.' warnings and wait for a decision. It has '.$session->anomaly_warning_count.' warnings and status '.$session->status.'.');
                }
            });
        } finally {
            $this->quiet = false;
        }
    }

    /**
     * An existing account by email, or on a local database a new one with the password
     * "password". Anywhere else a missing account stops the run.
     *
     * @param  list<string>  $roles  roles the account may have
     */
    private function account(string $email, string $name, array $roles, string $newRole): User
    {
        $user = User::whereRaw('lower(email) = ?', [$email])->first();

        if (! $user && $this->usesLocalDatabase()) {
            [$first, $last] = explode(' ', str_replace('Dr. ', '', $name), 2);
            $user = User::create([
                'name' => $name,
                'first_name' => $first,
                'last_name' => $last,
                'email' => $email,
                'password' => Hash::make('password'),
                'role' => $newRole,
            ]);
        }

        if (! $user) {
            throw new \RuntimeException(static::class.' creates no accounts here, and '.$email.' has none.');
        }

        if (! in_array($user->role, $roles, true)) {
            throw new \RuntimeException(static::class.' needs '.$email.' to be '.implode(' or ', $roles).', not '.$user->role.'.');
        }

        return $user;
    }

    /** A database a known password can't leak from: SQLite, or the one PHPUnit runs against. */
    protected function usesLocalDatabase(): bool
    {
        return app()->runningUnitTests() || DB::connection()->getDriverName() === 'sqlite';
    }

    /** The active class with Alex enrolled, and its one lab in manual anomaly mode. */
    private function seedLab(User $instructor, User $alex): Laboratory
    {
        $class = SchoolClass::updateOrCreate(
            ['code' => self::CLASS_CODE],
            [
                'name' => 'Java Proctoring Demo',
                'instructor_id' => $instructor->id,
                'description' => 'A demo class for the anomaly warnings: Alex Mercer has three warnings in an open attempt, and the instructor decides what happens next.',
                'passing_threshold' => 75,
                'lab_pass_score' => SchoolClass::DEFAULT_LAB_PASS_SCORE,
                'card_pattern' => 'dots',
                'status' => 'active',
                'scheduled_end_date' => now()->addMonths(3)->endOfDay(),
            ]
        );

        $class->students()->syncWithoutDetaching([$alex->id => ['status' => 'enrolled']]);

        $module = Module::updateOrCreate(
            ['class_id' => $class->id, 'parent_id' => null, 'order_index' => 1],
            [
                'title' => 'Classes and Objects',
                'description' => 'Keep an object\'s state private and change it through methods.',
                'content' => "# Encapsulation\n\nA class keeps its fields `private` and lets other code change them only through methods that check the change:\n\n```java\npublic void deposit(double amount) {\n    if (amount > 0) {\n        balance += amount;\n    }\n}\n```",
            ]
        );

        $tasks = [
            ['id' => 1, 'task' => 'Keep the balance in a private field', 'command' => 'regex:private\s+double\s+balance'],
            ['id' => 2, 'task' => 'Add a deposit method that ignores amounts of 0 or less', 'command' => 'regex:void\s+deposit\s*\(\s*double'],
            ['id' => 3, 'task' => 'Add a withdraw method that refuses more than the balance', 'command' => 'regex:boolean\s+withdraw\s*\(\s*double'],
        ];

        return Laboratory::updateOrCreate(
            ['module_id' => $module->id, 'title' => self::LAB_TITLE],
            [
                'description' => 'Write a `BankAccount` class whose balance can only change through `deposit` and `withdraw`. Then run the transactions in `main` and print the final balance.',
                'tasks_definition' => $tasks,
                'reference_solution' => $this->solution(),
                'rubric' => collect($tasks)->map(fn (array $task) => "{$task['id']}. {$task['task']}")->implode("\n"),
                'test_cases' => [['input' => '', 'expected' => "Withdrawal refused\nBalance: 150.0"]],
                'starter_files' => [
                    ['name' => 'Main.java', 'content' => $this->starter(), 'is_primary' => true, 'is_readonly' => false],
                ],
                // Longer than the 30 minutes the attempt lasts without a ping, so it is never what ends it
                'time_limit' => 120,
                'is_group_lab' => false,
                'availability_mode' => 'open',
                // Each rerun starts an attempt; the seeder doesn't check this, the student's Start does
                'max_attempts' => 10,
                'anomaly_mode' => Laboratory::ANOMALY_MODE_MANUAL,
            ]
        );
    }

    /**
     * A new attempt in progress for Alex, one task done. An open one from an earlier run is
     * closed as abandoned first: a student has one open attempt per lab.
     */
    private function startAttempt(Laboratory $lab, User $alex): LabSession
    {
        LabSession::where('lab_id', $lab->id)
            ->where('user_id', $alex->id)
            ->where('status', 'in_progress')
            ->update(['status' => 'abandoned', 'ended_at' => now(), 'closed_at' => now()]);

        $code = $this->workInProgress();

        return LabSession::create([
            'lab_id' => $lab->id,
            'user_id' => $alex->id,
            'status' => 'in_progress',
            'started_at' => now()->subMinutes(15),
            // A fresh ping keeps the stale-attempt sweep away for 30 minutes
            'last_ping_at' => now(),
            'completed_tasks' => [1],
            'submitted_code' => $code,
            'submitted_files' => [['name' => 'Main.java', 'content' => $code]],
            // The shapes the extension's diff sync stores (LabSessionController)
            'diff_stats' => ['lines_added' => 14, 'lines_deleted' => 2, 'lines_modified' => 1],
            'code_contributions' => [[
                'user_id' => $alex->id,
                'name' => $alex->name,
                'lines_added' => 14,
                'lines_deleted' => 2,
                'lines_modified' => 1,
                'percentage' => 100,
            ]],
            'wpm' => 38,
            'keystroke_count' => 412,
            'focus_lost_count' => 2,
            'paste_anomaly_count' => 1,
        ]);
    }

    /**
     * Three flags of counted types, a few minutes apart, recorded as the lab session API records
     * them. Creating each one runs AnomalyWarnings, which gives the warning; the third alerts
     * the instructor.
     */
    private function raiseFlags(LabSession $session): void
    {
        $pasted = "public boolean withdraw(double amount) {\n    if (amount <= 0 || amount > balance) {\n        return false;\n    }\n    balance -= amount;\n    return true;\n}";
        $inserted = "public static void main(String[] args) {\n        BankAccount account = new BankAccount();\n        account.deposit(200);\n        account.withdraw(50);\n        if (!account.withdraw(500)) {\n            System.out.println(\"Withdrawal refused\");\n        }\n        System.out.println(\"Balance: \" + account.getBalance());\n    }";

        $flags = [
            [
                'type' => 'paste_anomaly',
                'severity' => 'high',
                'description' => 'Unusual external code paste detected ('.strlen($pasted).' chars): '.Str::limit($pasted, 70),
                'metadata' => ['pasted_length' => strlen($pasted), 'snippet' => $pasted, 'file' => 'Main.java', 'wpm' => 38],
            ],
            [
                'type' => 'large_insert',
                'severity' => 'medium',
                'description' => strlen($inserted).' characters appeared in Main.java without being typed or pasted, such as from an AI tool or generated code',
                'metadata' => ['inserted_length' => strlen($inserted), 'snippet' => $inserted, 'file' => 'Main.java'],
            ],
            [
                'type' => 'external_file_change',
                'severity' => 'medium',
                'description' => '9 lines of Main.java changed outside the editor',
                'metadata' => ['changed_lines' => 9, 'file' => 'Main.java'],
            ],
        ];

        foreach ($flags as $i => $flag) {
            $at = now()->subMinutes(self::FLAG_MINUTES_AGO[$i]);
            $anomaly = new Anomaly([
                'lab_session_id' => $session->id,
                'resolved' => false,
            ] + $flag);
            // Marks the flag as demo data on a shared database
            $anomaly->metadata = $flag['metadata'] + ['seeded_demo' => true];
            $anomaly->created_at = $at;
            $anomaly->updated_at = $at;
            $anomaly->save();
        }
    }

    private function starter(): string
    {
        return "public class Main {\n    static class BankAccount {\n        // TODO: a private balance, deposit(double) and withdraw(double)\n    }\n\n    public static void main(String[] args) {\n        // TODO: deposit 200, withdraw 50, try to withdraw 500, print the balance\n    }\n}\n";
    }

    private function workInProgress(): string
    {
        return "public class Main {\n    static class BankAccount {\n        private double balance;\n\n        public double getBalance() {\n            return balance;\n        }\n\n        // TODO: deposit(double) and withdraw(double)\n    }\n\n    public static void main(String[] args) {\n        // TODO: deposit 200, withdraw 50, try to withdraw 500, print the balance\n    }\n}\n";
    }

    private function solution(): string
    {
        return "public class Main {\n    static class BankAccount {\n        private double balance;\n\n        public double getBalance() {\n            return balance;\n        }\n\n        public void deposit(double amount) {\n            if (amount > 0) {\n                balance += amount;\n            }\n        }\n\n        public boolean withdraw(double amount) {\n            if (amount <= 0 || amount > balance) {\n                return false;\n            }\n            balance -= amount;\n            return true;\n        }\n    }\n\n    public static void main(String[] args) {\n        BankAccount account = new BankAccount();\n        account.deposit(200);\n        account.withdraw(50);\n        if (!account.withdraw(500)) {\n            System.out.println(\"Withdrawal refused\");\n        }\n        System.out.println(\"Balance: \" + account.getBalance());\n    }\n}\n";
    }
}
