<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the face scan function (`api/face-analyze.js`) to measure a set of camera pictures:
 * for each, the number of faces and, for the student's face, its head turn (`yaw`) and nod
 * (`pitch`), eye openness (`ear`) and face fingerprint (`descriptor`). Laravel's PHP runtime can't decode
 * images, so this runs beside it as a Vercel Node function, like ServerFaceCount.
 *
 * Gives null when the function can't answer: not set up, a timeout, an error or an answer that
 * doesn't add up. FaceScan decides what that means for the scan.
 */
final class FaceAnalyzer
{
    /**
     * @param  list<CameraCheckFrame>  $frames  Readable pictures
     * @return list<array{face_count: int, low_light: bool, yaw: float|null, pitch: float|null, ear: float|null, descriptor: list<float>|null}>|null
     */
    public static function analyze(array $frames): ?array
    {
        $url = config('services.face_scan.url');
        $secret = config('services.face_scan.secret');
        if (! $url || ! $secret) {
            Log::warning('Face scan is on but FACE_ANALYZE_URL or its secret is not set.');

            return null;
        }

        $timeout = max(1, (float) config('services.face_scan.timeout', 25));

        try {
            $response = Http::withToken($secret)
                ->acceptJson()
                ->connectTimeout(min(3, $timeout))
                ->timeout($timeout)
                ->post($url, ['frames' => array_map(fn (CameraCheckFrame $frame) => base64_encode((string) $frame->bytes), $frames)]);
        } catch (Throwable $e) {
            Log::warning('Face scan function did not answer: '.$e->getMessage());

            return null;
        }

        $measured = $response->json('frames');
        if (! $response->successful() || ! is_array($measured) || count($measured) !== count($frames)) {
            Log::warning('Face scan function failed with HTTP '.$response->status().'.', ['error' => $response->json('error')]);

            return null;
        }

        $clean = [];
        foreach ($measured as $frame) {
            $measures = is_array($frame) ? self::measures($frame) : null;
            if ($measures === null) {
                Log::warning('Face scan function gave an answer that does not add up.');

                return null;
            }
            $clean[] = $measures;
        }

        return $clean;
    }

    /**
     * One picture's measures in a checked shape, or null when they don't make sense. Also
     * reads the browser's own measures (FaceScan falls back on those for a lab check).
     *
     * @param  array<string, mixed>  $frame
     * @return array{face_count: int, low_light: bool, yaw: float|null, pitch: float|null, ear: float|null, descriptor: list<float>|null}|null
     */
    public static function measures(array $frame): ?array
    {
        $count = $frame['face_count'] ?? null;
        if (! is_int($count) || $count < 0) {
            return null;
        }

        $yaw = $frame['yaw'] ?? null;
        $pitch = $frame['pitch'] ?? null;
        $ear = $frame['ear'] ?? null;
        if (($yaw !== null && (! is_numeric($yaw) || abs((float) $yaw) > 1))
            || ($pitch !== null && (! is_numeric($pitch) || $pitch < 0 || $pitch > 1))
            || ($ear !== null && (! is_numeric($ear) || $ear < 0 || $ear > 2))) {
            return null;
        }

        $descriptor = $frame['descriptor'] ?? null;
        if ($descriptor !== null && ! FaceIdentity::isDescriptor($descriptor)) {
            return null;
        }

        return [
            'face_count' => $count,
            'low_light' => (bool) ($frame['low_light'] ?? false),
            'yaw' => $yaw === null ? null : (float) $yaw,
            'pitch' => $pitch === null ? null : (float) $pitch,
            'ear' => $ear === null ? null : (float) $ear,
            'descriptor' => $descriptor === null ? null : array_map('floatval', $descriptor),
        ];
    }
}
