<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A student's enrolled face: the face fingerprint (128 numbers from face-api.js's recognition
 * model) of the front-facing pictures of a live face scan. No picture is kept. Lab camera
 * checks compare the face on camera with it (App\Support\FaceIdentity).
 *
 * Biometric data: encrypted at rest, never serialized, deleted when the student deletes it or
 * their account, or after FaceEnrollment::RETENTION_MONTHS without a sign-in
 * (certicode:prune-face-enrollments).
 *
 * @property array<int, float> $descriptor
 */
class FaceEnrollment extends Model
{
    /** Which model made the fingerprint. A fingerprint from another model can't be compared. */
    public const MODEL = 'face-api/face_recognition_model';

    /** Deleted after this many months without a sign-in. Stated in the Privacy Policy. */
    public const RETENTION_MONTHS = 12;

    protected $fillable = [
        'user_id',
        'descriptor',
        'model',
        'consent_version',
        'enrolled_at',
        'last_matched_at',
    ];

    protected $hidden = ['descriptor'];

    protected function casts(): array
    {
        return [
            'descriptor' => 'encrypted:array',
            'enrolled_at' => 'datetime',
            'last_matched_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
