<?php

namespace App\Services\Customer;

use App\Enums\OrderStatus;
use App\Events\Orders\CancellationRequested;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\OrderCancellationRequest;
use App\Models\User;
use App\Services\Order\OrderAdminService;
use App\Services\Order\OrderItemDiscount;
use App\Services\Order\PickupService;
use App\Support\Localization\Label;
use App\Support\Money\Denomination;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * WAFFRLI customer API (2026-11-03) — the customer's own orders.
 *
 * - Ownership: other customers' orders are 404.
 * - Customers cancel DIRECTLY only while the order is pending (before an
 *   admin accepts it; wallet payments are reversed by the shared service).
 *   After acceptance they can only send ONE cancellation request; an admin
 *   decides. Submitted orders are never edited.
 * - Driver details are limited to what the delivery needs (name and
 *   vehicle, only while assigned / picked up); live position arrives on the
 *   order's private channel.
 */
class CustomerOrderService
{
    public const WITH = ['branch.storeOfRecord', 'currency', 'items.options', 'items.offer', 'payments.method', 'statusHistories', 'cancellation', 'cancellationRequests', 'refunds', 'driver', 'orderRating', 'driverRating', 'fulfilment', 'pickup'];

    public function own(User $user, int|string $orderId): Order
    {
        $order = Order::query()->whereKey($orderId)->where('user_id', $user->id)->with(self::WITH)->first();
        if (! $order) {
            throw new BusinessRuleException(__('messages.customer.not_found'), 404);
        }

        return $order;
    }

