<?php

namespace App\Services\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\DriverTrip;
use App\Models\DriverTripOrder;
use App\Models\Order;
use App\Notifications\DriverTripUpdate;
use App\Services\Audit\AdminAudit;
use App\Services\Maps\RoutePlanner;
use App\Services\Realtime\Notify;
use App\Support\Money\Money;
use App\Support\Settings\PlatformSettings;
use App\Support\Trips\DriverPayPolicy;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-20) — driver trips.
 *
 * Lifecycle
 *  - The first order assigned to a driver without an open trip starts one,
 *    from the office when the driver's recent GPS fix is at the office (or
 *    there is no fix), otherwise from the recorded location.
 *  - Further orders join the open trip (multiple simultaneous orders). A
 *    driver picks up and delivers them in any sequence; each order keeps its
 *    own status and timestamps here (DriverTripOrder).
 *  - Delivering never completes the trip. When no order is open the driver
 *    chooses: return to the office, or end the trip where they are. A trip
 *    whose return is required (policy or admin request) cannot end without
 *    it except by a recorded admin override.
 *  - Choosing the return completes the trip at once (2026-12-30) with the
 *    locked road distance to the office; no arrival is needed, and the next
 *    order starts a new trip.
 *
 * Distance (meters)
 *  - Actual: validated GPS segments from DriverMovementService, added ONCE
 *    per segment to the open trip (never per order, so shared segments are
 *    not double counted); the part driven while returning is kept apart.
 *  - Estimated: road estimates (RoutePlanner, OSRM when configured) of the
 *    visited stops in order (start → stores/customers in the real sequence
 *    → office), computed when the trip is finalized; a straight-line
 *    fallback is labelled as such. Never presented as actual.
 *  - Payable: chosen by the pay policy snapshot (actual; estimated only
 *    when allowed and there is no GPS distance; return only when it
 *    happened and is payable).
 *
 * Earnings are computed only when driver pay is enabled, from the policy
 * snapshotted at finalization; settlement is review → approve → settle,
 * each step locked and audited, and a settled trip never changes. Customer
 * fees, totals, coupons and order history are never touched.
 */
class DriverTripService
{
    /** How long the scheduler keeps asking for the road distance of a completed return; later only "recalculate" does. */
    public const ROUTING_RETRY_DAYS = 7;

    public function __construct(protected RoutePlanner $planner) {}

    public function openTrip(int $driverId, bool $lock = false): ?DriverTrip
    {
        return DriverTrip::query()->where('driver_id', $driverId)->open()
            ->when($lock, fn ($q) => $q->lockForUpdate())->orderByDesc('id')->first();
    }

    /* ------------------------------------------------------------------
     * Order lifecycle hook (OrderStateMachine::transition, same transaction).
     * ------------------------------------------------------------------ */

    public function onTransition(Order $order, OrderStatus $from, OrderStatus $to, ?int $previousDriverId): void
    {
        $driverId = $order->driver_id !== null ? (int) $order->driver_id : null;

        // Reassigned / unassigned: the order leaves the previous driver's trip.
        if ($previousDriverId !== null && $previousDriverId !== $driverId) {
            $this->closeTripOrder($previousDriverId, $order, DriverTripOrder::OUTCOME_REASSIGNED);
        }

        if ($driverId === null) {
            return;
        }

        match ($to) {
            OrderStatus::Assigned => $previousDriverId !== $driverId ? $this->attach($order, $driverId) : null,
            OrderStatus::PickedUp => $this->stamp($driverId, $order, ['picked_up_at' => now()], ['type' => 'store', 'order_id' => $order->id, 'lat' => $order->branch?->lat, 'lng' => $order->branch?->lng]),
            OrderStatus::DriverArrived => $this->stamp($driverId, $order, ['arrived_at' => now()]),
            OrderStatus::Delivered => $this->stamp($driverId, $order, ['delivered_at' => now(), 'outcome' => DriverTripOrder::OUTCOME_DELIVERED], ['type' => 'customer', 'order_id' => $order->id, 'lat' => $order->delivery_lat, 'lng' => $order->delivery_lng]),
            OrderStatus::Cancelled => $this->closeTripOrder($driverId, $order, DriverTripOrder::OUTCOME_CANCELLED),
            default => null,
        };
    }

