<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;

/**
 * Note when a user last signed in (by any path, a remembered sign-in included). Face data is
 * deleted after FaceEnrollment::RETENTION_MONTHS without one.
 */
class RecordLastLogin
{
    public function handle(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        // A bookkeeping write must never stop someone signing in
        try {
            $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
