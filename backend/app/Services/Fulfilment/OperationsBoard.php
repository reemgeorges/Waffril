<?php

namespace App\Services\Fulfilment;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Models\OperationalAlert;
use App\Models\Order;
use App\Models\OrderFulfilment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-26, phase 6) — the orders administrators work on now,
 * in priority groups. A group is a condition on persisted facts, defined
 * once here and used for both its rows and its count; an order can be in
 * several groups. All counts are read in one query.
 */
class OperationsBoard
{
    /** group => tone, in display order (most urgent first). */
    public const GROUPS = [
        'review' => 'warning',
        'intervention' => 'danger',
        'awaiting_store' => 'info',
        'deadline_expired' => 'danger',
        'issues' => 'danger',
        'preparing' => 'success',
        'needs_driver' => 'warning',
        'pending_offers' => 'info',
        'overdue' => 'warning',
        'ready_no_driver' => 'danger',
        'ready_waiting' => 'warning',
        'ready_for_customer' => 'success',
        'driver_at_store' => 'info',
        'on_the_road' => 'transit',
    ];

    /** Every order still in progress, with its fulfilment (orders from before phase 6 have none). */
    public function active(): Builder
    {
        return Order::query()->select('orders.*')
            ->leftJoin('order_fulfilments', 'order_fulfilments.order_id', '=', 'orders.id')
            ->whereIn('orders.status', array_column([OrderStatus::Pending, OrderStatus::Accepted, ...OrderStatus::onTheRoadCases()], 'value'));
    }

    public function group(string $group): Builder
    {
        $query = $this->active();
        $state = fn (FulfilmentState ...$states) => $query->whereIn('order_fulfilments.state', array_column($states, 'value'));
        $status = fn (OrderStatus ...$statuses) => $query->whereIn('orders.status', array_column($statuses, 'value'));
        $alert = fn (Builder $q) => $q->whereExists(OperationalAlert::query()->toBase()->selectRaw('1')->whereColumn('order_id', 'orders.id')
            ->whereNull('resolved_at')->where('severity', OperationalAlert::URGENT));
        $offer = fn ($q) => $q->selectRaw('1')->from('delivery_offers')->whereColumn('delivery_offers.pending_order_marker', 'orders.id');

        match ($group) {
            // Waits for the administrators' own approval.
            'review' => $status(OrderStatus::Pending)->whereNull('order_fulfilments.id'),
            // An unresolved urgent alert, or an order an administrator took over and still has to confirm.
            'intervention' => $query->where(fn (Builder $q) => $alert($q)->orWhere(fn (Builder $q) => $q->whereNotNull('order_fulfilments.taken_over_at')
                ->whereIn('order_fulfilments.state', [FulfilmentState::AwaitingStore->value, FulfilmentState::Issue->value]))),
            'awaiting_store' => $state(FulfilmentState::AwaitingStore)->whereNull('order_fulfilments.taken_over_at')->where('order_fulfilments.confirmation_deadline_at', '>', now()),
            'deadline_expired' => $state(FulfilmentState::AwaitingStore)->whereNull('order_fulfilments.taken_over_at')->where('order_fulfilments.confirmation_deadline_at', '<=', now()),
            'issues' => $query->whereExists(fn ($q) => $q->selectRaw('1')->from('order_issues')->whereColumn('order_issues.open_order_marker', 'orders.id')),
            'preparing' => $state(FulfilmentState::Preparing),
            'needs_driver' => $status(OrderStatus::Accepted)->where('orders.fulfillment_method', Order::METHOD_DELIVERY)->whereNotExists($offer),
            'pending_offers' => $query->whereExists($offer),
            // Stores without the application never report readiness: their orders are never late.
            'overdue' => $state(FulfilmentState::Preparing)->where('order_fulfilments.processing_mode', OrderFulfilment::MODE_APP)->where('order_fulfilments.current_ready_at', '<=', now()),
            'ready_no_driver' => $state(FulfilmentState::Ready)->where('orders.status', OrderStatus::Accepted->value)->where('orders.fulfillment_method', Order::METHOD_DELIVERY),
            // Self-pickup: waiting for the customer at the counter.
            'ready_for_customer' => $state(FulfilmentState::Ready)->where('orders.fulfillment_method', Order::METHOD_PICKUP),
            'ready_waiting' => $state(FulfilmentState::Ready)->where('orders.status', OrderStatus::Assigned->value),
            'driver_at_store' => $status(OrderStatus::Assigned)->whereNotNull('order_fulfilments.store_arrived_at'),
            'on_the_road' => $status(OrderStatus::PickedUp, OrderStatus::DriverArrived),
            default => null, // all active orders
        };

        return $query;
    }

    /** @return array<string, int> group => orders, plus `all` */
    public function counts(): array
    {
        $select = DB::query();
        foreach (['all', ...array_keys(self::GROUPS)] as $group) {
            $select->selectSub($this->group($group)->toBase()->reorder()->select(DB::raw('COUNT(*)')), $group);
        }

        return array_map('intval', (array) $select->first());
    }

    /** Orders with an urgent problem first, then the nearest deadline. */
    public function sorted(Builder $query): Builder
    {
        return $query->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM operational_alerts WHERE operational_alerts.order_id = orders.id AND operational_alerts.resolved_at IS NULL AND operational_alerts.severity = ?) THEN 0 ELSE 1 END', [OperationalAlert::URGENT])
            ->orderByRaw('COALESCE(CASE WHEN order_fulfilments.state = ? THEN order_fulfilments.confirmation_deadline_at ELSE order_fulfilments.current_ready_at END, orders.created_at)', [FulfilmentState::AwaitingStore->value])
            ->orderBy('orders.id');
    }

    /** Everything a row shows, loaded in a fixed number of queries. */
    public const WITH = ['branch.store', 'driver', 'fulfilment', 'openIssue', 'pendingDeliveryOffer.driver'];

    /** @return array<string, \Closure> */
    public static function eagerLoads(): array
    {
        return ['operationalAlerts' => fn ($q) => $q->whereNull('resolved_at')->orderBy('id')];
    }

    /** Who has to do something next: admin, store, driver, or the customer of a ready self-pickup order. */
    public static function responsible(Order $order): string
    {
        $f = $order->fulfilment;
        if ($f === null) {
            return in_array($order->status, [OrderStatus::Pending, OrderStatus::Accepted], true) ? 'admin' : 'driver';
        }
        if ($order->openIssue !== null) {
            return 'admin';
        }

        return match ($f->state) {
            FulfilmentState::AwaitingStore => $f->isStoreManaged() && ! $f->isPastDeadline() ? 'store' : 'admin',
            FulfilmentState::Preparing => $f->isStoreManaged() ? 'store' : 'admin',
            FulfilmentState::Ready => $order->isPickup() ? 'customer' : ($order->status === OrderStatus::Assigned ? 'driver' : 'admin'),
            default => 'driver',
        };
    }

    /** @return list<string> */
    public static function modes(): array
    {
        return [OrderFulfilment::MODE_APP, OrderFulfilment::MODE_MANUAL];
    }
}
