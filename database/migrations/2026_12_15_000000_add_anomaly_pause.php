<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pausing an attempt after anomaly warnings. A lab's anomaly_mode gets a third value,
     * 'pause', which pauses the attempt at the student's third warning; in manual mode the
     * instructor can pause it too. A paused attempt stays in_progress, so the partial unique
     * index lab_sessions_one_open_attempt still holds, and takes no grading until the
     * instructor resumes or stops it.
     *
     * paused_at is when the current pause began (null when not paused), and paused_by the
     * instructor who paused it (null when the lab's pause mode did). paused_seconds adds up
     * the pauses already ended: an open lab's time limit is extended by them, and time spent
     * leaves them out.
     *
     * paused_by gets a foreign key everywhere but SQLite, for the reason given in
     * 2026_11_30_000000_add_anomaly_warnings: the table rebuild there turns the partial unique
     * index into a plain one.
     */
    public function up(): void
    {
        Schema::table('lab_sessions', function (Blueprint $table) {
            $table->timestamp('paused_at')->nullable();
            $table->unsignedBigInteger('paused_by')->nullable();
            $table->unsignedInteger('paused_seconds')->default(0);
        });

        if (! $this->isSqlite()) {
            Schema::table('lab_sessions', function (Blueprint $table) {
                $table->foreign('paused_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (! $this->isSqlite()) {
            Schema::table('lab_sessions', function (Blueprint $table) {
                $table->dropForeign(['paused_by']);
            });
        }

        Schema::table('lab_sessions', function (Blueprint $table) {
            $table->dropColumn(['paused_at', 'paused_by', 'paused_seconds']);
        });

        // A lab left in pause mode would have no meaning without the columns
        DB::table('laboratories')->where('anomaly_mode', 'pause')->update(['anomaly_mode' => 'manual']);
    }

    private function isSqlite(): bool
    {
        return Schema::getConnection()->getDriverName() === 'sqlite';
    }
};
