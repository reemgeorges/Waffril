<?php

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\OrderPayment;
use App\Models\OrderPickup;
use App\Support\Fulfilment\Actor;
use App\Support\Fulfilment\FulfilmentPolicy;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use App\Support\Settings\PlatformSettings;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI (2027-01-02) — self-pickup: which branches offer it, the secret
 * code of an order, what the customer still pays at the counter, and the
 * handover itself. Who may hand over, when, and the locking are decided by
 * FulfilmentService (store account or administrator, order row locked).
 */
class PickupService
{
    /** Wrong codes before the order's code is locked for LOCK_MINUTES. */
    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 10;

    public function __construct(protected OrderStateMachine $machine, protected StoreSettlementService $settlements) {}

    /* ---- Availability ---- */

    public static function offeredBy(Branch $branch): bool
    {
        return (bool) $branch->pickup_enabled && (bool) PlatformSettings::get('orders.pickup_enabled');
    }

    /** @return list<string> the ways this branch hands over an order now */
    public static function methods(Branch $branch): array
    {
        return array_values(array_filter([
            $branch->delivery_enabled ? Order::METHOD_DELIVERY : null,
            self::offeredBy($branch) ? Order::METHOD_PICKUP : null,
        ]));
    }

    /** What a customer needs to find the branch. @return array<string, mixed> */
    public static function location(Branch $branch): array
    {
        return [
            'branch_id' => (int) $branch->id, 'branch_name' => $branch->name, 'store_name' => $branch->store?->name,
            'address' => $branch->address, 'lat' => (float) $branch->lat, 'lng' => (float) $branch->lng, 'phone' => $branch->phone,
            // Before the store confirms, this is only its usual duration.
            'estimated_preparation_minutes' => FulfilmentPolicy::defaultMinutes($branch),
        ];
    }

    /* ---- Code ---- */

