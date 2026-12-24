<?php

namespace App\Services\Fulfilment;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Services\Driver\DriverRecommendationService;
use App\Services\Maps\RoutePlanner;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI (2026-12-26, phase 6) — when to send a driver for an order being
 * prepared, and who could go. Advice only: an administrator always assigns
 * or offers.
 *
 *   recommended dispatch = expected ready − road travel time − arrival buffer
 *
 * Travel times come only from the configured road router (one request for all
 * candidates) and from positions younger than `dispatch.location_fresh_minutes`.
 * Without them nothing is estimated: the advice says why and the fixed rule
 * ("N minutes before ready") applies. Never used for distances or money.
 */
class DispatchAdvisor
{
    /** Drivers compared per order. */
    public const MAX_CANDIDATES = 10;

    public function __construct(protected DriverRecommendationService $drivers, protected RoutePlanner $routes) {}

    /**
     * @return array{available: bool, reason: ?string, expected_ready_at: string, fixed_alert_at: string, recommended_dispatch_at: ?string, buffer_minutes: int, best_driver_id: ?int, candidates: list<array<string, mixed>>}
     */
    public function advise(Order $order, OrderFulfilment $f, int $limit = self::MAX_CANDIDATES): array
    {
        $now = now();
        $ready = $f->state === FulfilmentState::Ready ? $f->ready_at : $f->current_ready_at;
        $buffer = $f->threshold('arrival_buffer_minutes');
        $freshMinutes = max(1, (int) PlatformSettings::get('dispatch.location_fresh_minutes'));
        $branch = $order->branch;

        // Bounded pool, fewest active orders and nearest first (air distance only shortlists).
        $pool = $this->drivers->recommend($order, min(self::MAX_CANDIDATES, max(1, $limit)))
            ->reject(fn (array $row) => $order->driver_id !== null && (int) $row['driver']->id === (int) $order->driver_id)->values();
        $origins = [];
        foreach ($pool as $row) {
            if ($this->isFresh($row['driver'], $now, $freshMinutes)) {
                $origins[$row['driver']->id] = [(float) $row['driver']->last_lat, (float) $row['driver']->last_lng];
            }
        }

        $enabled = (bool) PlatformSettings::get('fulfilment.smart_dispatch');
        $times = $enabled && $origins !== [] && $branch?->lat !== null
            ? $this->routes->travelSeconds($origins, [(float) $branch->lat, (float) $branch->lng]) : null;

        $candidates = $pool->map(function (array $row) use ($times, $now, $ready, $buffer, $origins) {
            /** @var Driver $driver */
            $driver = $row['driver'];
            $seconds = $times[$driver->id] ?? null;
            $eta = $seconds !== null ? $now->copy()->addSeconds($seconds) : null;

            return [
                'driver_id' => (int) $driver->id, 'name' => $driver->name, 'active_orders' => (int) $row['active_orders'],
                'location_at' => $driver->last_location_at?->toIso8601String(), 'location_fresh' => isset($origins[$driver->id]),
                'travel_minutes' => $seconds !== null ? (int) ceil($seconds / 60) : null,
                'travel_seconds' => $seconds,
                // If the driver left now. A driver with other orders goes there after them: a lower bound.
                'arrival_at' => $eta?->toIso8601String(),
                'estimate_is_minimum' => $seconds !== null && $row['active_orders'] > 0,
                'waiting_minutes' => $eta !== null ? (int) max(0, floor($eta->diffInSeconds($ready, false) / 60)) : null,
                'late_minutes' => $eta !== null ? (int) max(0, ceil($ready->diffInSeconds($eta, false) / 60)) : null,
                'recommended_dispatch_at' => $seconds !== null ? $ready->copy()->subSeconds($seconds)->subMinutes($buffer)->toIso8601String() : null,
            ];
        })->sort(fn (array $a, array $b) => [$a['active_orders'] > 0, $a['travel_seconds'] ?? PHP_INT_MAX, $a['driver_id']] <=> [$b['active_orders'] > 0, $b['travel_seconds'] ?? PHP_INT_MAX, $b['driver_id']])->values()->all();

        $best = collect($candidates)->first(fn (array $c) => $c['travel_seconds'] !== null);
        $reason = match (true) {
            $best !== null => null,
            ! $enabled => 'disabled',
            $candidates === [] => 'no_driver',
            $origins === [] => 'no_fresh_location',
            default => 'routing_unavailable',
        };

        return [
            'available' => $best !== null,
            'reason' => $reason,
            'expected_ready_at' => $ready->toIso8601String(),
            'fixed_alert_at' => $f->current_ready_at->copy()->subMinutes($f->threshold('unassigned_alert_minutes'))->toIso8601String(),
            'recommended_dispatch_at' => $best['recommended_dispatch_at'] ?? null,
            'buffer_minutes' => $buffer,
            'best_driver_id' => $best['driver_id'] ?? null,
            'candidates' => $candidates,
        ];
    }

