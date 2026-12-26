<?php

namespace App\Services\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderRestaurantPayment;
use App\Models\OrderStatusHistory;
use App\Models\RestaurantPaymentClaim;
use App\Notifications\DriverRestaurantPaymentClaimUpdate;
use App\Services\Audit\AdminAudit;
use App\Services\Notifications\AdminAlerts;
use App\Services\Realtime\Notify;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WAFFRLI (driver phase 7) — a driver paid the restaurant while offline and
 * the order was cancelled, delivered or given to another driver before the
 * confirmation reached the server.
 *
 *  - The driver states the payment (submit); nothing financial happens.
 *  - An administrator with `settlements.manage` decides. Nothing is ever
 *    approved automatically.
 *  - Approval writes the order's one order_restaurant_payments row, for the
 *    driver who paid. The settlement rules are unchanged: the row belongs to
 *    the business day of the APPROVAL, so a day already settled stays closed.
 *  - The restaurant is owed once: when the order already has a recorded
 *    payment, an approval is refused (uq_orp_order is the second line).
 *
 * Driver phase 7.1: while a claim is pending, no other driver can confirm a
 * payment of the order (RestaurantPaymentHoldService). The operations team
 * can state a claim for a driver who could not; it needs the same decision.
 *
 * A rejected claim is opened again when the driver states ANOTHER payment (a
 * new operation_id): the money may really be out this time. A repeat of a
 * request that was already decided only returns the decision.
 *
 * Every step locks the order first, like RestaurantPaymentService::confirm().
 */
class RestaurantPaymentClaimService
{
    public function __construct(protected RestaurantPaymentHoldService $holds) {}

