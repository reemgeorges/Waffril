<?php

namespace App\Services\Driver;

use App\Models\DriverTrip;
use App\Support\Settings\PlatformSettings;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-30) — delivery, return and total distance per driver, from
 * completed trips (the same figures as DriverTrip::deliveryMeters() and
 * payableReturnMeters()). A road shared by several orders is stored once per
 * trip, so it counts once. Not counted: open and cancelled trips, driving
 * after the return was chosen, voided returns and unresolved routing.
 * `incomplete` counts trips whose delivery or return distance is unknown.
 *
 * A period is business days (platform timezone) of the trip's completion.
 */
final class DriverDistanceTotals
{
    private const DELIVERY = "CASE WHEN t.distance_basis = 'estimated' THEN COALESCE(t.estimated_distance_m, 0) WHEN t.actual_distance_m > t.return_actual_distance_m THEN t.actual_distance_m - t.return_actual_distance_m ELSE 0 END";

    private const RETURN = "CASE WHEN t.return_started_at IS NOT NULL AND t.return_lock_status = 'locked' THEN COALESCE(t.return_locked_distance_m, 0) ELSE 0 END";

    private const INCOMPLETE = "CASE WHEN (t.return_started_at IS NOT NULL AND COALESCE(t.return_lock_status, '') <> 'locked') OR (COALESCE(t.distance_basis, '') <> 'estimated' AND t.gps_segments = 0 AND t.actual_distance_m = 0) THEN 1 ELSE 0 END";

    private static function trips(?string $from, ?string $until): Builder
    {
        $zone = PlatformSettings::timezone();

        return DB::table('driver_trips as t')->where('t.status', DriverTrip::STATUS_COMPLETED)
            ->when($from, fn ($q) => $q->where('t.completed_at', '>=', Carbon::parse($from, $zone)->startOfDay()->utc()))
            ->when($until, fn ($q) => $q->where('t.completed_at', '<', Carbon::parse($until, $zone)->startOfDay()->addDay()->utc()));
    }

    /** Adds delivery_total_m, return_total_m, distance_total_m and distance_incomplete to a drivers query (no query per row). */
    public static function addTo(EloquentBuilder $drivers, ?string $from = null, ?string $until = null): EloquentBuilder
    {
        $sum = fn (string $sql) => self::trips($from, $until)->whereColumn('t.driver_id', 'drivers.id')->selectRaw("COALESCE(SUM({$sql}), 0)");
        if ($drivers->getQuery()->columns === null) {
            $drivers->select('drivers.*');
        }

        return $drivers->selectSub($sum(self::DELIVERY), 'delivery_total_m')->selectSub($sum(self::RETURN), 'return_total_m')
            ->selectSub($sum('('.self::DELIVERY.') + ('.self::RETURN.')'), 'distance_total_m')->selectSub($sum(self::INCOMPLETE), 'distance_incomplete');
    }

    /** @return array{trips: int, delivery_m: int, return_m: int, total_m: int, incomplete_trips: int} */
    public static function for(int $driverId, ?string $from = null, ?string $until = null): array
    {
        $row = self::trips($from, $until)->where('t.driver_id', $driverId)
            ->selectRaw('COUNT(*) AS trips, COALESCE(SUM('.self::DELIVERY.'), 0) AS delivery_m, COALESCE(SUM('.self::RETURN.'), 0) AS return_m, COALESCE(SUM('.self::INCOMPLETE.'), 0) AS incomplete_trips')->first();

        return ['trips' => (int) $row->trips, 'delivery_m' => (int) $row->delivery_m, 'return_m' => (int) $row->return_m,
            'total_m' => (int) $row->delivery_m + (int) $row->return_m, 'incomplete_trips' => (int) $row->incomplete_trips];
    }
}
