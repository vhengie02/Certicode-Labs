<?php

namespace App\Http\Controllers;

use App\Models\FaceEnrollment;
use App\Models\LabSession;
use App\Models\User;
use App\Notifications\CameraFlagNotification;
use App\Support\FaceIdentity;
use App\Support\FaceScan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Face enrollment: a student scans their face (turn the head both ways, face the front,
 * blink) so lab camera checks can tell it is them. See App\Support\FaceScan for how the scan
 * is checked, and EnsureFaceEnrolled for who is sent here.
 */
class FaceEnrollmentController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        if (! FaceScan::appliesTo($user)) {
            return redirect()->route('dashboard');
        }

        return view('face-enrollment.show', [
            'enrollment' => $user->currentFaceEnrollment(),
            'enrolledBefore' => (bool) $user->face_enrolled_before,
            'canSkip' => (bool) $request->session()->get('face_scan_unavailable'),
        ]);
    }

    public function challenge(Request $request): JsonResponse
    {
        if (! FaceScan::appliesTo($request->user())) {
            return response()->json(['error' => 'not_needed'], 404);
        }

        return response()->json(FaceScan::issueChallenge($request, FaceScan::ENROLL));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! FaceScan::appliesTo($user)) {
            return response()->json(['error' => 'not_needed'], 404);
        }

        $request->validate(['consent' => 'accepted'], [
            'consent.accepted' => 'Please agree to the face data consent before scanning.',
        ]);

        // A first scan can happen any time; replacing a face mid-lab can't
        if ($user->faceEnrollment && ($refusal = $this->labInProgressRefusal($user))) {
            return response()->json(['error' => 'lab_in_progress', 'message' => $refusal], 409);
        }

        $scan = FaceScan::verify($request, $user, FaceScan::ENROLL);

        if ($scan['status'] === FaceScan::UNAVAILABLE) {
            // Let the student into the rest of Certicode meanwhile; labs stay closed to them
            $request->session()->put('face_scan_unavailable', true);

            return response()->json(['error' => 'face_scan_unavailable', 'message' => $scan['message'], 'can_skip' => true], 503);
        }

        if ($scan['status'] !== FaceScan::PASSED) {
            return response()->json(['error' => 'face_scan_'.$scan['status'], 'reason' => $scan['reason'], 'message' => $scan['message']], 422);
        }

        $this->enroll($user, $scan['descriptor']);
        $request->session()->forget(['face_scan_unavailable', 'face_scan_skipped']);

        return response()->json([
            'status' => 'success',
            'message' => 'Your face is enrolled.',
            'redirect' => $request->session()->pull('url.intended', route('dashboard')),
        ]);
    }

    /** Go on without a scan while the scan service is down. Labs stay closed until they scan. */
    public function skip(Request $request)
    {
        if (! $request->session()->get('face_scan_unavailable')) {
            return redirect()->route('face-enrollment.show');
        }

        $request->session()->put('face_scan_skipped', true);

        return redirect()->intended(route('dashboard'))
            ->with('success', "You can use Certicode meanwhile, but labs won't start until you scan your face.");
    }

    /** Delete the student's face data and their face data consent. */
    public function destroy(Request $request)
    {
        $user = $request->user();

        if ($refusal = $this->labInProgressRefusal($user)) {
            return back()->with('error', $refusal);
        }

        $user->deleteFaceData();

        return back()->with('success', "Your face data is deleted. Labs won't start until you scan your face again.");
    }

    /**
     * Save the scan as the student's enrolled face. A scan that replaces a different face, or
     * comes after the student deleted their face data, could be someone else enrolling in
     * their place: their class instructors are told, and their next lab is flagged.
     *
     * @param  list<float>  $descriptor
     */
    private function enroll(User $user, array $descriptor): void
    {
        $previous = $user->faceEnrollment;
        $reason = match (true) {
            $previous !== null => FaceIdentity::distance($previous->descriptor, $descriptor) > FaceIdentity::WEAK_MATCH_DISTANCE ? 'new_face' : null,
            (bool) $user->face_enrolled_before => 'after_deletion',
            default => null,
        };

        FaceEnrollment::updateOrCreate(['user_id' => $user->id], [
            'descriptor' => $descriptor,
            'model' => FaceEnrollment::MODEL,
            'consent_version' => config('legal.biometric_version'),
            'enrolled_at' => now(),
            'last_matched_at' => null,
        ]);
        $user->unsetRelation('faceEnrollment');

        $user->forceFill([
            'biometric_consent_at' => now(),
            'biometric_consent_version' => config('legal.biometric_version'),
            'face_enrolled_before' => true,
            'face_review_reason' => $reason ?? $user->face_review_reason,
        ])->save();

        if ($reason) {
            $this->tellInstructors($user, $reason);
        }
    }

    private function tellInstructors(User $user, string $reason): void
    {
        $what = $reason === 'new_face'
            ? "{$user->name} scanned their face again, and it doesn't match the face they enrolled before."
            : "{$user->name} scanned their face again after deleting their face data, so it couldn't be compared with the old one.";

        foreach ($user->classes()->with('instructor')->get() as $class) {
            try {
                $class->instructor?->notify(new CameraFlagNotification(
                    "Face scan redone: {$user->name}",
                    "{$what} Their next lab attempt is flagged for you to check who is taking it.",
                    route('classes.telemetry', ['class_id' => $class->id]),
                ));
            } catch (\Throwable $e) {
                Log::warning('Face re-enrollment notification failed: '.$e->getMessage());
            }
        }
    }

    private function labInProgressRefusal(User $user): ?string
    {
        return LabSession::where('user_id', $user->id)->where('status', 'in_progress')->exists()
            ? 'You have a lab in progress. Submit it or let it end, then change your face scan.'
            : null;
    }
}
