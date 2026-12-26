<?php

namespace App\Services\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderRestaurantPayment;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-23) — the driver confirms, at pickup, that the
 * restaurant was paid the order's snapshotted restaurant payable.
 *
 *  - One confirmation per order (uq_orp_order): repeating the same request
 *    returns the existing confirmation (replayed), never a second payment.
 *  - The amount must equal the order's restaurant payable exactly, in the
 *    order currency (stored units after the caller's denomination
 *    conversion). A different amount is refused (the driver reports a
 *    problem instead); nothing is reimbursed on a guess.
 *  - Only for the driver's own order, while at or after pickup and before
 *    delivery or cancellation; orders placed before 2026-12-23 have no
 *    restaurant payable and answer 409.
 *  - Driver phase 7.1: refused while somebody else may already have paid
 *    (RestaurantPaymentHoldService); both the driver and the hold are read
 *    under the order's lock.
 */
class RestaurantPaymentService
{
    public function __construct(protected DriverDeliveryService $deliveries) {}

    /** @return array{payment: OrderRestaurantPayment, replayed: bool} */
    public function confirm(Driver $driver, int|string $orderId, string $storedAmount, ?string $currencyCode, ?string $operationId): array
    {
        $order = $this->deliveries->ownOrder($driver, $orderId);

        return DB::transaction(function () use ($driver, $order, $storedAmount, $currencyCode, $operationId) {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->with(['currency', 'branch'])->firstOrFail();
            // The order may have been given to another driver while this request waited for the lock.
            if ((int) $order->driver_id !== (int) $driver->id) {
                throw new BusinessRuleException(__('messages.driver.order_not_found'), 404);
            }
            $existing = OrderRestaurantPayment::query()->where('order_id', $order->id)->first();
            if ($order->restaurant_payable_amount === null) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.not_applicable'), 409, errorCode: 'restaurant_payment_not_applicable');
            }
            if ($currencyCode !== null && strtoupper($currencyCode) !== strtoupper((string) $order->currency->code)) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.currency_mismatch', ['currency' => $order->currency->code]), 422, errorCode: 'restaurant_payment_currency_mismatch');
            }
            $expected = Money::of((string) $order->restaurant_payable_amount);
            if ($existing !== null) {
                if (! Money::of((string) $existing->amount)->isEqualTo($storedAmount)) {
                    throw new BusinessRuleException(__('messages.driver.restaurant_payment.already_confirmed'), 409, errorCode: 'restaurant_payment_already_confirmed');
                }

                return ['payment' => $existing, 'replayed' => true];
            }
            if (! in_array($order->status, [OrderStatus::Assigned, OrderStatus::PickedUp, OrderStatus::DriverArrived], true)) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.not_allowed'), 409, errorCode: 'restaurant_payment_not_allowed');
            }
            if (RestaurantPaymentHoldService::currentFresh($order) !== null) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.on_hold'), 409, errorCode: 'restaurant_payment_on_hold', current: ['restaurant_payment' => self::present($order)]);
            }
            if (! $expected->isEqualTo($storedAmount)) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.amount_mismatch', [
                    'amount' => Denomination::presentString((string) $expected, $order->currency).' '.$order->currency->code,
                ]), 422, errorCode: 'restaurant_payment_amount_mismatch');
            }

            try {
                $payment = OrderRestaurantPayment::query()->create([
                    'order_id' => $order->id, 'driver_id' => $driver->id,
                    'store_id' => $order->branch->store_id, 'branch_id' => $order->branch_id,
                    'currency_id' => $order->currency_id, 'amount' => Money::toStorage($expected),
                    'operation_id' => $operationId, 'confirmed_at' => now(),
                ]);
            } catch (QueryException) {
                // A concurrent identical confirmation won the unique index.
                return ['payment' => OrderRestaurantPayment::query()->where('order_id', $order->id)->firstOrFail(), 'replayed' => true];
            }

            return ['payment' => $payment, 'replayed' => false];
        }, 3);
    }

    /** API shape (displayed denomination of the order currency). */
    public static function present(Order $order): array
    {
        $payment = $order->relationLoaded('restaurantPayment') ? $order->restaurantPayment : $order->restaurantPayment()->first();
        $currency = $order->currency;
        $hold = RestaurantPaymentHoldService::present($order);

        return [
            'required' => $order->restaurant_payable_amount !== null,
            'status' => $order->restaurant_payable_amount === null ? 'not_applicable' : ($payment ? 'confirmed' : 'pending'),
            'amount' => $payment ? Denomination::presentString((string) $payment->amount, $currency) : null,
            'confirmed_at' => $payment?->confirmed_at?->toIso8601String(),
            // Driver phase 7.1 (additive): whether the recorded payment is this driver's own (null while none is recorded).
            'confirmed_by_me' => $payment ? (int) $payment->driver_id === (int) $order->driver_id : null,
            // Driver phase 7.1 (additive): another driver had this order before, so somebody else may have paid. Never who.
            'reassigned' => $order->loadMissing('driverAssignments')->driverAssignments->contains(fn ($row) => (int) $row->driver_id !== (int) $order->driver_id),
            // Whether POST /orders/{order}/restaurant-payment is accepted now (allowed_actions is unchanged for older apps).
            'can_confirm' => $order->restaurant_payable_amount !== null && $payment === null && ! $hold['on_hold']
                && in_array($order->status, [OrderStatus::Assigned, OrderStatus::PickedUp, OrderStatus::DriverArrived], true),
            // Driver phase 7.1 (additive): do not pay the restaurant now; `status` stays `pending` for older apps.
        ] + $hold;
    }
}