    /** Called once by checkout, in its transaction. */
    public function open(Order $order): OrderPickup
    {
        return OrderPickup::query()->create(['order_id' => $order->id, 'code' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT)]);
    }

    /**
     * Checks a typed code under the order's lock. A wrong code is counted and
     * RETURNED (not thrown): the caller commits the count, then throws it.
     */
    public function check(OrderPickup $pickup, string $code): ?BusinessRuleException
    {
        $now = now();
        if ($pickup->locked_until !== null && $pickup->locked_until->gt($now)) {
            return $this->locked($pickup->locked_until, $now);
        }
        $typed = strtr(preg_replace('/\s+/u', '', $code), array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9)));
        if (hash_equals((string) $pickup->code, $typed)) {
            return null;
        }
        $failed = $pickup->failed_attempts + 1;
        if ($failed >= self::MAX_ATTEMPTS) {
            $pickup->forceFill(['failed_attempts' => 0, 'locked_until' => $now->copy()->addMinutes(self::LOCK_MINUTES)])->save();

            return $this->locked($pickup->locked_until, $now);
        }
        $pickup->forceFill(['failed_attempts' => $failed, 'locked_until' => null])->save();

        return new BusinessRuleException(__('fulfilment.errors.pickup_code_invalid', ['left' => self::MAX_ATTEMPTS - $failed]), 422,
            errorCode: 'pickup_code_invalid', current: ['attempts_left' => self::MAX_ATTEMPTS - $failed]);
    }

    private function locked(Carbon $until, Carbon $now): BusinessRuleException
    {
        $seconds = max(1, (int) ceil($now->diffInSeconds($until, false)));

        return new BusinessRuleException(__('fulfilment.errors.pickup_code_locked', ['minutes' => (int) ceil($seconds / 60)]), 429, $seconds, errorCode: 'pickup_code_locked');
    }

    /* ---- Money at the counter ---- */

    /** Cash the customer still pays to the restaurant (stored units). */
    public static function outstanding(Order $order): BigDecimal
    {
        if ($order->status->isTerminal()) {
            return Money::of(0);
        }

        return $order->payments->filter(fn (OrderPayment $p) => $p->status === OrderPayment::STATUS_PENDING && $p->method?->kind === 'cash')
            ->reduce(fn (BigDecimal $sum, OrderPayment $p) => $sum->plus((string) $p->amount), Money::of(0));
    }

    /** A payment's name for the customer: cash of a self-pickup order is paid at the restaurant, not on a delivery. */
    public static function methodLabel(Order $order, OrderPayment $payment): ?string
    {
        return $order->isPickup() && $payment->method?->kind === 'cash' ? __('fulfilment.customer_pickup.payment.cash') : $payment->method?->name;
    }

    /** How the order is paid, for its customer, the store and the dashboard. @return array<string, mixed> */
    public static function payment(Order $order): array
    {
        $fmt = fn ($v) => Denomination::presentString((string) $v, $order->currency);
        $due = self::outstanding($order);
        $kinds = $order->payments->reject(fn (OrderPayment $p) => $p->status === OrderPayment::STATUS_CANCELLED)->map(fn (OrderPayment $p) => $p->method?->kind)->filter()->unique()->values();
        $kind = $kinds->count() > 1 ? 'mixed' : ($kinds->first() ?? 'none');

        return [
            'method' => $kind,
            'method_label' => __('fulfilment.customer_pickup.payment.'.$kind),
            'currency' => $order->currency?->code,
            // Zero = already paid through WAFFRLI: nothing may be collected at the restaurant.
            'amount_due' => $fmt($due),
            'collect_cash' => $due->isPositive(),
        ];
    }

    /* ---- Handover ---- */

    /**
     * The order leaves the restaurant with its customer: cash is recorded as
     * taken by the branch, the order completes, the restaurant's account gets
     * its entry. Runs under the order's lock; no driver is involved anywhere.
     */
    public function complete(Order $order, OrderFulfilment $f, OrderPickup $pickup, Actor $actor, ?string $overrideReason): Order
    {
        $now = now();
        foreach (OrderPayment::query()->with('method')->where('order_id', $order->id)->lockForUpdate()->get() as $payment) {
            if ($payment->method->kind === 'cash' && $payment->status === OrderPayment::STATUS_PENDING) {
                OrderPayment::query()->whereKey($payment->id)->update([
                    'collected_amount' => (string) $payment->amount, 'collected_by_branch_id' => $order->branch_id,
                    'status' => OrderPayment::STATUS_PAID, 'paid_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
        $collected = Money::of((string) (OrderPayment::query()->where('order_id', $order->id)->sum('collected_amount') ?: '0'));
        if (! $collected->isEqualTo((string) $order->total)) {
            throw new BusinessRuleException(__('admin.errors.payments_do_not_cover_total'), 409, errorCode: 'payment_incomplete');
        }

        $pickup->forceFill([
            'collected_at' => $now, 'verification' => $overrideReason === null ? OrderPickup::VERIFIED_BY_CODE : OrderPickup::VERIFIED_BY_OVERRIDE,
            'confirmed_by_type' => $actor->type, 'confirmed_by_id' => $actor->id, 'override_reason' => $overrideReason, 'failed_attempts' => 0, 'locked_until' => null,
        ])->save();
        $this->settlements->recordPickupSale($order);

        return $this->machine->transition($order, OrderStatus::Delivered, $actor->type, $actor->id, ['delivered_at' => $now], $overrideReason);
    }

    /* ---- What the customer sees ---- */

    /** submitted → preparing → ready_for_pickup → collected | cancelled (confirmed is the moment preparation starts). */
    public static function stage(Order $order): string
    {
        return match ($order->status) {
            OrderStatus::Pending => 'submitted',
            OrderStatus::Cancelled => 'cancelled',
            OrderStatus::Delivered => 'collected',
            default => $order->fulfilment?->ready_at !== null ? 'ready_for_pickup' : ($order->fulfilment !== null ? 'preparing' : 'confirmed'),
        };
    }

    /**
     * The customer's own view. $withCode only for the owner's order details:
     * a list, a store or a notification never carries it.
     *
     * @return array<string, mixed>
     */
    public static function forCustomer(Order $order, bool $withCode): array
    {
        $f = $order->fulfilment;
        $stage = self::stage($order);
        $steps = ['submitted' => $order->created_at, 'confirmed' => $order->accepted_at, 'preparing' => $f?->preparation_started_at, 'ready_for_pickup' => $f?->ready_at, 'collected' => $order->pickup?->collected_at];
        $reached = $stage === 'cancelled' ? null : array_search($stage, array_keys($steps), true);
        $open = $order->status === OrderStatus::Accepted;

        return [
            'stage' => $stage,
            'stage_label' => __('fulfilment.customer_pickup.stages.'.$stage),
            'location' => $order->branch !== null ? self::location($order->branch) : null,
            'preparation_minutes' => $f?->original_prep_minutes,
            'expected_ready_at' => $open ? $f?->current_ready_at?->toIso8601String() : null,
            'is_delayed' => $open && $f !== null && $f->ready_at === null && $f->current_ready_at !== null && $f->current_ready_at->isPast(),
            'ready_at' => $f?->ready_at?->toIso8601String(),
            'collected_at' => $order->pickup?->collected_at?->toIso8601String(),
            'payment' => self::payment($order),
            'timeline' => collect($steps)->map(fn ($at, string $key) => [
                'key' => $key, 'label' => __('fulfilment.customer_pickup.stages.'.$key),
                'done' => $reached !== null ? array_search($key, array_keys($steps), true) <= $reached : $at !== null,
                'at' => $at?->toIso8601String(),
            ])->values()->all(),
            'server_time' => now()->toIso8601String(),
        ] + ($withCode ? ['code' => $open ? $order->pickup?->code : null] : []);
    }

    /** What the store needs at the counter: how it is paid, never the code. @return array<string, mixed> */
    public static function forStore(Order $order): array
    {
        return [
            'payment' => self::payment($order),
            'code_required' => $order->status === OrderStatus::Accepted,
            'collected_at' => $order->pickup?->collected_at?->toIso8601String(),
            'confirmed_by' => $order->pickup?->confirmed_by_type,
        ];
    }

    public static function assertNotPickup(Order $order): void
    {
        if ($order->isPickup()) {
            throw new BusinessRuleException(__('fulfilment.errors.pickup_order_no_driver'), 409, errorCode: 'pickup_order_no_driver');
        }
    }
}
