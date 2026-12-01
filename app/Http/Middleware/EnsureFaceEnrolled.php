<?php

namespace App\Http\Middleware;

use App\Models\LabSession;
use App\Support\FaceScan;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a student who has never scanned their face to the face scan, once face scans are on
 * (FaceScan::enabled). This covers new sign-ups through every path (form, Google, GitHub) and
 * students who signed up before face scans existed.
 *
 * A student who deleted their face data isn't sent back: they chose to, and labs stay closed
 * to them until they scan again (the lab camera check refuses them).
 */
class EnsureFaceEnrolled
{
    /** Someone who won't scan must still be able to take their data and leave. */
    private const ALWAYS_ALLOWED = [
        'settings.show',
        'settings.export',
        'settings.account.destroy',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // JSON calls are a page already open, such as a running lab: a redirect would break it
        if (! FaceScan::appliesTo($user)
            || $user->face_enrolled_before
            || $request->expectsJson()
            || $request->routeIs(self::ALWAYS_ALLOWED)
            // The scan service was down and the student chose to go on without it for now
            || $request->session()->get('face_scan_skipped')
            // A lab in progress carries on; the scan comes after it
            || LabSession::where('user_id', $user->id)->where('status', 'in_progress')->exists()) {
            return $next($request);
        }

        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->route('face-enrollment.show');
    }
}
