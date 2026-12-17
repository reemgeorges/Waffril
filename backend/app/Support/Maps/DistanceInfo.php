<?php

namespace App\Support\Maps;

use App\Models\Driver;
use App\Services\Maps\RoutePlanner;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI (2026-12-17) — labels for the distances the driver app shows, so a
 * straight-line figure is never mistaken for a road distance. Existing
 * fields keep their meaning; these are additive.
 *
 * - delivery.distance_km: store branch → customer, the figure used for the
 *   delivery fee, measured by orders.distance_method (haversine = straight line).
 * - driver_distance: driver's last reported position → the branch, straight
 *   line, only when that position is recent. Road distance and travel time
 *   come from GET /api/v1/driver/orders/{order}/route.
 */
final class DistanceInfo
{
    public static function basis(?string $method): string
    {
        return match ($method) {
            null, '', 'haversine' => 'straight_line',
            default => $method,
        };
    }

    /** @return array{straight_line_m: int, basis: string, as_of: string}|null */
    public static function driverTo(?Driver $driver, mixed $lat, mixed $lng): ?array
    {
        if (! $driver || $driver->last_lat === null || $driver->last_lng === null || ! $driver->last_location_at
            || $lat === null || $lng === null) {
            return null;
        }
        $at = Carbon::parse($driver->last_location_at);
        if ($at->lt(now()->subMinutes((int) config('waffrli.driver_map.stale_after_minutes', 10)))) {
            return null;
        }

        return [
            'straight_line_m' => (int) round(RoutePlanner::haversine([(float) $driver->last_lat, (float) $driver->last_lng], [(float) $lat, (float) $lng])),
            'basis' => 'straight_line',
            'as_of' => $at->toIso8601String(),
        ];
    }
}