    /**
     * 2026-12-24 (phase 5): re-attach an ACTIVE order (assigned / picked up / arrived) that has no open
     * trip link, for `waffrli:trips-reconcile --apply`. Never touches delivered, cancelled or settled data.
     */
    public function reattach(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            if ($order->driver_id === null || ! in_array($order->status, OrderStatus::onTheRoadCases(), true) || $this->isLinked($order)) {
                return false;
            }
            $this->attach($order, (int) $order->driver_id);

            return true;
        });
    }

    /** Whether the order has an open link to an open trip of its current driver. */
    public function isLinked(Order $order): bool
    {
        return DriverTripOrder::query()->where('order_id', $order->id)->whereNull('detached_at')
            ->whereHas('trip', fn ($q) => $q->where('driver_id', $order->driver_id)->whereIn('status', DriverTrip::OPEN_STATUSES))->exists();
    }

    protected function attach(Order $order, int $driverId): void
    {
        Driver::query()->whereKey($driverId)->lockForUpdate()->first();
        $trip = $this->openTrip($driverId, lock: true);
        // An open trip idle past the auto-close time (no order, no decision) is closed first,
        // so a new order starts a new trip instead of joining an old one. A trip still
        // `returning` (chosen before 2026-12-30) is closed the same way: its locked return stays
        // counted and is never voided by a later order.
        if ($trip !== null && ($trip->status === DriverTrip::STATUS_RETURNING || $this->isIdle($trip))) {
            $this->complete($trip, $this->idleCompletion($trip), $this->lastStop($trip));
            $closed = $trip;
            DB::afterCommit(fn () => $this->finalize($closed));
            $trip = null;
        }
        $trip ??= $this->start($driverId);

        $exists = DriverTripOrder::query()->where('driver_trip_id', $trip->id)->where('order_id', $order->id)->first();
        if ($exists !== null) {
            // Same order back to the same trip (unassigned then reassigned): reopen it.
            $exists->forceFill(['outcome' => null, 'detached_at' => null, 'attached_at' => now()])->save();

            return;
        }
        DriverTripOrder::query()->create([
            'driver_trip_id' => $trip->id,
            'order_id' => $order->id,
            'sequence' => (int) DriverTripOrder::query()->where('driver_trip_id', $trip->id)->max('sequence') + 1,
            'attached_at' => now(),
        ]);
    }

    protected function start(int $driverId): DriverTrip
    {
        $driver = Driver::query()->findOrFail($driverId);
        $office = DriverPayPolicy::office();
        $fix = $this->recentFix($driver, 300);

        if ($fix !== null && ($office === null || RoutePlanner::haversine([$fix['lat'], $fix['lng']], [$office['lat'], $office['lng']]) > $office['arrival_radius_m'])) {
            [$source, $point] = [DriverTrip::START_RECORDED, $fix];
        } elseif ($office !== null) {
            [$source, $point] = [DriverTrip::START_OFFICE, ['lat' => $office['lat'], 'lng' => $office['lng']]];
        } else {
            [$source, $point] = [DriverTrip::START_UNKNOWN, null];
        }

        return DriverTrip::query()->create([
            'driver_id' => $driverId,
            'status' => DriverTrip::STATUS_ACTIVE,
            'start_source' => $source,
            'start_lat' => $point['lat'] ?? null,
            'start_lng' => $point['lng'] ?? null,
            'started_at' => now(),
            'office_name' => $office['name'] ?? null,
            'office_lat' => $office['lat'] ?? null,
            'office_lng' => $office['lng'] ?? null,
            'return_required' => DriverPayPolicy::returnRequired(),
            'stops' => $point ? [['type' => $source === DriverTrip::START_OFFICE ? 'office' : 'start', 'lat' => $point['lat'], 'lng' => $point['lng'], 'at' => now()->toIso8601String()]] : [],
        ]);
    }

    protected function stamp(int $driverId, Order $order, array $values, ?array $stop = null): void
    {
        $trip = $this->openTrip($driverId, lock: true);
        if ($trip === null) {
            return;
        }
        $row = DriverTripOrder::query()->where('driver_trip_id', $trip->id)->where('order_id', $order->id)->first();
        if ($row === null) {
            return;
        }
        $row->forceFill($values)->save();
        if ($stop !== null && is_numeric($stop['lat']) && is_numeric($stop['lng'])) {
            $trip->forceFill(['stops' => array_merge($trip->stops ?? [], [[
                'type' => $stop['type'], 'order_id' => $stop['order_id'], 'lat' => (float) $stop['lat'], 'lng' => (float) $stop['lng'], 'at' => now()->toIso8601String(),
            ]])])->save();
        }
    }

    protected function closeTripOrder(int $driverId, Order $order, string $outcome): void
    {
        $trip = $this->openTrip($driverId, lock: true);
        if ($trip === null) {
            return;
        }
        DriverTripOrder::query()->where('driver_trip_id', $trip->id)->where('order_id', $order->id)->whereNull('outcome')
            ->update(['outcome' => $outcome, 'detached_at' => now(), 'updated_at' => now()]);

        // A trip that never carried anything (its only order went elsewhere) is cancelled quietly.
        $carried = DriverTripOrder::query()->where('driver_trip_id', $trip->id)
            ->where(fn ($q) => $q->whereNull('outcome')->orWhere('outcome', DriverTripOrder::OUTCOME_DELIVERED)->orWhereNotNull('picked_up_at'))->exists();
        if (! $carried && $trip->actual_distance_m === 0) {
            $trip->forceFill(['status' => DriverTrip::STATUS_CANCELLED, 'completion' => DriverTrip::COMPLETION_NO_ORDERS, 'completed_at' => now()])->save();
        }
    }

    /* ------------------------------------------------------------------
     * GPS distance (DriverMovementService, under the driver's row lock).
     * ------------------------------------------------------------------ */

    /** Identifies the open trip and its current part (delivery / this return); null without an open trip. */
    public function movementContext(int $driverId): ?string
    {
        $trip = DB::table('driver_trips')->where('driver_id', $driverId)->whereIn('status', DriverTrip::OPEN_STATUSES)
            ->orderByDesc('id')->first(['id', 'status', 'return_started_at']);

        return $trip === null ? null : $trip->id.'|'.$trip->status.'|'.$trip->return_started_at;
    }

    /**
     * Adds measured metres to the trip (and part) they were driven in, see movementContext(). A trip that
     * was completed meanwhile is never changed; metres driven before a return started stay delivery distance.
     */
    public function recordDistance(int $driverId, int $meters, ?string $context): void
    {
        if ($meters <= 0 || $context === null) {
            return;
        }
        [$tripId, , $returnStartedAt] = explode('|', $context);
        $returning = $returnStartedAt !== '' && $this->movementContext($driverId) === $context;
        DB::table('driver_trips')->where('id', (int) $tripId)->where('driver_id', $driverId)->whereIn('status', DriverTrip::OPEN_STATUSES)->update([
            'actual_distance_m' => DB::raw('actual_distance_m + '.$meters),
            'return_actual_distance_m' => DB::raw('return_actual_distance_m + '.($returning ? $meters : 0)),
            'gps_segments' => DB::raw('gps_segments + 1'),
            'updated_at' => now(),
        ]);
    }

    /* ------------------------------------------------------------------
     * Driver actions.
     * ------------------------------------------------------------------ */

    /**
     * «العودة إلى المكتب» (2026-12-23, completes the trip since 2026-12-30).
     *
     * In ONE transaction, under the driver's row lock: no unfinished order,
     * a valid position now, the origin and office are stored and the trip is
     * completed. An order assigned before that refuses the return; one
     * assigned after it starts the next trip. Then the OSRM road distance is
     * locked once from the stored origin; while routing is unavailable it
     * stays pending and is retried from that same origin. The driver does not
     * have to go to the office, and nothing driven afterwards counts.
     *
     * Idempotent: a repeated call answers with the same trip.
     *
     * @param  array{lat?: mixed, lng?: mixed, accuracy_m?: mixed, recorded_at?: mixed, is_mocked?: mixed}  $fix
     */
    public function startReturn(Driver $driver, array $fix = []): DriverTrip
    {
        $trip = DB::transaction(function () use ($driver, $fix) {
            Driver::query()->whereKey($driver->id)->lockForUpdate()->first();
            $trip = $this->openTrip($driver->id, lock: true);
            $this->refuseUnfinishedOrders($driver->id, 'messages.driver.trip.orders_open_return');
            if ($trip === null) {
                return $this->lastReturn($driver->id) ?? throw new BusinessRuleException(__('messages.driver.trip.none'), 404);
            }
            if ($trip->status === DriverTrip::STATUS_RETURNING) {
                // Chosen before 2026-12-30: same locked distance, completed now.
                return $this->complete($trip, DriverTrip::COMPLETION_RETURN_LOCKED, $this->lastStop($trip));
            }
            if (DriverPayPolicy::office() === null && $trip->office_lat === null) {
                throw new BusinessRuleException(__('messages.driver.trip.no_office'), 409, errorCode: 'office_not_configured');
            }
            if ($trip->office_lat === null) {
                $office = DriverPayPolicy::office();
                $trip->forceFill(['office_name' => $office['name'], 'office_lat' => $office['lat'], 'office_lng' => $office['lng']]);
            }
            // The driver's current VALID position: the fix sent now, else the last reported one if recent.
            [$origin, $source, $problem] = app(DriverNavigationService::class)->origin(Driver::query()->findOrFail($driver->id), $fix);
            if ($origin === null) {
                throw new BusinessRuleException(__('messages.driver.trip.return_location_required', ['reason' => __('messages.driver.trip.location_reasons.'.$problem)]), 422, errorCode: 'return_location_required');
            }
            $recordedAt = $source === 'device' ? Carbon::parse((string) $fix['recorded_at']) : Carbon::parse((string) Driver::query()->whereKey($driver->id)->value('last_location_at'));
            $trip->forceFill([
                'return_started_at' => now(),
                'return_origin_lat' => $origin['lat'], 'return_origin_lng' => $origin['lng'],
                'return_origin_source' => $source, 'return_origin_recorded_at' => $recordedAt,
                'return_destination_lat' => $trip->office_lat, 'return_destination_lng' => $trip->office_lng,
                'return_lock_status' => DriverTrip::LOCK_PENDING,
                'return_straight_line_m' => (int) round(RoutePlanner::haversine([$origin['lat'], $origin['lng']], [(float) $trip->office_lat, (float) $trip->office_lng])),
                'stops' => array_merge($trip->stops ?? [], [['type' => 'return_start', 'lat' => $origin['lat'], 'lng' => $origin['lng'], 'at' => now()->toIso8601String()]]),
            ]);

            return $this->complete($trip, DriverTrip::COMPLETION_RETURN_LOCKED, null);
        });

        // Locks the distance (or leaves it pending), then computes the earnings with it.
        return $this->finalize($trip);
    }

    /** Orders this driver is still responsible for, whatever trip they are in. Offers not accepted yet are not assigned. */
    public static function unfinishedOrders(int $driverId): int
    {
        return Order::query()->where('driver_id', $driverId)->whereIn('status', OrderStatus::onTheRoad())->count();
    }

    private function refuseUnfinishedOrders(int $driverId, string $message = 'messages.driver.trip.orders_open'): void
    {
        $count = self::unfinishedOrders($driverId);
        if ($count > 0) {
            throw new BusinessRuleException(__($message), 409, errorCode: 'orders_open', current: ['unfinished_orders' => $count]);
        }
    }

    /** The driver's latest trip when it ended with a return: the answer to a repeated tap, or to an older app's next step. */
    private function lastReturn(int $driverId): ?DriverTrip
    {
        $last = DriverTrip::query()->where('driver_id', $driverId)->orderByDesc('id')->first();

        return $last?->status === DriverTrip::STATUS_COMPLETED && $last->completion === DriverTrip::COMPLETION_RETURN_LOCKED ? $last : null;
    }

    /**
     * Compute and lock the road distance origin → office (outside any row
     * lock while routing). Only a PENDING lock is ever written, from its
     * stored origin; a locked distance is never recalculated.
     */
    public function lockReturnDistance(DriverTrip $trip): DriverTrip
    {
        $trip->refresh();
        if ($trip->return_lock_status !== DriverTrip::LOCK_PENDING || $trip->return_origin_lat === null || $trip->return_destination_lat === null) {
            return $trip;
        }
        $origin = [(float) $trip->return_origin_lat, (float) $trip->return_origin_lng];
        $road = $this->planner->road($origin, [(float) $trip->return_destination_lat, (float) $trip->return_destination_lng]);

        return DB::transaction(function () use ($trip, $road, $origin) {
            $locked = DriverTrip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
            if ($locked->return_lock_status !== DriverTrip::LOCK_PENDING
                || (float) $locked->return_origin_lat !== $origin[0] || (float) $locked->return_origin_lng !== $origin[1]) {
                return $locked; // already locked, voided or re-anchored meanwhile
            }
            if ($road === null || ($road['distance_m'] ?? null) === null) {
                $locked->forceFill(['return_lock_attempts' => $locked->return_lock_attempts + 1])->save();

                return $locked;
            }
            $locked->forceFill([
                'return_lock_status' => DriverTrip::LOCK_LOCKED,
                'return_locked_distance_m' => (int) $road['distance_m'],
                'return_locked_duration_s' => $road['duration_s'] ?? null,
                'return_lock_source' => (string) $road['source'],
                'return_locked_at' => now(),
                'return_lock_attempts' => $locked->return_lock_attempts + 1,
            ])->save();

            return $locked;
        });
    }

    /** @param array{lat?: mixed, lng?: mixed, accuracy_m?: mixed, recorded_at?: mixed} $fix */
    public function finishWithoutReturn(Driver $driver, array $fix = []): DriverTrip
    {
        $trip = DB::transaction(function () use ($driver, $fix) {
            Driver::query()->whereKey($driver->id)->lockForUpdate()->first();
            $open = $this->openTrip($driver->id, lock: true);
            // 2026-12-23: after choosing "Return to office" the driver may end the trip anywhere;
            // the locked return distance is recognized without physical arrival.
            if ($open !== null && $open->status === DriverTrip::STATUS_RETURNING) {
                return $this->complete($open, DriverTrip::COMPLETION_RETURN_LOCKED, $this->fixOrLast($driver, $fix));
            }
            // An older app ends the trip after "return": it is already completed.
            if ($open === null && ($last = $this->lastReturn($driver->id)) !== null) {
                return $last;
            }
            $trip = $this->decisionTrip($driver);
            if ($trip->return_required) {
                throw new BusinessRuleException(__('messages.driver.trip.return_required'), 409, errorCode: 'return_required');
            }
            $end = $this->fixOrLast($driver, $fix);

            return $this->complete($trip, DriverTrip::COMPLETION_NO_RETURN, $end);
        });

        return $this->finalize($trip);
    }

    public function arriveAtOffice(Driver $driver, array $fix = []): DriverTrip
    {
        $trip = DB::transaction(function () use ($driver, $fix) {
            Driver::query()->whereKey($driver->id)->lockForUpdate()->first();
            $trip = $this->openTrip($driver->id, lock: true);
            // An older app confirms the arrival after "return": the trip is already completed, nothing changes.
            if ($trip === null && ($last = $this->lastReturn($driver->id)) !== null) {
                return $last;
            }
            if ($trip === null || $trip->status !== DriverTrip::STATUS_RETURNING) {
                throw new BusinessRuleException(__('messages.driver.trip.not_returning'), 409);
            }
            $point = $this->fixOrLast($driver, $fix, strict: true);
            $distance = $point !== null && $trip->office_lat !== null
                ? (int) round(RoutePlanner::haversine([$point['lat'], $point['lng']], [$trip->office_lat, $trip->office_lng])) : null;
            $radius = max(50, (int) (DriverPayPolicy::office()['arrival_radius_m'] ?? 300));
            if ($distance !== null && $distance > $radius + (int) ($point['accuracy_m'] ?? 0)) {
                throw new BusinessRuleException(__('messages.driver.trip.not_at_office', ['meters' => $distance]), 422, errorCode: 'not_at_office');
            }
            $trip->forceFill(['returned_at' => now(), 'return_arrival_distance_m' => $distance]);

            return $this->complete($trip, DriverTrip::COMPLETION_RETURNED, ['lat' => $trip->office_lat, 'lng' => $trip->office_lng]);
        });

        return $this->finalize($trip);
    }

    /** The open trip waiting for the driver's return decision (no open order). */
    protected function decisionTrip(Driver $driver): DriverTrip
    {
        Driver::query()->whereKey($driver->id)->lockForUpdate()->first();
        $trip = $this->openTrip($driver->id, lock: true);
        if ($trip === null) {
            throw new BusinessRuleException(__('messages.driver.trip.none'), 404);
        }
        if ($trip->status !== DriverTrip::STATUS_ACTIVE) {
            throw new BusinessRuleException(__('messages.driver.trip.already_returning'), 409, errorCode: 'already_returning');
        }
        $this->refuseUnfinishedOrders($driver->id);

        return $trip;
    }

    protected function complete(DriverTrip $trip, string $completion, ?array $end): DriverTrip
    {
        $stops = $trip->stops ?? [];
        if ($end !== null) {
            $stops[] = ['type' => $completion === DriverTrip::COMPLETION_RETURNED ? 'office' : 'end', 'lat' => (float) $end['lat'], 'lng' => (float) $end['lng'], 'at' => now()->toIso8601String()];
        }
        $trip->forceFill([
            'status' => DriverTrip::STATUS_COMPLETED,
            'completion' => $completion,
            'completed_at' => now(),
            'end_lat' => $end['lat'] ?? null,
            'end_lng' => $end['lng'] ?? null,
            'stops' => $stops,
            // 2026-12-23: return_actual_distance_m is the GPS movement AFTER choosing the return
            // (informational, never payable); it stays 0 when no return was chosen.
            'return_actual_distance_m' => $trip->return_started_at !== null ? $trip->return_actual_distance_m : 0,
        ])->save();

        return $trip;
    }

    /* ------------------------------------------------------------------
     * Admin actions.
     * ------------------------------------------------------------------ */

    public function requestReturn(DriverTrip $trip, Admin $admin): DriverTrip
    {
        $trip = DB::transaction(function () use ($trip, $admin) {
            $locked = DriverTrip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isOpen()) {
                throw new BusinessRuleException(__('messages.driver.trip.closed'), 409);
            }
            if ($locked->office_lat === null && DriverPayPolicy::office() === null) {
                throw new BusinessRuleException(__('messages.driver.trip.no_office'), 409);
            }
            $locked->forceFill(['return_required' => true, 'return_requested_by_admin_id' => $admin->id, 'return_requested_at' => now()])->save();
            AdminAudit::log('trip.return_requested', $locked, ['driver_id' => $locked->driver_id], $admin);

            return $locked;
        });
        if ($trip->driver) {
            Notify::send($trip->driver, new DriverTripUpdate('return_requested', $trip));
        }

        return $trip;
    }

    /** Override: end an open trip without the (required) return; the reason is recorded. */
    public function closeByAdmin(DriverTrip $trip, Admin $admin, string $reason): DriverTrip
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new BusinessRuleException(__('admin.trips.reason_required'), 422);
        }
        $trip = DB::transaction(function () use ($trip, $admin, $reason) {
            $locked = DriverTrip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isOpen()) {
                throw new BusinessRuleException(__('messages.driver.trip.closed'), 409);
            }
            if ($locked->openTripOrders()->exists()) {
                throw new BusinessRuleException(__('messages.driver.trip.orders_open'), 409, errorCode: 'orders_open');
            }
            $driver = Driver::query()->findOrFail($locked->driver_id);
            $locked->forceFill(['override_by_admin_id' => $admin->id, 'override_reason' => mb_substr($reason, 0, 500)]);
            $this->complete($locked, DriverTrip::COMPLETION_ADMIN, $this->fixOrLast($driver, []));
            AdminAudit::log('trip.closed_by_admin', $locked, ['driver_id' => $locked->driver_id, 'reason' => $reason, 'return_required' => $locked->return_required], $admin);

            return $locked;
        });
        if ($trip->driver) {
            Notify::send($trip->driver, new DriverTripUpdate('closed', $trip));
        }

        return $this->finalize($trip);
    }

    public function approve(DriverTrip $trip, Admin $admin): DriverTrip
    {
        return $this->settlementStep($trip, $admin, DriverTrip::SETTLEMENT_PENDING, function (DriverTrip $t) use ($admin) {
            $t->forceFill(['settlement_status' => DriverTrip::SETTLEMENT_APPROVED, 'approved_by_admin_id' => $admin->id, 'approved_at' => now()])->save();

            return 'trip.earnings_approved';
        });
    }

    /** Signed adjustment (stored units of the trip currency) before settlement; the total never goes negative. */
    public function adjust(DriverTrip $trip, Admin $admin, string $amount, string $reason): DriverTrip
    {
        if (trim($reason) === '' || ! is_numeric($amount)) {
            throw new BusinessRuleException(__('admin.trips.reason_required'), 422);
        }

        return $this->settlementStep($trip, $admin, [DriverTrip::SETTLEMENT_PENDING, DriverTrip::SETTLEMENT_APPROVED], function (DriverTrip $t) use ($amount, $reason) {
            $adjustment = Money::of($amount);
            $total = Money::of((string) $t->earnings_amount)->plus($adjustment);
            if ($total->isNegative()) {
                throw new BusinessRuleException(__('admin.trips.negative_total'), 422);
            }
            $t->forceFill([
                'adjustment_amount' => Money::toStorage($adjustment),
                'adjustment_reason' => mb_substr(trim($reason), 0, 500),
                'total_amount' => Money::toStorage($total),
                // An adjusted trip is reviewed again before payment.
                'settlement_status' => DriverTrip::SETTLEMENT_PENDING,
                'approved_by_admin_id' => null, 'approved_at' => null,
            ])->save();

            return 'trip.earnings_adjusted';
        });
    }

    public function settle(DriverTrip $trip, Admin $admin, ?string $reference = null): DriverTrip
    {
        return $this->settlementStep($trip, $admin, DriverTrip::SETTLEMENT_APPROVED, function (DriverTrip $t) use ($admin, $reference) {
            $t->forceFill([
                'settlement_status' => DriverTrip::SETTLEMENT_SETTLED, 'settled_by_admin_id' => $admin->id, 'settled_at' => now(),
                'settlement_reference' => $reference !== null && trim($reference) !== '' ? mb_substr(trim($reference), 0, 191) : null,
            ])->save();

            return 'trip.earnings_settled';
        });
    }

    /** Re-run estimates and earnings with the CURRENT policy (only before approval). */
    public function recalculate(DriverTrip $trip, Admin $admin): DriverTrip
    {
        $locked = DB::transaction(function () use ($trip) {
            $locked = DriverTrip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
            // Phase 6: a trip whose customer points were erased (closed account) keeps its amounts as they are.
            if (! $this->finalizable($locked, force: true) || collect($locked->stops ?? [])->contains('redacted', true)) {
                throw new BusinessRuleException(__('admin.trips.not_recalculable'), 409);
            }

            return $locked;
        });
        $fresh = $this->finalize($locked, force: true);
        if (! $this->finalizable($fresh, force: true)) {
            throw new BusinessRuleException(__('admin.trips.not_recalculable'), 409); // approved or settled meanwhile: unchanged
        }
        AdminAudit::log('trip.earnings_recalculated', $fresh, ['total' => $fresh->total_amount, 'payable_m' => $fresh->payable_distance_m], $admin);

        return $fresh;
    }

    protected function settlementStep(DriverTrip $trip, Admin $admin, string|array $from, \Closure $step): DriverTrip
    {
        return DB::transaction(function () use ($trip, $admin, $from, $step) {
            $locked = DriverTrip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== DriverTrip::STATUS_COMPLETED || ! in_array($locked->settlement_status, (array) $from, true)) {
                throw new BusinessRuleException(__('admin.trips.invalid_settlement_step'), 409);
            }
            $action = $step($locked);
            AdminAudit::log($action, $locked, [
                'driver_id' => $locked->driver_id, 'total' => $locked->total_amount, 'adjustment' => $locked->adjustment_amount,
                'reason' => $locked->adjustment_reason, 'reference' => $locked->settlement_reference,
            ], $admin);

            return $locked;
        });
    }

    /* ------------------------------------------------------------------
     * Finalization: estimates, payable distance, earnings (after commit).
     * ------------------------------------------------------------------ */

    /** Earnings are written once; a recalculation is possible only until an admin approved them. */
    protected function finalizable(DriverTrip $trip, bool $force): bool
    {
        return $trip->status === DriverTrip::STATUS_COMPLETED
            && ($force ? in_array($trip->settlement_status, [DriverTrip::SETTLEMENT_NA, DriverTrip::SETTLEMENT_PENDING], true) : $trip->pay_policy === null);
    }

    public function finalize(DriverTrip $trip, bool $force = false): DriverTrip
    {
        $trip->refresh();
        if (! $this->finalizable($trip, $force)) {
            return $trip;
        }

        // 2026-12-23: a return still waiting for routing is retried once more from its stored origin.
        if ($trip->return_started_at !== null && $trip->return_lock_status === DriverTrip::LOCK_PENDING) {
            $trip = $this->lockReturnDistance($trip);
            // Earnings wait for the return distance, so nobody approves them without it. The scheduler keeps
            // trying; an administrator can still compute them now ("recalculate").
            if (! $force && $trip->return_lock_status === DriverTrip::LOCK_PENDING) {
                return $trip;
            }
        }
        [$segments, $estimated, , $source] = $this->estimate($trip);
        $policy = DriverPayPolicy::snapshot();
        $delivered = $trip->tripOrders()->where('outcome', DriverTripOrder::OUTCOME_DELIVERED)->count();
        // The LOCKED return distance (OSRM at the moment the driver chose to return), whatever
        // the driver did afterwards; 0 when no return was chosen or routing is still pending.
        $returnM = (int) ($trip->payableReturnMeters() ?? 0);

        if ($trip->gps_segments > 0 && $trip->actual_distance_m > 0) {
            $basis = 'actual';
            // Delivery distance = validated GPS until the return was chosen (movement after it is excluded).
            $deliveryM = max(0, $trip->actual_distance_m - $trip->return_actual_distance_m);
        } elseif ($policy['allow_estimated_distance'] && $estimated !== null) {
            $basis = 'estimated';
            $deliveryM = (int) $estimated;
        } else {
            [$basis, $deliveryM] = ['none', 0];
        }
        $payableM = $deliveryM + ($policy['pay_return_distance'] ? $returnM : 0);

        $values = [
            'segments' => $segments,
            'estimated_distance_m' => $estimated,
            // Kept for older clients: the return leg's road distance = the locked distance.
            'return_estimated_distance_m' => $trip->return_started_at !== null ? $trip->return_locked_distance_m : null,
            'estimate_source' => $source,
            'payable_distance_m' => $payableM,
            'distance_basis' => $basis,
            'pay_policy' => $policy,
        ];

        if ($policy['enabled']) {
            $decimals = (int) ($trip->currency?->decimals ?? DriverPayPolicy::currency()?->decimals ?? 2);
            $km = BigDecimal::of($payableM)->dividedBy(1000, 3, RoundingMode::HALF_UP);
            $base = Money::of((string) ($policy['base_per_trip'] ?? '0'));
            $distance = Money::of((string) ($policy['per_km'] ?? '0'))->multipliedBy($km);
            $deliveries = Money::of((string) ($policy['per_delivery'] ?? '0'))->multipliedBy($delivered);
            $subtotal = $base->plus($distance)->plus($deliveries);
            $minimum = Money::of((string) ($policy['minimum_per_trip'] ?? '0'));
            $earned = Money::roundTo($subtotal->isLessThan($minimum) ? $minimum : $subtotal, $decimals);

            $values += [
                'currency_id' => $policy['currency_id'],
                'earnings_breakdown' => [
                    'payable_km' => (string) $km,
                    'delivery_m' => $deliveryM,
                    'return_locked_m' => $trip->return_started_at !== null ? $trip->return_locked_distance_m : null,
                    'return_lock_status' => $trip->return_lock_status,
                    'base' => Money::toStorage($base),
                    'distance' => Money::toStorage(Money::roundTo($distance, $decimals)),
                    'deliveries' => Money::toStorage($deliveries),
                    'delivered_orders' => $delivered,
                    'subtotal' => Money::toStorage(Money::roundTo($subtotal, $decimals)),
                    'minimum_applied' => $subtotal->isLessThan($minimum),
                    'return_paid' => $policy['pay_return_distance'] && $returnM > 0,
                    'basis' => $basis,
                ],
                'earnings_amount' => Money::toStorage($earned),
                'settlement_status' => DriverTrip::SETTLEMENT_PENDING,
            ];
        } else {
            $values += ['earnings_breakdown' => null, 'earnings_amount' => null, 'total_amount' => null, 'settlement_status' => DriverTrip::SETTLEMENT_NA];
        }

        // Phase 6: the estimate above may take seconds of routing. Write only if the trip is still open to it
        // under its row lock, so a trip approved or settled meanwhile is never overwritten.
        return DB::transaction(function () use ($trip, $values, $force) {
            $locked = DriverTrip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
            if ($this->finalizable($locked, $force)) {
                if ($values['earnings_amount'] !== null) {
                    $values['total_amount'] = Money::toStorage(Money::of($values['earnings_amount'])->plus((string) ($locked->adjustment_amount ?? '0')));
                }
                $locked->forceFill($values)->save();
            }

            return $locked->refresh();
        });
    }

    /**
     * Road estimate of the visited stops in order. Consecutive identical
     * points (two orders from one store) add nothing, so a shared leg is
     * never counted twice.
     *
     * @return array{0: list<array<string, mixed>>, 1: ?int, 2: ?int, 3: ?string}
     */
    protected function estimate(DriverTrip $trip): array
    {
        $points = array_values(array_filter($trip->stops ?? [], fn ($s) => isset($s['lat'], $s['lng']) && is_numeric($s['lat']) && is_numeric($s['lng'])));
        // 2026-12-23: the estimate covers the DELIVERY part only, up to where the return was
        // chosen; the return leg is the locked OSRM distance, never re-estimated.
        if ($trip->return_started_at !== null) {
            $cut = null;
            foreach ($points as $i => $point) {
                if (($point['type'] ?? null) === 'return_start') {
                    $cut = $i;
                }
            }
            if ($cut !== null) {
                $points = array_slice($points, 0, $cut + 1);
            }
        }
        if (count($points) < 2) {
            return [[], null, null, null];
        }
        $segments = [];
        $total = 0;
        $sources = [];
        for ($i = 1; $i < count($points); $i++) {
            [$a, $b] = [$points[$i - 1], $points[$i]];
            if (round((float) $a['lat'], 5) === round((float) $b['lat'], 5) && round((float) $a['lng'], 5) === round((float) $b['lng'], 5)) {
                continue;
            }
            $route = $this->planner->plan([(float) $a['lat'], (float) $a['lng']], [(float) $b['lat'], (float) $b['lng']]);
            $meters = (int) ($route['distance_m'] ?? 0);
            $sources[] = $route['source'];
            $segments[] = [
                'from' => ['type' => $a['type'], 'order_id' => $a['order_id'] ?? null, 'lat' => (float) $a['lat'], 'lng' => (float) $a['lng']],
                'to' => ['type' => $b['type'], 'order_id' => $b['order_id'] ?? null, 'lat' => (float) $b['lat'], 'lng' => (float) $b['lng']],
                'kind' => $a['type'].'_to_'.$b['type'],
                'estimated_m' => $meters,
                'source' => $route['source'],
            ];
            $total += $meters;
        }
        $source = $sources === [] ? null : (count(array_unique($sources)) === 1 ? $sources[0] : 'mixed');

        return [$segments, $total, null, $source];
    }

    /* ------------------------------------------------------------------
     * Idle trips (older driver apps never end a trip).
     * ------------------------------------------------------------------ */

    public static function autoCloseMinutes(): int
    {
        return max(15, (int) (PlatformSettings::get('office.trip_auto_close_minutes') ?? 120));
    }

    /** No open order and no activity (assignment, delivery, return start, GPS) for the auto-close time. */
    public function isIdle(DriverTrip $trip): bool
    {
        if (! $trip->isOpen() || $trip->openTripOrders()->exists()) {
            return false;
        }
        $last = collect([
            $trip->started_at, $trip->return_started_at, $trip->updated_at,
            ...$trip->tripOrders()->get(['attached_at', 'delivered_at', 'detached_at'])->flatMap(fn ($r) => [$r->attached_at, $r->delivered_at, $r->detached_at]),
        ])->filter()->max();

        return $last === null || Carbon::parse($last)->lt(now()->subMinutes(self::autoCloseMinutes()));
    }

    /** 2026-12-23: how long a trip may stay in "returning" before it completes by itself (arrival is optional). */
    public static function returnWindowMinutes(): int
    {
        return max(15, (int) (PlatformSettings::get('office.return_auto_complete_minutes') ?? 90));
    }

    /** A returning trip whose return window elapsed (physical arrival is not required). */
    public function returnWindowElapsed(DriverTrip $trip): bool
    {
        return $trip->status === DriverTrip::STATUS_RETURNING && $trip->return_started_at !== null
            && $trip->return_started_at->lt(now()->subMinutes(self::returnWindowMinutes()))
            && ! $trip->openTripOrders()->exists();
    }

    protected function idleCompletion(DriverTrip $trip): string
    {
        return $trip->status === DriverTrip::STATUS_RETURNING ? DriverTrip::COMPLETION_RETURN_LOCKED : DriverTrip::COMPLETION_AUTO;
    }

    /**
     * Scheduled every five minutes: retries pending return locks, completes
     * returning trips past their return window, closes idle trips and
     * finishes interrupted finalizations.
     */
    public function closeIdleTrips(): int
    {
        DriverTrip::query()->where('status', DriverTrip::STATUS_RETURNING)->where('return_lock_status', DriverTrip::LOCK_PENDING)
            ->orderBy('id')->each(fn (DriverTrip $trip) => $this->lockReturnDistance($trip));

        // 2026-12-30: completed trips whose return distance still waits for routing, from the stored origin.
        DriverTrip::query()->where('status', DriverTrip::STATUS_COMPLETED)->whereNull('pay_policy')->where('return_lock_status', DriverTrip::LOCK_PENDING)
            ->where('completed_at', '>=', now()->subDays(self::ROUTING_RETRY_DAYS))
            ->orderBy('id')->each(fn (DriverTrip $trip) => $this->finalize($trip));

        // A process stopped between "completed" and its earnings: finish the job, for recent trips only.
        DriverTrip::query()->where('status', DriverTrip::STATUS_COMPLETED)->whereNull('pay_policy')
            ->whereBetween('completed_at', [now()->subDay(), now()->subMinutes(5)])
            ->orderBy('id')->each(fn (DriverTrip $trip) => $this->finalize($trip));

        $closed = 0;
        $threshold = now()->subMinutes(min(self::autoCloseMinutes(), self::returnWindowMinutes()));
        DriverTrip::query()->open()->where(fn ($q) => $q->where('updated_at', '<', now()->subMinutes(self::autoCloseMinutes()))
            ->orWhere(fn ($r) => $r->where('status', DriverTrip::STATUS_RETURNING)->where('return_started_at', '<', $threshold)))
            ->orderBy('id')
            ->each(function (DriverTrip $candidate) use (&$closed) {
                $trip = DB::transaction(function () use ($candidate) {
                    Driver::query()->whereKey($candidate->driver_id)->lockForUpdate()->first();
                    $trip = DriverTrip::query()->whereKey($candidate->id)->lockForUpdate()->first();
                    if ($trip === null || ! ($this->isIdle($trip) || $this->returnWindowElapsed($trip))) {
                        return null;
                    }

                    return $this->complete($trip, $this->idleCompletion($trip), $this->lastStop($trip));
                });
                if ($trip !== null) {
                    $this->finalize($trip);
                    $closed++;
                }
            });

        return $closed;
    }

    /** @return array{lat: float, lng: float}|null */
    protected function lastStop(DriverTrip $trip): ?array
    {
        $stop = collect($trip->stops ?? [])->last(fn ($s) => isset($s['lat'], $s['lng']));

        return $stop ? ['lat' => (float) $stop['lat'], 'lng' => (float) $stop['lng']] : null;
    }

    /* ------------------------------------------------------------------
     * Helpers.
     * ------------------------------------------------------------------ */

    /** @return array{lat: float, lng: float, accuracy_m?: float}|null */
    protected function recentFix(Driver $driver, int $maxAgeSeconds): ?array
    {
        $point = DriverNavigationService::point($driver->last_lat, $driver->last_lng);
        if ($point === null || $driver->last_location_at === null || Carbon::parse($driver->last_location_at)->lt(now()->subSeconds($maxAgeSeconds))) {
            return null;
        }

        return $point;
    }

    /**
     * A valid fix sent with the request, else the driver's recent last (server-validated) position.
     *
     * 2026-12-24 (phase 5): a sent fix is used only when it is not mocked, has valid coordinates, an
     * accuracy within 100 m and a recorded_at inside the freshness window (the same window as the last
     * position; at most 30 s in the future). $strict (arrival at the office): a sent fix that fails
     * those rules is refused (422 with the reason) instead of being replaced by another position. No fix
     * at all stays allowed: the step is recorded without a position for administrative review.
     */
    protected function fixOrLast(Driver $driver, array $fix, bool $strict = false): ?array
    {
        $window = max(30, (int) config('waffrli.routing.max_fix_age_seconds', 30) * 4);
        if (array_key_exists('lat', $fix) && $fix['lat'] !== null) {
            $problem = $this->fixProblem($fix, $window);
            if ($problem === null) {
                return DriverNavigationService::point($fix['lat'], $fix['lng'] ?? null) + ['accuracy_m' => (float) ($fix['accuracy_m'] ?? 0)];
            }
            if ($strict) {
                throw new BusinessRuleException(__('messages.driver.trip.arrival_location_invalid', ['reason' => __('messages.driver.trip.location_reasons.'.$problem)]), 422, errorCode: 'location_'.$problem);
            }
        }

        return $this->recentFix(Driver::query()->findOrFail($driver->id), $window);
    }

    /** Why a sent fix cannot be used (null = usable): mocked_location | invalid_coordinates | inaccurate_fix | stale_fix. */
    protected function fixProblem(array $fix, int $window): ?string
    {
        if (filter_var($fix['is_mocked'] ?? false, FILTER_VALIDATE_BOOL)) {
            return 'mocked_location';
        }
        if (DriverNavigationService::point($fix['lat'] ?? null, $fix['lng'] ?? null) === null) {
            return 'invalid_coordinates';
        }
        if ((float) ($fix['accuracy_m'] ?? 0) > 100) {
            return 'inaccurate_fix';
        }
        if (filled($fix['recorded_at'] ?? null)) {
            try {
                $at = Carbon::parse((string) $fix['recorded_at']);
            } catch (\Throwable) {
                return 'stale_fix';
            }
            if ($at->lt(now()->subSeconds($window)) || $at->gt(now()->addSeconds(30))) {
                return 'stale_fix';
            }
        }

        return null;
    }
}
