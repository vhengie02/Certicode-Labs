<?php

namespace App\Services;

use App\Models\Anomaly;
use App\Models\Laboratory;
use App\Models\LabSession;
use App\Support\FaceScan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Three warnings, then an anomaly action. A flag of a counted type on an attempt in progress
 * gives the student a warning, up to MAX_WARNINGS. The last one runs the lab's anomaly mode:
 * automatic closes and submits the attempt at once, pause pauses it until the instructor
 * resumes or stops it, manual alerts the instructor, who stops it, pauses it or deducts points
 * (see InstructorMonitoringController).
 *
 * Every flag is still recorded and shown to the instructor as before. The student is told
 * only that something was seen and which warning it was, never the snippet or the picture.
 */
class AnomalyWarnings
{
    public const MAX_WARNINGS = 3;

    /**
     * A counted flag this soon after the last warning gives none. The camera check flags a
     * missing face every 20 seconds, so without this a student who stepped away for a minute
     * would use up every warning before seeing the first.
     */
    public const COOLDOWN_SECONDS = 120;

    /**
     * The flags that give a warning, with what the student is told. Flags not listed here
     * (pre-lab camera checks, a dark room, kept starter files, low typing effort found at
     * submit) never do.
     */
    public const STUDENT_MESSAGES = [
        'paste_anomaly' => 'Code pasted from outside the lab was detected.',
        'large_insert' => 'Code appeared in a lab file without being typed.',
        'external_file_change' => 'A lab file was changed outside VS Code.',
        'excessive_focus_loss' => 'You left the VS Code window several times in a short time.',
        'excessive_tab_switch' => 'You switched away from the lab several times in a short time.',
        'no_face' => 'The camera could not see your face.',
        'multiple_faces' => 'The camera saw more than one person.',
        'face_mismatch' => 'The face on camera did not match the face enrolled on this account.',
        'idle_timeout' => 'No activity was seen in the lab for a long time.',
    ];

    public static function counts(Anomaly $anomaly): bool
    {
        $metadata = $anomaly->metadata ?? [];
        if (! array_key_exists($anomaly->type, self::STUDENT_MESSAGES) || ! empty($metadata['pre_lab'])) {
            return false;
        }

        // A change of student during the lab counts only when the face scan function confirmed
        // it. The browser's word alone (the function down) still flags it for the instructor,
        // but the match distances aren't tuned on webcams yet, so it gives no warning.
        if ($anomaly->type === 'face_mismatch') {
            return ($metadata['face_match']['server_check'] ?? null) === FaceScan::SERVER_VERIFIED;
        }

        return true;
    }

    /**
     * Give the student a warning for this new flag, if it counts. Called when the flag is
     * created, so every place that records one is covered. A failure is logged and never
     * stops the flag from being recorded.
     */
    public function handle(Anomaly $anomaly): void
    {
        if (! self::counts($anomaly)) {
            return;
        }

        try {
            $session = LabSession::with(['laboratory.module.schoolClass.instructor', 'user'])->find($anomaly->lab_session_id);
            if (! $session || $session->status !== 'in_progress') {
                return;
            }

            $number = $this->giveWarning($session, $anomaly);
            if ($number === null) {
                return;
            }

            $anomaly->forceFill(['warning_number' => $number])->saveQuietly();

            if ($number === self::MAX_WARNINGS) {
                $this->onLimitReached($session);
            }
        } catch (\Throwable $e) {
            Log::warning('Anomaly warning failed: '.$e->getMessage());
        }
    }

    /**
     * Count the warning on the attempt, under a row lock so two flags at once can't both be
     * the third. Returns its number, or null when it gives none (limit reached or cooldown).
     */
    private function giveWarning(LabSession $session, Anomaly $anomaly): ?int
    {
        return DB::transaction(function () use ($session, $anomaly) {
            $current = LabSession::whereKey($session->id)->lockForUpdate()->first();
            if (! $current || $current->status !== 'in_progress' || $current->anomaly_warning_count >= self::MAX_WARNINGS) {
                return null;
            }

            $recentWarning = Anomaly::where('lab_session_id', $session->id)
                ->whereKeyNot($anomaly->id)
                ->whereNotNull('warning_number')
                ->where('created_at', '>=', now()->subSeconds(self::COOLDOWN_SECONDS))
                ->exists();
            if ($recentWarning) {
                return null;
            }

            $number = $current->anomaly_warning_count + 1;
            $changes = ['anomaly_warning_count' => $number];
            if ($number === self::MAX_WARNINGS) {
                $changes['anomaly_limit_reached_at'] = now();
            }
            // A plain update: the attempt's save hooks (progress cache, competencies) don't care
            LabSession::whereKey($session->id)->update($changes);
            $session->forceFill($changes)->syncOriginalAttributes(array_keys($changes));

            return $number;
        });
    }

