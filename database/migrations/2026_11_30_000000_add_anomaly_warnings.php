<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Three warnings, then an anomaly action. A lab's anomaly_mode says what happens after a
     * student's third warning: 'automatic' closes and submits the attempt, 'manual' alerts the
     * instructor, who stops it or deducts points. Labs made before this setting are manual,
     * which only adds warnings and an alert to what they did before.
     *
     * On the attempt: how many warnings the student got, when the third came, when it was
     * stopped for them (anomaly_stopped_by is null when the system stopped it), and a point
     * deduction taken off the grade after the AI score and any instructor override.
     * anomalies.warning_number is which warning a flag gave the student (1 to 3), or null for
     * a flag that gave none.
     *
     * The two user columns get foreign keys everywhere but SQLite. There Laravel adds a foreign
     * key by rebuilding the table, and the rebuild turns the partial unique index
     * lab_sessions_one_open_attempt into a plain one, so a student could no longer have a
     * second, closed attempt on a lab.
     */
    public function up(): void
    {
        Schema::table('laboratories', function (Blueprint $table) {
            $table->string('anomaly_mode')->default('manual');
        });

        Schema::table('lab_sessions', function (Blueprint $table) {
            $table->unsignedSmallInteger('anomaly_warning_count')->default(0);
            $table->timestamp('anomaly_limit_reached_at')->nullable();
            $table->timestamp('anomaly_stopped_at')->nullable();
            $table->unsignedBigInteger('anomaly_stopped_by')->nullable();
            $table->decimal('anomaly_deduction', 5, 2)->nullable();
            $table->text('anomaly_deduction_reason')->nullable();
            $table->timestamp('anomaly_deducted_at')->nullable();
            $table->unsignedBigInteger('anomaly_deducted_by')->nullable();
        });

        if (! $this->isSqlite()) {
            Schema::table('lab_sessions', function (Blueprint $table) {
                $table->foreign('anomaly_stopped_by')->references('id')->on('users')->nullOnDelete();
                $table->foreign('anomaly_deducted_by')->references('id')->on('users')->nullOnDelete();
            });
        }

        Schema::table('anomalies', function (Blueprint $table) {
            $table->unsignedSmallInteger('warning_number')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('anomalies', function (Blueprint $table) {
            $table->dropColumn('warning_number');
        });

        if (! $this->isSqlite()) {
            Schema::table('lab_sessions', function (Blueprint $table) {
                $table->dropForeign(['anomaly_stopped_by']);
                $table->dropForeign(['anomaly_deducted_by']);
            });
        }

        Schema::table('lab_sessions', function (Blueprint $table) {
            $table->dropColumn([
                'anomaly_warning_count',
                'anomaly_limit_reached_at',
                'anomaly_stopped_at',
                'anomaly_stopped_by',
                'anomaly_deduction',
                'anomaly_deduction_reason',
                'anomaly_deducted_at',
                'anomaly_deducted_by',
            ]);
        });

        Schema::table('laboratories', function (Blueprint $table) {
            $table->dropColumn('anomaly_mode');
        });
    }

    private function isSqlite(): bool
    {
        return Schema::getConnection()->getDriverName() === 'sqlite';
    }
};
