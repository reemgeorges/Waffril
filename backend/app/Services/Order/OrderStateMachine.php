<?php

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Events\Realtime\OrderStatusChanged;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\OrderStatusHistory;
use App\Notifications\CustomerOrderUpdate;
use App\Services\Catalog\StorePackageService;
use App\Services\Delivery\DeliveryOfferService;
use App\Services\Driver\DriverTripService;
use App\Services\Notifications\OrderLifecycleAlerts;
use App\Services\Realtime\Notify;
use App\Services\Realtime\Realtime;

/**
 * WAFFRLI (2026-10-31) — the single place where an order's status
 * changes. Each change is a guarded UPDATE (`WHERE status = :from`), so
 * two concurrent admins can never both apply a transition, and always
 * writes one append-only history row. Callers wrap it in their own
 * transaction together with the transition's side effects.
 */
class OrderStateMachine
{
    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        'pending' => ['accepted', 'cancelled'],
        'accepted' => ['assigned', 'cancelled'],
        'assigned' => ['assigned', 'accepted', 'picked_up', 'cancelled'],
        // 2026-12-20: picked_up → driver_arrived → delivered; picked_up → delivered stays
        // valid for driver apps that do not send the arrival yet.
        'picked_up' => ['driver_arrived', 'delivered', 'cancelled'],
        'driver_arrived' => ['delivered', 'cancelled'],
        'delivered' => [],
        'cancelled' => [],
    ];

    public static function allowed(OrderStatus $from, OrderStatus $to): bool
    {
        return in_array($to->value, self::TRANSITIONS[$from->value] ?? [], true);
    }

    public function transition(
        Order $order,
        OrderStatus $to,
        string $actorType,
        ?int $actorId,
        array $attributes = [],
        ?string $note = null,
        ?int $driverId = null,
    ): Order {
        $from = $order->status;
        $previousDriverId = $order->driver_id !== null ? (int) $order->driver_id : null;

        if (! self::allowed($from, $to)) {
            // API vocabulary: drivers and customers receive this message.
            throw new BusinessRuleException(__('admin.errors.illegal_transition', [
                'from' => $from->publicLabel(),
                'to' => $to->publicLabel(),
            ]), errorCode: 'illegal_transition');
        }

        // Delivery offers (dispatch B1, 2026-11-10): an order leaving
        // `accepted` (driver accepted, admin assigned directly, cancelled)
        // withdraws any pending offer and clears its dispatch state in this
        // same transaction. Nothing happens for orders without a dispatch.
        if ($from === OrderStatus::Accepted && $to !== OrderStatus::Accepted) {
            $attributes = array_merge(DeliveryOfferService::onLeavingAccepted($order, $to), $attributes);
        }

        $updated = Order::query()
            ->whereKey($order->getKey())
            ->where('status', $from->value)
            ->update(array_merge($attributes, ['status' => $to->value, 'updated_at' => now()]));

        if ($updated !== 1) {
            throw new BusinessRuleException(__('admin.errors.order_changed_concurrently'), 409);
        }

        $history = OrderStatusHistory::create([
            'order_id' => $order->getKey(),
            'from_status' => $from->value,
            'to_status' => $to->value,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'driver_id' => $driverId,
            'note' => $note,
        ]);

        // Cancellation audit (2026-11-16): a customer's cancellation request
        // that is still open when the order is delivered can no longer be
        // granted. It is closed as rejected (existing status; no admin, no
        // note) so it does not stay pending forever.
        if ($to === OrderStatus::Delivered) {
            OrderCancellationRequest::query()->where('order_id', $order->getKey())
                ->where('status', OrderCancellationRequest::STATUS_PENDING)
                ->update(['status' => OrderCancellationRequest::STATUS_REJECTED, 'resolved_at' => now(), 'updated_at' => now()]);
        }

        // 2026-12-23: a cancelled order gives its reserved package stock back (once).
        if ($to === OrderStatus::Cancelled) {
            app(StorePackageService::class)->releaseStock($order);
        }

        $order->refresh();
        // 2026-12-20: driver trips follow the order (attach, pickup, arrival, delivery,
        // cancellation, reassignment) in this same transaction. A trip problem is
        // reported but never blocks the order itself.
        try {
            app(DriverTripService::class)->onTransition($order, $from, $to, $previousDriverId);
        } catch (\Throwable $e) {
            report($e);
        }
        // 2026-11-17: admin bell alerts for driver/customer lifecycle events
        // (sent after the commit, at most once per history row).
        OrderLifecycleAlerts::transition($order, $from, $to, $actorType, $history);
        // WAFFRLI (2026-11-03): every transition reaches the order's customer,
        // drivers and operations over Reverb after the transaction commits.
        Realtime::publish(OrderStatusChanged::fromTransition($order, $from->value, $previousDriverId));
        // The customer hears about progress, not about internal re-dispatching
        // (a driver being unassigned returns the order to "accepted").
        $silent = $to === OrderStatus::Accepted && in_array($from, OrderStatus::onTheRoadCases(), true);
        if (! $silent && in_array($to->value, CustomerOrderUpdate::KINDS, true) && $order->user) {
            Notify::send($order->user, new CustomerOrderUpdate($to->value, $order));
        }

        return $order;
    }
}