    private function onLimitReached(LabSession $session): void
    {
        $lab = $session->laboratory;
        $student = $session->user->name ?? 'A student';
        $max = self::MAX_WARNINGS;

        if ($lab?->isAutomaticAnomalyMode()) {
            if (! $session->stopForAnomalies()) {
                return;
            }
            $session->notifyStudents(
                "Lab stopped: {$lab->title}",
                "Your attempt at '{$lab->title}' was stopped and submitted after {$max} anomaly warnings.",
                null,
                'lab',
                false
            );
            $lab->notifyInstructor(
                "Attempt stopped after {$max} warnings: {$lab->title}",
                "{$student} got {$max} anomaly warnings in '{$lab->title}', so the attempt was stopped and submitted. Open monitoring to review the flags."
            );

            return;
        }

        if ($lab?->isPauseAnomalyMode()) {
            if (! $session->pauseForAnomalies()) {
                return;
            }
            $session->notifyStudents(
                "Lab paused: {$lab->title}",
                "Your attempt at '{$lab->title}' was paused after {$max} anomaly warnings. Your instructor will resume or stop it.",
                null,
                'lab',
                false
            );
            $lab->notifyInstructor(
                "Attempt paused after {$max} warnings: {$lab->title}",
                "{$student} got {$max} anomaly warnings in '{$lab->title}', so the attempt was paused and its time stands still. Open monitoring to resume or stop it."
            );

            return;
        }

        $lab?->notifyInstructor(
            "Decision needed: {$lab->title}",
            "{$student} got {$max} anomaly warnings in '{$lab->title}'. Open monitoring to stop the attempt, pause it or deduct points."
        );
    }

    /**
     * What the student is shown about their warnings: the count, the latest warning, and what
     * the lab does at the limit. Never the flag's details.
     *
     * @return array{count: int, max: int, mode: string, limit_reached: bool, stopped: bool, paused: bool, deduction: ?float, latest: ?array{number: int, message: string, at: ?string}, next_step: string}
     */
    public static function forStudent(LabSession $session): array
    {
        $count = (int) ($session->anomaly_warning_count ?? 0);
        $mode = $session->laboratory?->anomaly_mode ?? Laboratory::ANOMALY_MODE_MANUAL;

        $latest = null;
        if ($count > 0) {
            $warning = Anomaly::where('lab_session_id', $session->id)
                ->whereNotNull('warning_number')
                ->latest('id')
                ->first(['id', 'type', 'warning_number', 'created_at']);
            if ($warning) {
                $latest = [
                    'number' => (int) $warning->warning_number,
                    'message' => self::STUDENT_MESSAGES[$warning->type] ?? 'Unusual activity was detected.',
                    'at' => $warning->created_at?->toIso8601String(),
                ];
            }
        }

        $max = self::MAX_WARNINGS;

        return [
            'count' => $count,
            'max' => $max,
            'mode' => $mode,
            'limit_reached' => $count >= $max,
            'stopped' => $session->anomaly_stopped_at !== null,
            // The lab page and VS Code hold the student's work while this is true
            'paused' => $session->isPaused(),
            'deduction' => $session->anomaly_deduction !== null ? (float) $session->anomaly_deduction : null,
            'latest' => $latest,
            'next_step' => match (true) {
                $session->anomaly_stopped_at !== null => "Your attempt was stopped and submitted after {$max} warnings.",
                $session->isPaused() && $session->paused_by !== null => "Your instructor paused your attempt after {$max} warnings. They will resume or stop it.",
                $session->isPaused() => "Your attempt is paused after {$max} warnings. Your instructor will resume or stop it.",
                $count >= $max => 'Your instructor has been alerted and may stop or pause your attempt, or deduct points.',
                $mode === Laboratory::ANOMALY_MODE_AUTOMATIC => "After {$max} warnings your attempt is stopped and submitted.",
                $mode === Laboratory::ANOMALY_MODE_PAUSE => "After {$max} warnings your attempt is paused until your instructor resumes or stops it.",
                default => "After {$max} warnings your instructor is alerted and may stop or pause your attempt, or deduct points.",
            },
        ];
    }
}
