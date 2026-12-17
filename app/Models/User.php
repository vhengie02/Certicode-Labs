<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\ClassActivityNotification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'first_name',
        'last_name',
        'username',
        'gender',
        'email',
        'password',
        'role',
        'github_username',
        'gmail',
        'gmail_verified_at',
        'gmail_verification_code',
        'notify_class',
        'notify_module',
        'notify_lab',
        'notify_certificate',
        'notify_email_channel',
        'notify_grade',
        'notify_integrity',
        'timezone',
        'date_style',
        'auth_user_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'gmail_verification_code',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    /**
     * Email addresses are stored trimmed and lowercased. Postgres compares strings case-
     * sensitively, so 'Ana@x.com' and 'ana@x.com' would otherwise be two accounts.
     */
    public static function normalizeEmail(?string $email): ?string
    {
        return $email === null ? null : mb_strtolower(trim($email));
    }

    protected function email(): Attribute
    {
        return Attribute::make(set: fn ($value) => static::normalizeEmail($value));
    }

    protected function gmail(): Attribute
    {
        return Attribute::make(set: fn ($value) => static::normalizeEmail($value));
    }

    /**
     * Match an account email whatever its case, so accounts saved before emails were
     * lowercased are still found.
     */
    public function scopeWhereEmailIs($query, ?string $email)
    {
        return $query->whereRaw('lower(email) = ?', [static::normalizeEmail((string) $email)]);
    }

    public function scopeWhereGmailIs($query, ?string $gmail)
    {
        return $query->whereRaw('lower(gmail) = ?', [static::normalizeEmail((string) $gmail)]);
    }

    public static function findByEmail(?string $email): ?self
    {
        return $email === null || trim($email) === '' ? null : static::query()->whereEmailIs($email)->first();
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'gmail_verified_at' => 'datetime',
            'instructor_requested_at' => 'datetime',
            'notify_class' => 'boolean',
            'notify_module' => 'boolean',
            'notify_lab' => 'boolean',
            'notify_certificate' => 'boolean',
            'notify_email_channel' => 'boolean',
            'notify_grade' => 'boolean',
            'notify_integrity' => 'boolean',
            'terms_accepted_at' => 'datetime',
            'monitoring_consent_at' => 'datetime',
            'biometric_consent_at' => 'datetime',
            'face_enrolled_before' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function faceEnrollment()
    {
        return $this->hasOne(FaceEnrollment::class);
    }

    /**
     * The student's enrolled face, if they have one made under the current face data consent.
     * One made under an older consent doesn't count: the student scans again and agrees to
     * the current wording (config legal.biometric_version).
     */
    public function currentFaceEnrollment(): ?FaceEnrollment
    {
        $enrollment = $this->faceEnrollment;

        return $enrollment && $enrollment->consent_version === config('legal.biometric_version')
            && $enrollment->model === FaceEnrollment::MODEL
            ? $enrollment
            : null;
    }

    /**
     * Delete the student's face data and their face data consent. The note that they enrolled
     * once stays (face_enrolled_before): it holds no face data, and a later scan is flagged.
     */
    public function deleteFaceData(): void
    {
        $this->faceEnrollment()->delete();
        $this->unsetRelation('faceEnrollment');
        $this->forceFill([
            'biometric_consent_at' => null,
            'biometric_consent_version' => null,
        ])->save();
    }

    /**
     * Whether this user accepted the current Terms and Privacy Policy.
     */
    public function hasAcceptedTerms(): bool
    {
        return $this->terms_accepted_at !== null && $this->terms_version === config('legal.terms_version');
    }

    public function acceptTerms(): void
    {
        $this->forceFill([
            'terms_accepted_at' => now(),
            'terms_version' => config('legal.terms_version'),
        ])->save();
    }

    /**
     * Whether this user agreed to the current camera and activity monitoring notice.
     */
    public function hasMonitoringConsent(): bool
    {
        return $this->monitoring_consent_at !== null
            && $this->monitoring_consent_version === config('legal.monitoring_version');
    }

    public function grantMonitoringConsent(): void
    {
        $this->forceFill([
            'monitoring_consent_at' => now(),
            'monitoring_consent_version' => config('legal.monitoring_version'),
        ])->save();
    }

    public function withdrawMonitoringConsent(): void
    {
        $this->forceFill([
            'monitoring_consent_at' => null,
            'monitoring_consent_version' => null,
        ])->save();
    }

    /**
     * Get the classes the user is enrolled in (status = enrolled).
     */
    public function classes()
    {
        return $this->belongsToMany(SchoolClass::class, 'class_student', 'student_id', 'class_id')
            ->wherePivot('status', 'enrolled')
            ->withPivot('status')
            ->withTimestamps();
    }

    /**
     * Get the classes instructed by this user.
     */
    public function instructedClasses()
    {
        return $this->hasMany(SchoolClass::class, 'instructor_id');
    }

    /**
     * Get the lab sessions started by the user.
     */
    public function labSessions()
    {
        return $this->hasMany(LabSession::class);
    }

    /**
     * Get the competencies achieved by the student.
     */
    public function studentCompetencies()
    {
        return $this->hasMany(StudentCompetency::class);
    }

    /**
     * Get the certificates issued to the user.
     */
    public function certificates()
    {
        return $this->hasMany(Certificate::class);
    }

    /**
     * Get the groups the user is a member of.
     */
    public function groups()
    {
        return $this->belongsToMany(Group::class, 'group_members')
            ->withPivot('contribution_score')
            ->withTimestamps();
    }

    /**
     * Route notifications for the mail channel.
     *
     * @param  Notification  $notification
     * @return array<string, string>|string
     */
    public function routeNotificationForMail($notification)
    {
        if (! empty($this->gmail) && ! empty($this->gmail_verified_at)) {
            return $this->gmail;
        }

        return $this->email;
    }

    /**
     * Record a request for instructor access. Self-service sign-ups never get the instructor
     * role directly: they stay students until an admin approves, and admins are notified.
     */
    public function requestInstructorAccess(): void
    {
        if ($this->role !== 'student' || $this->instructor_requested_at) {
            return;
        }
        // Admin > System can stop accepting instructor requests
        if (! SystemSetting::read('instructor_requests_open')) {
            return;
        }

        $this->forceFill(['instructor_requested_at' => now()])->save();

        foreach (static::where('role', 'admin')->get() as $admin) {
            try {
                $admin->notify(new ClassActivityNotification(
                    'Instructor access requested',
                    "{$this->name} ({$this->email}) asked for instructor access.",
                    route('admin.instructor-requests.index'),
                    'info'
                ));
            } catch (\Throwable $e) {
                Log::warning('Could not notify admin about instructor request: '.$e->getMessage());
            }
        }
    }

    public function hasPendingInstructorRequest(): bool
    {
        return $this->role === 'student' && $this->instructor_requested_at !== null;
    }

    /**
     * Whether this user may see and change a class and everything in it: its modules, labs,
     * student sessions, telemetry and grades. Admins manage every class; an instructor only
     * the classes they own. Accepts a class, a class id, or null (no class: never allowed).
     */
    public function canManageClass(SchoolClass|int|null $class): bool
    {
        if ($this->role === 'admin') {
            return true;
        }
        if ($this->role !== 'instructor' || $class === null) {
            return false;
        }

        $instructorId = $class instanceof SchoolClass
            ? $class->instructor_id
            : SchoolClass::whereKey($class)->value('instructor_id');

        return $instructorId !== null && (int) $instructorId === (int) $this->id;
    }

    /**
     * The classes canManageClass() allows, as a query: every class for an admin, an
     * instructor's own, none for a student.
     *
     * @return Builder<SchoolClass>
     */
    public function manageableClasses(): Builder
    {
        return SchoolClass::query()
            ->when($this->role !== 'admin', fn (Builder $q) => $q->where('instructor_id', $this->id))
            ->when(! in_array($this->role, ['admin', 'instructor'], true), fn (Builder $q) => $q->whereRaw('1 = 0'));
    }
}
