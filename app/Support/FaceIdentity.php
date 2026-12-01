<?php

namespace App\Support;

/**
 * Compares face fingerprints (face-api.js descriptors: 128 numbers). The distance between two
 * fingerprints is small for the same person and larger for different people; 0.6 is the
 * library's usual cut-off.
 *
 * A check against the enrolled face passes at MATCH_DISTANCE or less, passes with a flag for
 * the instructor up to WEAK_MATCH_DISTANCE, and fails above it. Measured on 22 faces of
 * different people cropped from face-api's sample photos (not frontal, not webcam pictures):
 * 3 of 210 pairs came within 0.5 and 16 within 0.6, so a stranger rarely passes unflagged.
 */
final class FaceIdentity
{
    public const DESCRIPTOR_LENGTH = 128;

    /** At or under this, the face is the enrolled student's. */
    public const MATCH_DISTANCE = 0.5;

    /** Over MATCH_DISTANCE and at or under this, it passes with a weak-match flag. Over it fails. */
    public const WEAK_MATCH_DISTANCE = 0.6;

    public const MATCH = 'match';

    public const WEAK = 'weak';

    public const MISMATCH = 'mismatch';

    public static function isDescriptor(mixed $value): bool
    {
        if (! is_array($value) || count($value) !== self::DESCRIPTOR_LENGTH || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $number) {
            if (! is_int($number) && ! is_float($number)) {
                return false;
            }
            if (! is_finite((float) $number) || abs((float) $number) > 10) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function distance(array $a, array $b): float
    {
        if (count($a) !== count($b) || $a === []) {
            return INF;
        }

        $sum = 0.0;
        foreach ($a as $i => $value) {
            $d = (float) $value - (float) $b[$i];
            $sum += $d * $d;
        }

        return sqrt($sum);
    }

    /**
     * The average of several fingerprints of one face.
     *
     * @param  list<list<float>>  $descriptors
     * @return list<float>
     */
    public static function mean(array $descriptors): array
    {
        $mean = array_fill(0, self::DESCRIPTOR_LENGTH, 0.0);
        foreach ($descriptors as $descriptor) {
            foreach ($descriptor as $i => $value) {
                $mean[$i] += (float) $value / count($descriptors);
            }
        }

        return array_map(fn (float $v) => round($v, 6), $mean);
    }

    /** MATCH, WEAK or MISMATCH for a distance from the enrolled face. */
    public static function verdict(float $distance): string
    {
        return match (true) {
            $distance <= self::MATCH_DISTANCE => self::MATCH,
            $distance <= self::WEAK_MATCH_DISTANCE => self::WEAK,
            default => self::MISMATCH,
        };
    }
}
