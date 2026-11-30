<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Face enrollment: a student's face fingerprint, taken by a live face scan at sign-up, that lab
 * camera checks compare the face on camera with. See App\Models\FaceEnrollment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('face_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // 128 numbers, encrypted with the app key (FaceEnrollment casts it)
            $table->text('descriptor');
            $table->string('model', 64);
            $table->string('consent_version', 20);
            $table->timestamp('enrolled_at');
            $table->timestamp('last_matched_at')->nullable();
            $table->timestamps();
        });

        // Fingerprints (sha256) of the pictures a face scan used, so a saved scan can't be sent
        // again. Not the pictures themselves.
        Schema::create('face_scan_frames', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('sha256', 64);
            $table->timestamp('created_at')->nullable();
            $table->unique(['user_id', 'sha256']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('biometric_consent_at')->nullable();
            $table->string('biometric_consent_version', 20)->nullable();
            // Set by the first enrollment and never cleared: a student who deleted their face
            // data isn't sent back to the scan at sign-in, and a later scan is flagged.
            $table->boolean('face_enrolled_before')->default(false);
            // Why the student's next lab attempt gets a face_reenrolled flag, if it does
            $table->string('face_review_reason', 40)->nullable();
            $table->timestamp('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'biometric_consent_at',
                'biometric_consent_version',
                'face_enrolled_before',
                'face_review_reason',
                'last_login_at',
            ]);
        });

        Schema::dropIfExists('face_scan_frames');
        Schema::dropIfExists('face_enrollments');
    }
};
