<?php

namespace App\Services\Fulfilment;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Models\DeliveryOffer;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\OrderFulfilmentEvent;
use App\Models\OrderIssue;
use App\Models\OrderItem;
use App\Models\StoreAccount;
use App\Services\Order\PickupService;
use App\Support\Fulfilment\FulfilmentPolicy;
use App\Support\Localization\Label;
use App\Support\StoreApp\StorePermissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * WAFFRLI (2026-12-26, phase 6) — read models of an order's fulfilment for
 * the Store Application, the driver app and conflict answers.
 *
 * Timestamps are UTC ISO 8601 and every payload with a countdown carries
 * `server_time`: clients compute the remaining time from the two, never
 * from the phone's clock. Never returns the customer's name, phone,
 * address or position to a store, and no amount except what the customer
 * still pays at the counter for a self-pickup order.
 */
final class FulfilmentPresenter
{
    /** Relations store lists and details need (no N+1). */
    public const STORE_WITH = ['fulfilment', 'branch', 'driver', 'openIssue.item', 'items.options', 'currency', 'payments.method', 'pickup'];

    /* ---- Shared ---- */

    /** @return array<string, mixed> */
    public static function state(OrderFulfilment $f, ?Carbon $now = null): array
    {
        $now ??= now();

        return [
            'state' => $f->state->value,
            'state_label' => $f->state->label(),
            'revision' => (int) $f->revision,
            'managed_by' => $f->isStoreManaged() ? 'store' : 'admin',
            'requested_at' => self::iso($f->requested_at),
            'confirmation_deadline_at' => self::iso($f->confirmation_deadline_at),
            'deadline_passed' => $f->isPastDeadline($now),
            'confirmed_at' => self::iso($f->confirmed_at),
            'confirmed_by' => $f->confirmed_by_type,
            'preparation_started_at' => self::iso($f->preparation_started_at),
            'original_preparation_minutes' => $f->original_prep_minutes,
            'original_ready_at' => self::iso($f->original_ready_at),
            'expected_ready_at' => self::iso($f->current_ready_at),
            'estimate_changes' => (int) $f->estimate_changes,
            'is_overdue' => $f->isOverdue($now),
            'ready_at' => self::iso($f->ready_at),
            'collected_at' => self::iso($f->collected_at),
            'cancelled_at' => self::iso($f->cancelled_at),
        ];
    }

    /**
     * The authoritative state sent with a 409 answer.
     *
     * @return array<string, mixed>
     */
    public static function conflict(Order $order, OrderFulfilment $f): array
    {
        return [
            'order_id' => (int) $order->id, 'order_number' => $order->order_number, 'order_status' => $order->status->value, 'fulfillment_method' => $order->fulfillment_method,
            'fulfilment' => self::state($f), 'server_time' => now()->toIso8601String(),
        ];
    }

    /**
     * unassigned → offered → assigned → en_route → arrived_at_store → collected,
     * derived from the assignment (orders.driver_id), the pending offer and the
     * driver's own events; there is no second record of the assignment.
     */
    public static function pickupProgress(Order $order, ?OrderFulfilment $f, ?bool $offerPending = null): string
    {
        return match (true) {
            // Self-pickup: no driver will ever come.
            $order->isPickup() => $order->status === OrderStatus::Delivered ? 'collected_by_customer' : 'customer',
            in_array($order->status, [OrderStatus::PickedUp, OrderStatus::DriverArrived, OrderStatus::Delivered], true) => 'collected',
            $order->status === OrderStatus::Assigned && $f?->store_arrived_at !== null => 'arrived_at_store',
            $order->status === OrderStatus::Assigned && $f?->store_en_route_at !== null => 'en_route',
            $order->status === OrderStatus::Assigned => 'assigned',
            $order->status === OrderStatus::Accepted && ($offerPending ?? DeliveryOffer::query()->where('pending_order_marker', $order->id)->exists()) => 'offered',
            default => 'unassigned',
        };
    }

    /* ---- Store Application ---- */

