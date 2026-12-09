<?php

namespace App\Services\Driver;

use App\Services\Functional\Geo\GeoService;

/** Conservative GPS sampling, not map-matched road mileage or payroll. */
final class MovementMath
{
    public const MAX_ACCURACY_M = 50;
    public const MAX_GAP_SECONDS = 90;
    public const MAX_SPEED_MPS = 35; // 126 km/h; review with field tests.

    public static function meters(float $lat1, float $lng1, float $accuracy1, float $lat2, float $lng2, float $accuracy2, float $seconds): ?int
    {
        if ($seconds <= 0 || $seconds > self::MAX_GAP_SECONDS || min($accuracy1, $accuracy2) <= 0 || max($accuracy1, $accuracy2) > self::MAX_ACCURACY_M) {
            return null;
        }
        $distance = GeoService::distanceInMeters($lat1, $lng1, $lat2, $lng2);
        if (! is_finite($distance) || $distance / $seconds > self::MAX_SPEED_MPS) {
            return null;
        }
        // Suppress jitter. Real short moves may be undercounted; calibrate in the field.
        if ($distance <= max(5, $accuracy1, $accuracy2)) {
            return 0;
        }

        return (int) round($distance);
    }

    /** Same order AND same assignment AND same phase at both GPS observations. */
    public static function commonOrders(array $before, array $after): array
    {
        return array_filter($after, fn ($value, $id) => isset($before[$id]) && $before[$id] === $value, ARRAY_FILTER_USE_BOTH);
    }
}