    /** @return array{claim: RestaurantPaymentClaim, replayed: bool} */
    public function submit(Driver $driver, int $orderId, string $amount, ?string $currencyCode, string $operationId, ?Carbon $paidAt, ?string $note): array
    {
        return DB::transaction(function () use ($driver, $orderId, $amount, $currencyCode, $operationId, $paidAt, $note) {
            $order = $this->ownedOnce($driver, $orderId, lock: true);
            $currency = $order->currency;
            if ($order->restaurant_payable_amount === null) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.not_applicable'), 409, errorCode: 'restaurant_payment_not_applicable');
            }
            if ($currencyCode !== null && strtoupper($currencyCode) !== strtoupper((string) $currency->code)) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.currency_mismatch', ['currency' => $currency->code]), 422, errorCode: 'restaurant_payment_currency_mismatch');
            }
            // The displayed amount is converted to stored units exactly once, here.
            $stored = Denomination::toStored($amount, $currency);
            if ($stored === null) {
                throw new BusinessRuleException(__('validation.decimal', ['attribute' => 'amount', 'decimal' => Denomination::decimals($currency)]), 422);
            }
            $payable = Money::of((string) $order->restaurant_payable_amount);

            $existing = RestaurantPaymentClaim::query()->where('order_id', $order->id)->where('driver_id', $driver->id)->first();
            if ($existing !== null && ! $existing->canBeStatedAgain($operationId)) {
                if (! Money::of((string) $existing->amount)->isEqualTo((string) $stored)) {
                    throw new BusinessRuleException(__('messages.driver.restaurant_payment_claim.already_submitted'), 409, errorCode: 'restaurant_payment_claim_exists');
                }

                return ['claim' => $existing, 'replayed' => true];
            }
            $payment = OrderRestaurantPayment::query()->where('order_id', $order->id)->first();
            if ($payment !== null && (int) $payment->driver_id === (int) $driver->id) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment_claim.already_recorded'), 409, errorCode: 'restaurant_payment_already_confirmed');
            }
            // On hold the normal confirmation is refused, so a driver who already paid states it here.
            if ($payment === null && RestaurantPaymentHoldService::currentFresh($order) === null && (int) $order->driver_id === (int) $driver->id && in_array($order->status, OrderStatus::onTheRoadCases(), true)) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment_claim.use_confirmation'), 409, errorCode: 'restaurant_payment_still_possible');
            }
            if (! $payable->isEqualTo((string) $stored)) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.amount_mismatch', [
                    'amount' => Denomination::presentString((string) $payable, $currency).' '.$currency->code,
                ]), 422, errorCode: 'restaurant_payment_amount_mismatch');
            }
            if (RestaurantPaymentClaim::query()->where('driver_id', $driver->id)->where('operation_id', $operationId)->exists()) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment_claim.operation_reused'), 409, errorCode: 'operation_id_reused');
            }

            return ['claim' => $this->create($order, $driver, $operationId, $paidAt, $note, null, rejected: $existing), 'replayed' => false];
        }, 3);
    }

    /**
     * The operations team states the payment for a driver who has no way to do it (the order left the phone
     * before "paid" was pressed). Only a claim: it needs the same decision as the driver's own.
     */
    public function recordForDriver(Order $order, Driver $driver, Admin $admin, ?string $note, bool $announce = true): RestaurantPaymentClaim
    {
        if (! AdminPermissions::allows($admin, 'settlements.manage') && ! AdminPermissions::allows($admin, 'orders.assign')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }

        return DB::transaction(function () use ($order, $driver, $admin, $note, $announce) {
            $order = $this->ownedOnce($driver, (int) $order->getKey(), lock: true);
            if ($order->restaurant_payable_amount === null) {
                throw new BusinessRuleException(__('messages.driver.restaurant_payment.not_applicable'), 409, errorCode: 'restaurant_payment_not_applicable');
            }
            $existing = RestaurantPaymentClaim::query()->where('order_id', $order->id)->where('driver_id', $driver->id)->first();
            if ($existing !== null) {
                return $existing;
            }
            if (OrderRestaurantPayment::query()->where('order_id', $order->id)->where('driver_id', $driver->id)->exists()) {
                throw new BusinessRuleException(__('admin.restaurant_payment_checks.already_recorded'), 409, errorCode: 'restaurant_payment_already_confirmed');
            }

            return $this->create($order, $driver, (string) Str::uuid(), null, $note, $admin, $announce);
        }, 3);
    }

    /** The order is locked. The claim stops every other payment of the order until it is decided. */
    protected function create(Order $order, Driver $driver, string $operationId, ?Carbon $paidAt, ?string $note, ?Admin $admin, bool $announce = true, ?RestaurantPaymentClaim $rejected = null): RestaurantPaymentClaim
    {
        $before = RestaurantPaymentHoldService::currentFresh($order);
        $claim = $rejected ?? new RestaurantPaymentClaim;
        if ($rejected !== null) {
            $claim->forceFill([
                'earlier_statements' => [...($claim->earlier_statements ?? []), $claim->statement()],
                'created_at' => now(), 'reviewed_by_admin_id' => null, 'reviewed_at' => null, 'review_note' => null,
            ]);
        }
        $claim->forceFill([
            'order_id' => $order->id, 'driver_id' => $driver->id, 'currency_id' => $order->currency_id, 'amount' => Money::toStorage(Money::of((string) $order->restaurant_payable_amount)),
            'operation_id' => $operationId, 'paid_at' => $paidAt, 'driver_note' => filled($note) ? trim($note) : null, 'submitted_by_admin_id' => $admin?->id,
            'order_status' => $order->status->value, 'order_driver_id' => $order->driver_id, 'status' => RestaurantPaymentClaim::STATUS_PENDING,
        ]);
        $claim->save();
        $this->holds->answeredByClaim((int) $order->id, (int) $driver->id);
        AdminAudit::log('restaurant_payment_claim.submitted', $claim, ['order_id' => (int) $order->id, 'driver_id' => (int) $driver->id, 'amount' => (string) $claim->amount, 'order_status' => $order->status->value] + ($rejected !== null ? ['from' => RestaurantPaymentClaim::STATUS_REJECTED] : []), $admin);
        AdminAlerts::send('driver.restaurant_payment_claim', (int) $order->id, $order->order_number, ['driver' => (string) $driver->name], 'claim:'.$claim->id.($rejected !== null ? ':'.count($claim->earlier_statements) : ''));
        if ($announce) {
            $this->holds->announceChange($order, $before);
        }

        return $claim;
    }

    /** A rejected claim may still be approved later (a mistake found); an approved one is final. */
    public function approve(RestaurantPaymentClaim $claim, Admin $admin, ?string $note = null): RestaurantPaymentClaim
    {
        return $this->decide($claim, $admin, function (RestaurantPaymentClaim $claim, Order $order) use ($admin, $note) {
            $existing = OrderRestaurantPayment::query()->where('order_id', $order->id)->with('driver')->first();
            if ($existing !== null) {
                throw new BusinessRuleException(__('admin.restaurant_payment_claims.already_paid', ['driver' => $existing->driver?->name ?? '—']), 409, errorCode: 'restaurant_payment_already_confirmed');
            }
            if ($order->restaurant_payable_amount === null || ! Money::of((string) $order->restaurant_payable_amount)->isEqualTo((string) $claim->amount) || (int) $order->currency_id !== (int) $claim->currency_id) {
                throw new BusinessRuleException(__('admin.restaurant_payment_claims.amount_changed'), 409, errorCode: 'restaurant_payment_amount_mismatch');
            }
            $payment = OrderRestaurantPayment::query()->create([
                'order_id' => $order->id, 'driver_id' => $claim->driver_id, 'store_id' => $order->branch->store_id, 'branch_id' => $order->branch_id,
                'currency_id' => $claim->currency_id, 'amount' => $claim->amount, 'operation_id' => $claim->operation_id, 'confirmed_at' => now(),
            ]);
            $this->close($claim, RestaurantPaymentClaim::STATUS_APPROVED, $admin, $note, $payment);
            // The driver who has the order now must not pay the restaurant again.
            if ($order->driver_id !== null && (int) $order->driver_id !== (int) $claim->driver_id && in_array($order->status, OrderStatus::onTheRoadCases(), true)
                && ($current = Driver::query()->find($order->driver_id)) !== null) {
                Notify::send($current, new DriverRestaurantPaymentClaimUpdate('covered', $claim, $order), storeWhenMuted: true);
            }
        });
    }

    public function reject(RestaurantPaymentClaim $claim, Admin $admin, string $note): RestaurantPaymentClaim
    {
        if (trim($note) === '') {
            throw new BusinessRuleException(__('settlement_receipts.note_required'), 422);
        }

        return $this->decide($claim, $admin, function (RestaurantPaymentClaim $claim, Order $order) use ($admin, $note) {
            if ($claim->status !== RestaurantPaymentClaim::STATUS_PENDING) {
                throw new BusinessRuleException(__('admin.restaurant_payment_claims.already_decided'), 409, errorCode: 'claim_already_decided');
            }
            $before = RestaurantPaymentHoldService::currentFresh($order);
            $this->close($claim, RestaurantPaymentClaim::STATUS_REJECTED, $admin, $note, null);
            $this->holds->announceChange($order, $before);
        });
    }

    /** @param callable(RestaurantPaymentClaim, Order): void $decision */
    protected function decide(RestaurantPaymentClaim $claim, Admin $admin, callable $decision): RestaurantPaymentClaim
    {
        if (! AdminPermissions::allows($admin, 'settlements.manage')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }

        return DB::transaction(function () use ($claim, $decision) {
            $order = Order::query()->whereKey($claim->order_id)->lockForUpdate()->with('branch')->firstOrFail();
            $claim = RestaurantPaymentClaim::query()->whereKey($claim->getKey())->lockForUpdate()->firstOrFail();
            if ($claim->status === RestaurantPaymentClaim::STATUS_APPROVED) {
                throw new BusinessRuleException(__('admin.restaurant_payment_claims.already_decided'), 409, errorCode: 'claim_already_decided');
            }
            $decision($claim, $order);

            return $claim->refresh();
        }, 3);
    }

    protected function close(RestaurantPaymentClaim $claim, string $status, Admin $admin, ?string $note, ?OrderRestaurantPayment $payment): void
    {
        $from = $claim->status;
        $claim->forceFill([
            'status' => $status, 'reviewed_by_admin_id' => $admin->id, 'reviewed_at' => now(),
            'review_note' => filled($note) ? trim($note) : null, 'order_restaurant_payment_id' => $payment?->id,
        ])->save();
        AdminAudit::log('restaurant_payment_claim.'.$status, $claim, [
            'order_id' => (int) $claim->order_id, 'driver_id' => (int) $claim->driver_id, 'amount' => (string) $claim->amount, 'from' => $from, 'note' => $claim->review_note,
        ], $admin);
        if ($claim->driver !== null && ! $claim->driver->trashed()) {
            Notify::send($claim->driver, new DriverRestaurantPaymentClaimUpdate($status, $claim, $claim->order), storeWhenMuted: true);
        }
    }

    /** An order that was really assigned to this driver at some time; anything else is "not found". */
    protected function ownedOnce(Driver $driver, int $orderId, bool $lock = false): Order
    {
        $order = Order::query()->whereKey($orderId)->when($lock, fn ($q) => $q->lockForUpdate())->with('currency')->first();
        $owned = $order !== null && ((int) $order->driver_id === (int) $driver->id || OrderStatusHistory::query()->where('order_id', $order->id)
            ->where('driver_id', $driver->id)->where('to_status', OrderStatus::Assigned->value)->exists());
        if (! $owned) {
            throw new BusinessRuleException(__('messages.driver.order_not_found'), 404);
        }

        return $order;
    }
}
