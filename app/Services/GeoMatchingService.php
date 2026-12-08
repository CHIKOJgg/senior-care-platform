<?php

declare(strict_types=1);

namespace App\Services;

class GeoMatchingService
{
    public const EARTH_RADIUS_KM = 6371.0;
    public const EARTH_RADIUS_METERS = 6371000.0;
    public const DEFAULT_GEOFENCE_RADIUS_METERS = 150.0;

    /**
     * Calculate distance between two coordinates in kilometers using Haversine formula.
     * Uses numerical clamping to avoid NaN on antipodal points.
     */
    public static function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLon / 2) * sin($dLon / 2);

        // Clamping to avoid NaN on antipodal points or floating point inaccuracies
        $a = max(0.0, min(1.0, $a));

        $c = 2 * atan2(sqrt($a), sqrt(1.0 - $a));

        return round(self::EARTH_RADIUS_KM * $c, 4);
    }

    /**
     * Calculate distance between two coordinates in meters using Haversine formula.
     */
    public static function calculateDistanceMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLon / 2) * sin($dLon / 2);

        $a = max(0.0, min(1.0, $a));

        $c = 2 * atan2(sqrt($a), sqrt(1.0 - $a));

        return round(self::EARTH_RADIUS_METERS * $c, 2);
    }

    /**
     * Check whether two points are within the allowed geofence radius (in meters).
     */
    public static function isWithinGeofence(
        float $lat1,
        float $lon1,
        float $lat2,
        float $lon2,
        float $radiusMeters = self::DEFAULT_GEOFENCE_RADIUS_METERS
    ): bool {
        return self::calculateDistanceMeters($lat1, $lon1, $lat2, $lon2) <= $radiusMeters;
    }

    /**
     * Alias for isWithinGeofence as defined in SCOPE.md.
     */
    public static function isWithinRadius(
        float $lat1,
        float $lon1,
        float $lat2,
        float $lon2,
        float $radiusMeters = self::DEFAULT_GEOFENCE_RADIUS_METERS
    ): bool {
        return self::isWithinGeofence($lat1, $lon1, $lat2, $lon2, $radiusMeters);
    }

    /**
     * Secret word validation proxy (SCOPE.md deliverable).
     */
    public static function validateSecretWord(string $entered, string $expected): bool
    {
        return SecurityService::verifyCode($entered, $expected);
    }

    /**
     * Rank volunteers for a request based on distance, rating and experience.
     *
     * The global radius is the hard server-side ceiling. A volunteer's own
     * radius_km can only narrow that ceiling, never widen it. Scoring still uses
     * the global Dmax so candidates remain comparable.
     */
    public static function rankVolunteers(array $request, array $volunteers, float $maxRadiusKm = 5.0): array
    {
        // A misconfigured/zero radius must not divide by zero or silently
        // disable matching. Fall back to the product default.
        if ($maxRadiusKm <= 0.0) {
            $maxRadiusKm = 5.0;
        }

        $ranked = [];

        foreach ($volunteers as $v) {
            // getVerified() already filters these, but snapshots/tests may pass
            // raw profile rows; keep the ranking boundary explicit.
            if (array_key_exists('is_verified', $v) && (int)$v['is_verified'] !== 1) {
                continue;
            }
            if (!empty($v['is_restricted'])) {
                continue;
            }

            $dist = self::calculateDistance(
                (float)$request['latitude'],
                (float)$request['longitude'],
                (float)$v['latitude'],
                (float)$v['longitude']
            );

            $distanceLimit = $maxRadiusKm;
            if (isset($v['radius_km']) && is_numeric($v['radius_km'])) {
                $volunteerRadius = (float)$v['radius_km'];
                if ($volunteerRadius > 0.0) {
                    $distanceLimit = min($maxRadiusKm, $volunteerRadius);
                }
            }

            if ($dist > $distanceLimit) {
                continue;
            }

            // Weights
            $wDist = 0.5;
            $wRating = 0.3;
            $wKarma = 0.2;

            $distScore = max(0, 1 - ($dist / $maxRadiusKm));
            $ratingScore = min(1.0, ((float)$v['rating']) / 5.0);
            $karmaScore = min(1.0, ((int)$v['points']) / 500.0);

            $totalScore = ($wDist * $distScore) + ($wRating * $ratingScore) + ($wKarma * $karmaScore);

            $v['distance_km'] = $dist;
            $v['distance_meters'] = (int)($dist * 1000);
            $v['effective_radius_km'] = round($distanceLimit, 3);
            $v['distance_score'] = round($distScore, 4);
            $v['rating_score'] = round($ratingScore, 4);
            $v['karma_score'] = round($karmaScore, 4);
            $v['match_score'] = round($totalScore * 100, 1);

            $ranked[] = $v;
        }

        usort($ranked, fn($a, $b) => $b['match_score'] <=> $a['match_score']);

        return $ranked;
    }
}
