<?php

namespace App\Services\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Driver;
use App\Models\DriverTrip;
use App\Models\Order;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Maps\RoutePlanner;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI (2026-12-17) — the driver's navigation route for one of HIS active
 * orders, from the same RoutePlanner (same OSRM, same cache) as the admin
 * operations map.
 *
 * Leg from the real order status: assigned → to the store branch,
 * picked_up → to the customer; delivered / cancelled / reassigned → 409
 * (navigation ended). Origin: the GPS fix sent with the request, or the
 * driver's last reported position; either must be recent and accurate
 * (waffrli.routing.max_fix_age_seconds / max_accuracy_meters) and not mocked.
 *
 * Never returns a straight line as a road: when the router is off or fails,
 * `available` is false with a reason, and only a separately named
 * `straight_line_distance_m` is given. Times are free-flow estimates
 * (`eta_kind: estimated_without_traffic`), never live traffic.
 */
class DriverNavigationService
{
    public const LEG_TO_STORE = 'to_store';

    public const LEG_TO_CUSTOMER = 'to_customer';

    public const LEG_TO_OFFICE = 'to_office';

    public function __construct(protected DriverDeliveryService $deliveries, protected RoutePlanner $planner) {}

    /** @param  array{lat?: mixed, lng?: mixed, accuracy_m?: mixed, recorded_at?: mixed, is_mocked?: mixed}  $fix */
    public function route(Driver $driver, int|string $orderId, array $fix): array
    {
        $order = $this->deliveries->ownOrder($driver, $orderId)->loadMissing('branch');
        if (! in_array($order->status, OrderStatus::onTheRoadCases(), true)) {
            throw new BusinessRuleException(__('messages.driver.navigation_ended'), 409);
        }

        $leg = $order->status === OrderStatus::Assigned ? self::LEG_TO_STORE : self::LEG_TO_CUSTOMER;
        if ($leg === self::LEG_TO_STORE) {
            // 2026-12-26 (phase 6): asking for the way to the store is the evidence that the driver set off.
            // Never at the expense of the route itself.
            rescue(fn () => app(FulfilmentService::class)->markEnRoute($driver, $order));
        }
        $destination = $leg === self::LEG_TO_STORE
            ? self::point($order->branch?->lat, $order->branch?->lng)
            : self::point($order->delivery_lat, $order->delivery_lng);

        return $this->routeTo($driver, $fix, $destination, $leg === self::LEG_TO_STORE ? 'store_branch' : 'customer', [
            'order_id' => $order->id,
            'order_status' => $order->status->value,
            'leg' => $leg,
        ]);
    }

    /**
     * 2026-12-20 — route to the CURRENT trip destination: the office while
     * returning, otherwise the next open order's stop (same contract as
     * route(), plus trip_id; leg `to_office` for the return).
     */
    public function tripRoute(Driver $driver, array $fix): array
    {
        $trip = app(DriverTripService::class)->openTrip($driver->id);
        if ($trip === null) {
            throw new BusinessRuleException(__('messages.driver.trip.none'), 404);
        }
        if ($trip->status === DriverTrip::STATUS_RETURNING) {
            return ['trip_id' => $trip->id] + $this->routeTo($driver, $fix, self::point($trip->office_lat, $trip->office_lng), 'office', [
                'order_id' => null, 'order_status' => null, 'leg' => self::LEG_TO_OFFICE,
            ]);
        }
        $next = $trip->openTripOrders()->first();
        if ($next === null) {
            throw new BusinessRuleException(__('messages.driver.navigation_ended'), 409);
        }

        return ['trip_id' => $trip->id] + $this->route($driver, $next->order_id, $fix);
    }

    /** @param array<string, mixed> $leg order_id, order_status, leg */
    protected function routeTo(Driver $driver, array $fix, ?array $destination, string $kind, array $leg): array
    {
        [$origin, $originSource, $fixProblem] = $this->origin($driver, $fix);

        $base = $leg + [
            'destination' => $destination ? $destination + ['kind' => $kind] : null,
            'origin' => $origin ? $origin + ['source' => $originSource] : null,
            'eta_kind' => 'estimated_without_traffic',
            'computed_at' => now()->toIso8601String(),
        ];
        $unavailable = fn (string $reason, ?int $straight = null) => $base + [
            'available' => false, 'reason' => $reason, 'source' => null,
            'distance_m' => null, 'duration_s' => null, 'eta_at' => null,
            'straight_line_distance_m' => $straight,
            'geometry' => null, 'annotations' => null, 'steps' => [],
        ];

        if ($destination === null) {
            return $unavailable('destination_unavailable');
        }
        if ($origin === null) {
            return $unavailable($fixProblem);
        }

        $road = $this->planner->road([$origin['lat'], $origin['lng']], [$destination['lat'], $destination['lng']], detailed: true);
        if ($road === null) {
            return $unavailable('routing_unavailable', (int) round(RoutePlanner::haversine([$origin['lat'], $origin['lng']], [$destination['lat'], $destination['lng']])));
        }

        return $base + [
            'available' => true,
            'reason' => null,
            'source' => $road['source'],
            'distance_m' => $road['distance_m'],
            'duration_s' => $road['duration_s'],
            'eta_at' => $road['duration_s'] !== null ? now()->addSeconds($road['duration_s'])->toIso8601String() : null,
            'straight_line_distance_m' => null,
            'geometry' => $road['points'],
            'annotations' => $road['annotations'] ?? null,
            'steps' => $road['steps'] ?? [],
        ];
    }

    /** @return array{0: ?array{lat: float, lng: float}, 1: ?string, 2: ?string} [origin, source, problem] */
    public function origin(Driver $driver, array $fix): array
    {
        $maxAge = max(5, (int) config('waffrli.routing.max_fix_age_seconds', 30));
        $maxAccuracy = max(5, (int) config('waffrli.routing.max_accuracy_meters', 50));

        if (array_key_exists('lat', $fix) && $fix['lat'] !== null) {
            if (filter_var($fix['is_mocked'] ?? false, FILTER_VALIDATE_BOOL)) {
                return [null, null, 'mocked_location'];
            }
            $point = self::point($fix['lat'], $fix['lng'] ?? null);
            if ($point === null) {
                return [null, null, 'invalid_coordinates'];
            }
            if ((float) ($fix['accuracy_m'] ?? INF) > $maxAccuracy) {
                return [null, null, 'inaccurate_fix'];
            }
            $at = Carbon::parse((string) $fix['recorded_at']);
            if ($at->lt(now()->subSeconds($maxAge)) || $at->gt(now()->addSeconds(30))) {
                return [null, null, 'stale_fix'];
            }

            return [$point, 'device', null];
        }

        // No fix sent: the last position this driver reported, if recent.
        $at = $driver->last_location_at ? Carbon::parse($driver->last_location_at) : null;
        $point = self::point($driver->last_lat, $driver->last_lng);
        if ($point === null || $at === null || $at->lt(now()->subSeconds($maxAge))) {
            return [null, null, 'no_recent_fix'];
        }

        return [$point, 'last_reported', null];
    }

    /** @return array{lat: float, lng: float}|null */
    public static function point(mixed $lat, mixed $lng): ?array
    {
        if ($lat === null || $lng === null || ! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
        if (abs($lat) > 90 || abs($lng) > 180 || ($lat === 0.0 && $lng === 0.0)) {
            return null;
        }

        return ['lat' => $lat, 'lng' => $lng];
    }
}