    /** @return array<string, mixed> */
    public static function forStore(Order $order, StoreAccount $account, bool $detailed = false, ?bool $offerPending = null): array
    {
        $f = $order->fulfilment;
        $now = now();
        $assigned = $order->driver !== null && $order->status !== OrderStatus::Cancelled;
        $progress = self::pickupProgress($order, $f, $offerPending);

        $data = [
            'id' => (int) $order->id,
            'order_number' => $order->order_number,
            // `delivery`: a driver collects it. `pickup`: the customer does (see customer_pickup).
            'fulfillment_method' => $order->fulfillment_method,
            'fulfillment_method_label' => __('fulfilment.fulfillment_methods.'.$order->fulfillment_method),
            'type' => $order->type,
            'type_label' => Label::of('order_type', $order->type),
            'scheduled_for' => self::iso($order->scheduled_for),
            'created_at' => self::iso($order->created_at),
            'branch' => ['id' => (int) $f->branch_id, 'name' => $order->branch?->name],
            'items_count' => (int) $order->items->sum('quantity'),
            'fulfilment' => self::state($f, $now),
            'pickup' => [
                'progress' => $progress,
                'progress_label' => __('fulfilment.pickup.'.$progress),
                // Enough to recognise the driver at the counter; never a phone number or a position.
                'driver' => $assigned ? ['first_name' => strtok((string) $order->driver->name, ' ') ?: null, 'vehicle_type' => $order->driver->vehicle_type, 'vehicle_plate' => $order->driver->vehicle_plate] : null,
                'assigned_at' => $assigned ? self::iso($order->assigned_at) : null,
                'arrived_at_store_at' => $assigned ? self::iso($f->store_arrived_at) : null,
            ],
            'customer_pickup' => $order->isPickup() ? PickupService::forStore($order) : null,
            'issue' => self::issue($order->openIssue, $order),
            'allowed_actions' => self::storeActions($order, $f, $account),
            'server_time' => $now->toIso8601String(),
        ];
        if (! $detailed) {
            return $data;
        }

        // 2027-01-04: the checklist the store's devices share (OrderPacking).
        ['packing' => $packing, 'packed' => $packed] = app(OrderPacking::class)->read($order, $account);

        return $data + [
            'customer_notes' => self::withoutPhoneNumbers($order->customer_notes),
            'packing' => $packing,
            'items' => $order->items->values()->map(fn (OrderItem $item) => self::item($item, $packed))->all(),
            'preparation_options' => [
                'default_minutes' => FulfilmentPolicy::defaultMinutes($order->branch),
                'quick_minutes' => FulfilmentPolicy::quickMinutes(),
                'quick_extensions' => FulfilmentPolicy::QUICK_EXTENSIONS,
                'min_minutes' => FulfilmentPolicy::min(), 'max_minutes' => FulfilmentPolicy::max(),
            ],
        ];
    }

    /**
     * What this account can do with the order now. The server checks again;
     * this only decides which buttons to show.
     *
     * @return list<string>
     */
    public static function storeActions(Order $order, OrderFulfilment $f, StoreAccount $account): array
    {
        if (! $f->isStoreManaged() || ! $f->state->isOpen()) {
            return [];
        }
        $may = StorePermissions::of($account);
        $confirm = in_array(StorePermissions::ORDERS_CONFIRM, $may, true);

        return array_values(array_filter(match ($f->state) {
            FulfilmentState::AwaitingStore => [$confirm ? 'confirm' : null, $confirm ? 'reject' : null],
            FulfilmentState::Preparing => [
                in_array(StorePermissions::ORDERS_READY, $may, true) && $order->openIssue === null ? 'ready' : null,
                in_array(StorePermissions::ORDERS_ESTIMATE, $may, true) ? 'change_estimate' : null,
                $confirm && $order->openIssue === null ? 'report_issue' : null,
            ],
            FulfilmentState::Ready => [
                $order->isPickup() && in_array(StorePermissions::ORDERS_READY, $may, true) ? 'hand_over' : null,
                $confirm && $order->openIssue === null ? 'report_issue' : null,
            ],
            default => [],
        }));
    }