    /**
     * @param  array{status?: ?string, from?: ?string, to?: ?string}  $filters  2026-12-24 (phase 5): optional;
     *                                                                          from/to are inclusive local days (platform timezone)
     */
    public function list(User $user, string $scope, int $perPage, array $filters = [])
    {
        $active = [OrderStatus::Pending->value, OrderStatus::Accepted->value, ...OrderStatus::onTheRoad()];
        $tz = PlatformSettings::timezone();
        $statuses = filled($filters['status'] ?? null) ? array_values(array_unique(array_map('trim', explode(',', (string) $filters['status'])))) : null;
        $from = filled($filters['from'] ?? null) ? Carbon::createFromFormat('Y-m-d', $filters['from'], $tz)->startOfDay()->utc() : null;
        $to = filled($filters['to'] ?? null) ? Carbon::createFromFormat('Y-m-d', $filters['to'], $tz)->addDay()->startOfDay()->utc() : null;

        return Order::query()->where('user_id', $user->id)
            ->when($scope === 'current', fn ($q) => $q->whereIn('status', $active))
            ->when($scope === 'previous', fn ($q) => $q->whereNotIn('status', $active))
            ->when($statuses !== null, fn ($q) => $q->whereIn('status', $statuses))
            ->when($from !== null, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('created_at', '<', $to))
            ->with(self::WITH)->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage)->withQueryString();
    }

    /**
     * 2026-12-25 (phase 7): whether the order may still be cancelled is decided
     * under its row lock by the shared service (409 `cancel_not_allowed`).
     * Repeating the customer's own successful cancellation answers with the
     * cancelled order again and has no second effect.
     */
    public function cancel(User $user, int|string $orderId, ?string $note): Order
    {
        $order = $this->own($user, $orderId);
        app(OrderAdminService::class)->cancelByCustomer($order, $note, 'customer:'.$order->id.':cancel');

        return $this->own($user, $orderId);
    }

    public function requestCancellation(User $user, int|string $orderId, ?string $note): OrderCancellationRequest
    {
        return DB::transaction(function () use ($user, $orderId, $note) {
            $order = Order::query()->whereKey($orderId)->where('user_id', $user->id)->lockForUpdate()->first();
            if (! $order) {
                throw new BusinessRuleException(__('messages.customer.not_found'), 404);
            }
            $allowed = in_array($order->status, [OrderStatus::Accepted, ...OrderStatus::onTheRoadCases()], true);
            $pending = OrderCancellationRequest::query()->where('order_id', $order->id)->where('status', OrderCancellationRequest::STATUS_PENDING)->exists();
            if (! $allowed || $pending) {
                throw new BusinessRuleException(__('messages.customer.cancel_request_not_allowed'), 409);
            }

            $request = OrderCancellationRequest::create(['order_id' => $order->id, 'customer_note' => $note]);
            DB::afterCommit(fn () => event(new CancellationRequested($request->id)));

            return $request;
        });
    }

    protected function fileUrl(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }

    /** Customer view of an order (no other people's data beyond the delivery needs). */
    public function present(Order $order, bool $detailed = true): array
    {
        $c = $order->currency;
        // Stored units (old SYP) → displayed denomination (new SYP), once.
        $fmt = fn ($v) => Denomination::presentString((string) $v, $c);
        $active = in_array($order->status, OrderStatus::onTheRoadCases(), true);

        $data = [
            'id' => $order->id,
            'order_number' => $order->order_number,
            'status' => $order->status->value,
            // Self-pickup: the restaurant's own steps, never a driver's.
            'status_label' => $order->isPickup() ? __('fulfilment.customer_pickup.stages.'.PickupService::stage($order)) : $order->status->publicLabel(),
            // 2027-01-02: `delivery` (every older order) or `pickup`; `pickup` is null for a delivery.
            'fulfillment_method' => $order->fulfillment_method,
            'fulfillment_method_label' => __('fulfilment.fulfillment_methods.'.$order->fulfillment_method),
            'pickup' => $order->isPickup() ? PickupService::forCustomer($order, withCode: $detailed) : null,
            'type' => $order->type,
            'type_label' => Label::of('order_type', $order->type),
            'scheduled_for' => $order->scheduled_for?->toIso8601String(),
            'branch' => ['id' => $order->branch?->id, 'name' => $order->branch?->name, 'store' => [
                'id' => $order->branch?->storeOfRecord?->id, 'name' => $order->branch?->storeOfRecord?->name,
                // 2026-12-31: the store's picture, as in the store lists.
                'logo_url' => $this->fileUrl($order->branch?->storeOfRecord?->logo), 'logo_thumb_url' => $this->fileUrl($order->branch?->storeOfRecord?->logo_thumb),
            ]],
            'currency' => Denomination::currencyPayload($c),
            'total' => $fmt($order->total),
            'created_at' => $order->created_at?->toIso8601String(),
            'can_cancel' => $order->status === OrderStatus::Pending,
            'can_request_cancellation' => in_array($order->status, [OrderStatus::Accepted, ...OrderStatus::onTheRoadCases()], true)
                && ! $order->cancellationRequests->contains('status', OrderCancellationRequest::STATUS_PENDING),
        ];
        $data['ratings'] = [
            'can_rate_order' => $order->status === OrderStatus::Delivered,
            'can_rate_driver' => $order->status === OrderStatus::Delivered && $order->driver_id !== null,
            'order' => $order->orderRating ? [
                'rating' => $order->orderRating->rating,
                'comment' => $order->orderRating->comment,
                'is_hidden' => (bool) $order->orderRating->is_hidden,
                'updated_at' => $order->orderRating->updated_at?->toIso8601String(),
            ] : null,
            'driver' => $order->driverRating ? [
                'rating' => $order->driverRating->rating,
                'comment' => $order->driverRating->comment,
                'is_hidden' => (bool) $order->driverRating->is_hidden,
                'driver_id' => $order->driverRating->driver_id,
                'updated_at' => $order->driverRating->updated_at?->toIso8601String(),
            ] : null,
        ];
        if (! $detailed) {
            return $data;
        }

        return $data + [
            'items' => $order->items->map(fn ($i) => [
                'product_id' => $i->product_id, 'name' => $i->product_name, 'quantity' => $i->quantity,
                // 2026-12-23 (additive): 'package' for a package line (its snapshotted contents), else 'product'.
                'kind' => $i->isPackage() ? 'package' : 'product',
                'package' => $i->isPackage() ? [
                    'id' => $i->store_package_id,
                    'contents' => collect($i->package_snapshot['contents'] ?? [])->map(fn ($c) => [
                        'product_id' => $c['product_id'] ?? null, 'name' => $c['name'] ?? null, 'quantity' => $c['quantity'] ?? 1,
                        'is_free' => (bool) ($c['is_free'] ?? false),
                        'options' => collect($c['options'] ?? [])->map(fn ($o) => ['group' => $o['group'] ?? null, 'name' => $o['name'] ?? null, 'quantity' => $o['quantity'] ?? 1])->values(),
                    ])->values(),
                ] : null,
                'unit_price' => $fmt($i->unit_price), 'line_total' => $fmt($i->line_total), 'notes' => $i->notes,
                // 2026-11-22 (additive): same breakdown as the cart items.
                'base_unit_price' => $fmt($i->base_unit_price), 'options_unit_price' => $fmt($i->options_unit_price),
                // 2026-11-15 (additive): the line before its offer, the exact offer
                // discount, and the offer's type/percent: the immutable checkout
                // snapshot, or for older items a verified fallback, else null
                // (OrderItemDiscount::forItem).
                'line_subtotal' => $fmt($i->line_subtotal), 'offer_discount' => $fmt($i->offer_discount_amount),
                'offer' => OrderItemDiscount::forItem($i, $order),
                'options' => $i->options->map(fn ($o) => ['group' => $o->group_name, 'option' => $o->option_name, 'quantity' => $o->quantity, 'unit_price_delta' => $fmt($o->unit_price_delta), 'total_price_delta' => $fmt($o->total_price_delta)])->values(),
            ])->values(),
            'amounts' => [
                'subtotal' => $fmt($order->subtotal), 'offer_discount' => $fmt($order->offer_discount_total), 'plus_discount' => $fmt($order->plus_discount_amount),
                'plus_discount_percent' => $order->plus_discount_percent !== null ? self::percent($order->plus_discount_percent) : null,
                'delivery_fee_original' => $fmt($order->delivery_fee_original), 'delivery_fee' => $fmt($order->delivery_fee),
                'plus_delivery_discount_percent' => $order->plus_delivery_discount_percent !== null ? self::percent($order->plus_delivery_discount_percent) : null,
                'plus_delivery_discount' => $fmt($order->plus_delivery_discount_amount ?? '0'),
                'free_delivery_applied' => (bool) $order->free_delivery_applied, 'total' => $fmt($order->total),
            ],
            'payments' => $order->payments->map(fn ($p) => [
                'method' => $p->method?->code, 'method_label' => PickupService::methodLabel($order, $p), 'amount' => $fmt($p->amount), 'status' => $p->status, 'status_label' => Label::of('payment_status', $p->status),
                'collected' => $fmt($p->collected_amount), 'reversed' => $fmt($p->reversed_amount), 'refunded' => $fmt($p->refunded_amount),
            ])->values(),
            'refunds' => $order->refunds->map(fn ($r) => ['amount' => $fmt($r->amount), 'reason' => $r->reason_code, 'reason_label' => Label::of('cancellation_reason', $r->reason_code), 'created_at' => $r->created_at?->toIso8601String()])->values(),
            'delivery' => [
                // Same shape for a self-pickup order (older apps read it): it names the branch.
                'address' => $order->isPickup() ? ['label' => __('fulfilment.fulfillment_methods.pickup'), 'line' => $order->branch?->address] : $order->delivery_address, 'lat' => $order->delivery_lat !== null ? (float) $order->delivery_lat : null,
                'lng' => $order->delivery_lng !== null ? (float) $order->delivery_lng : null, 'distance_km' => (float) $order->delivery_distance_km,
                'notes' => $order->customer_notes,
            ],
            'driver' => $active && $order->driver ? ['first_name' => strtok((string) $order->driver->name, ' '), 'vehicle_type' => $order->driver->vehicle_type] : null,
            'driver_arrived_at' => $order->driver_arrived_at?->toIso8601String(),
            'realtime_channel' => $active || $order->status === OrderStatus::Pending || $order->status === OrderStatus::Accepted ? 'order.'.$order->id : null,
            'status_history' => $order->statusHistories->sortBy('id')->map(fn ($h) => ['from' => $h->from_status, 'from_label' => $h->from_status ? OrderStatus::tryFrom($h->from_status)?->publicLabel() : null, 'to' => $h->to_status, 'to_label' => $order->isPickup() && $h->to_status === OrderStatus::Delivered->value ? __('fulfilment.customer_pickup.stages.collected') : OrderStatus::tryFrom((string) $h->to_status)?->publicLabel(), 'at' => $h->created_at?->toIso8601String()])->values(),
            'cancellation' => $order->cancellation ? ['by' => $order->cancellation->cancelled_by, 'by_label' => Label::of('order_actor', $order->cancellation->cancelled_by), 'reason' => $order->cancellation->reason_code, 'reason_label' => Label::of('cancellation_reason', $order->cancellation->reason_code), 'at' => $order->cancellation->created_at?->toIso8601String()] : null,
            'cancellation_requests' => $order->cancellationRequests->map(fn ($r) => ['status' => $r->status, 'status_label' => Label::of('request_status', $r->status), 'note' => $r->customer_note, 'admin_note' => $r->admin_note, 'created_at' => $r->created_at?->toIso8601String()])->values(),
        ];
    }

    /** "5.00" → "5", "2.50" → "2.5" (a stored percentage, display only). */
    protected static function percent(mixed $value): string
    {
        $text = (string) $value;
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '' ? '0' : $text;
    }
}