    /**
     * Stores the current advice: without a driver, when to send one (an
     * earlier alert than the fixed rule when the nearest driver is far); with
     * a driver, when they reach the store. Runs in a queued job, never inside
     * an order transaction; ignored when the order changed meanwhile.
     */
    public function refresh(int $orderId): void
    {
        $order = Order::query()->with(['branch', 'driver'])->find($orderId);
        $f = OrderFulfilment::query()->where('order_id', $orderId)->first();
        if ($order === null || $f === null) {
            return;
        }
        if ($order->status === OrderStatus::Assigned && $order->driver !== null && $f->store_arrived_at === null) {
            app(FulfilmentMonitor::class)->storeDispatchEstimate($orderId, (int) $f->revision, (int) $order->driver_id, null, $this->driverArrival($order));

            return;
        }
        if ($order->status !== OrderStatus::Accepted || $f->state !== FulfilmentState::Preparing) {
            return;
        }
        $advice = $this->advise($order, $f);

        app(FulfilmentMonitor::class)->storeDispatchEstimate($orderId, (int) $f->revision, null,
            $advice['recommended_dispatch_at'] !== null ? Carbon::parse($advice['recommended_dispatch_at']) : null,
            ['kind' => 'dispatch', 'available' => $advice['available'], 'reason' => $advice['reason'], 'driver_id' => $advice['best_driver_id'],
                'travel_seconds' => collect($advice['candidates'])->firstWhere('driver_id', $advice['best_driver_id'])['travel_seconds'] ?? null,
                'candidates' => count($advice['candidates'])]);
    }

    /**
     * When the assigned driver can reach the store: from now, by road, from a
     * fresh position. A driver with other open orders may stop there first,
     * so the time is then a minimum. No position or no route: no estimate.
     *
     * @return array{kind: string, available: bool, reason: ?string, driver_id: int, travel_seconds: ?int, arrival_at: ?string, is_minimum: bool}
     */
    public function driverArrival(Order $order): array
    {
        $driver = $order->driver;
        $fresh = $this->isFresh($driver, now(), max(1, (int) PlatformSettings::get('dispatch.location_fresh_minutes')));
        $enabled = (bool) PlatformSettings::get('fulfilment.smart_dispatch');
        $seconds = $enabled && $fresh && $order->branch?->lat !== null
            ? ($this->routes->travelSeconds([$driver->id => [(float) $driver->last_lat, (float) $driver->last_lng]], [(float) $order->branch->lat, (float) $order->branch->lng])[$driver->id] ?? null) : null;

        return [
            'kind' => 'arrival', 'available' => $seconds !== null,
            'reason' => match (true) {
                $seconds !== null => null,
                ! $enabled => 'disabled',
                ! $fresh => 'no_fresh_location',
                default => 'routing_unavailable',
            },
            'driver_id' => (int) $driver->id, 'travel_seconds' => $seconds,
            'arrival_at' => $seconds !== null ? now()->addSeconds($seconds)->toIso8601String() : null,
            'is_minimum' => $seconds !== null && Order::query()->where('driver_id', $driver->id)->whereKeyNot($order->id)->whereIn('status', OrderStatus::onTheRoad())->exists(),
        ];
    }

    private function isFresh(Driver $driver, Carbon $now, int $minutes): bool
    {
        return $driver->last_lat !== null && $driver->last_lng !== null && $driver->last_location_at !== null
            && Carbon::parse($driver->last_location_at)->gte($now->copy()->subMinutes($minutes));
    }
}