    /**
     * A line from the order's own snapshot (later catalog changes never alter it). No prices.
     *
     * @param  array<string, true>  $packed  OrderPacking::read()
     */
    private static function item(OrderItem $item, array $packed): array
    {
        return [
            'id' => (int) $item->id,
            'kind' => $item->isPackage() ? 'package' : 'product',
            'name' => self::text($item->product_name),
            'quantity' => (int) $item->quantity,
            // A package is packed component by component, so its own line has no mark.
            'packed' => $item->isPackage() ? null : isset($packed[OrderPacking::key((int) $item->id, null)]),
            'notes' => self::withoutPhoneNumbers($item->notes),
            'options' => $item->options->map(fn ($o) => ['group' => self::text($o->group_name), 'option' => self::text($o->option_name), 'quantity' => (int) $o->quantity])->values()->all(),
            'package_contents' => $item->isPackage() ? collect($item->package_snapshot['contents'] ?? [])->values()->map(fn ($c, $i) => [
                'index' => $i,
                'name' => self::text($c['name'] ?? null),
                // Per package, and for the whole line.
                'quantity' => (int) ($c['quantity'] ?? 1),
                'total_quantity' => (int) ($c['quantity'] ?? 1) * (int) $item->quantity,
                'is_free' => (bool) ($c['is_free'] ?? false),
                'packed' => isset($packed[OrderPacking::key((int) $item->id, $i)]),
                'options' => collect($c['options'] ?? [])->map(fn ($o) => ['group' => self::text($o['group'] ?? null), 'option' => self::text($o['name'] ?? null), 'quantity' => (int) ($o['quantity'] ?? 1)])->values()->all(),
            ])->all() : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function issue(?OrderIssue $issue, ?Order $order = null): ?array
    {
        if ($issue === null) {
            return null;
        }

        return [
            'id' => (int) $issue->id,
            'kind' => $issue->kind,
            'reason' => $issue->reason,
            'reason_label' => __('fulfilment.issue_reasons.'.$issue->reason),
            'note' => $issue->note,
            'order_item_id' => $issue->order_item_id,
            'component_index' => $issue->component_index,
            'affected' => self::text($issue->affectedName()),
            'reported_at' => self::iso($issue->created_at),
        ];
    }

    /**
     * Operational timeline for the store: what happened and when, with the
     * kind of actor, never an administrator's name.
     *
     * @return list<array<string, mixed>>
     */
    public static function storeTimeline(Order $order): array
    {
        $hidden = ['pickup_refused', 'pickup_authorized', 'pickup_code_refused'];

        return OrderFulfilmentEvent::query()->where('order_id', $order->id)->whereNotIn('type', $hidden)->orderBy('id')->limit(200)->get()
            ->map(fn (OrderFulfilmentEvent $e) => [
                'id' => (int) $e->id,
                'type' => $e->type,
                'type_label' => __('fulfilment.events.'.$e->type),
                'state' => $e->to_state,
                'actor' => $e->actor_type,
                'expected_ready_at' => self::iso($e->new_ready_at),
                'previous_ready_at' => self::iso($e->previous_ready_at),
                // Only what the store itself wrote; administrators' notes are internal.
                'reason' => $e->actor_type === 'store' ? $e->reason : null,
                'at' => self::iso($e->created_at),
            ])->values()->all();
    }

    /* ---- Driver app ---- */

    /**
     * `preparation` of a driver order (null for orders without one). For the
     * assigned driver only; an offer carries offerSummary().
     *
     * @return array<string, mixed>|null
     */
    public static function forDriver(Order $order, bool $pickupRequiresReady): ?array
    {
        $f = $order->fulfilment;
        if ($f === null || ! ($f->state->isConfirmed() || $f->state === FulfilmentState::Collected)) {
            return null;
        }
        $progress = self::pickupProgress($order, $f, false);
        $canPickUp = $order->status === OrderStatus::Assigned
            && ($f->state === FulfilmentState::Ready || ! $f->isStoreManaged() || $f->pickup_authorized_at !== null || ! $pickupRequiresReady);

        return [
            'state' => $f->state->value,
            'state_label' => $f->state->label(),
            'revision' => (int) $f->revision,
            'preparation_started_at' => self::iso($f->preparation_started_at),
            // false: nobody at the store marks the order ready (no application, or taken over): no countdown, never late.
            'readiness_tracked' => $f->isStoreManaged(),
            'expected_ready_at' => self::iso($f->driverReadyAt()),
            'estimated_ready_at' => self::iso($f->current_ready_at),
            'is_overdue' => $f->isStoreManaged() && $f->isOverdue(),
            'ready_at' => self::iso($f->ready_at),
            'pickup_progress' => $progress,
            'pickup_progress_label' => __('fulfilment.pickup.'.$progress),
            'arrived_at_store_at' => self::iso($f->store_arrived_at),
            'can_pick_up' => $canPickUp,
            'pickup_blocked_reason' => $order->status === OrderStatus::Assigned && ! $canPickUp ? 'order_not_ready' : null,
            // An administrator allowed the pickup before readiness. Belongs to the order: it survives a new driver. Never says who.
            'pickup_authorized_by_admin' => $f->pickup_authorized_at !== null,
            'pickup_authorized_at' => self::iso($f->pickup_authorized_at),
            'server_time' => now()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed>|null what a driver sees before accepting an offer */
    public static function offerSummary(Order $order): ?array
    {
        $f = $order->fulfilment;

        return $f !== null && $f->state->isConfirmed() ? [
            'state' => $f->state->value, 'state_label' => $f->state->label(), 'readiness_tracked' => $f->isStoreManaged(),
            'expected_ready_at' => self::iso($f->driverReadyAt()), 'estimated_ready_at' => self::iso($f->current_ready_at), 'ready_at' => self::iso($f->ready_at), 'server_time' => now()->toIso8601String(),
        ] : null;
    }

    /* ---- Helpers ---- */

    /**
     * Pending offers of a page of orders in one query.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, bool>
     */
    public static function pendingOffers(Collection $orders): array
    {
        return DeliveryOffer::query()->whereIn('pending_order_marker', $orders->modelKeys())->pluck('pending_order_marker')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    public static function iso(?Carbon $at): ?string
    {
        return $at?->copy()->utc()->toIso8601String();
    }

    private static function text(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value[app()->getLocale()] ?? collect($value)->filter()->first();
        }

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** The order note is free text for the store and the driver; a phone number in it is not the store's business. */
    public static function withoutPhoneNumbers(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : preg_replace('/(?<![\d٠-٩])\+?[\d٠-٩](?:[\s\-().]?[\d٠-٩]){6,}/u', '•••', $text);
    }
}
