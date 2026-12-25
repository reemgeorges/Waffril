<?php

namespace App\Services\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderRestaurantPayment;
use App\Models\RestaurantPaymentCheck;
use App\Models\RestaurantPaymentClaim;
use App\Notifications\DriverRestaurantPaymentClaimUpdate;
use App\Services\Audit\AdminAudit;
use App\Services\Notifications\AdminAlerts;
use App\Services\Realtime\Notify;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (driver phase 7.1) — when the driver of an order must NOT pay the
 * restaurant, because somebody may already have paid.
 *
 *  - claim_under_review: a claim for this order waits for a decision
 *    (App\Services\Driver\RestaurantPaymentClaimService).
 *  - previous_driver_check: the order was taken from a driver whose phone
 *    may hold a payment the server has not received. Only the operations
 *    team can answer; until then the answer is "unknown", never "not paid".
 *
 * A hold stops the payment only: pickup and delivery go on. It writes
 * nothing financial. Callers that decide on a hold hold the order's lock.
 */
class RestaurantPaymentHoldService
{
    public const REASON_CLAIM = 'claim_under_review';

    public const REASON_PREVIOUS_DRIVER = 'previous_driver_check';

    public const PAID = 'paid';

    public const NOT_PAID = 'not_paid';

    public const UNKNOWN = 'unknown';

    /**
     * The order's hold now, or null. Uses loaded relations (lists) or reads the database.
     *
     * @return array{reason: string, since: ?Carbon, claimed_by_me: bool}|null
     */
    public static function current(Order $order): ?array
    {
        if ($order->restaurant_payable_amount === null || ! in_array($order->status, OrderStatus::onTheRoadCases(), true)) {
            return null;
        }
        $order->loadMissing(['restaurantPayment', 'restaurantPaymentClaims', 'restaurantPaymentChecks']);
        if ($order->restaurantPayment !== null) {
            return null;
        }
        $claims = $order->restaurantPaymentClaims->where('status', RestaurantPaymentClaim::STATUS_PENDING)->sortBy('id');
        if ($claims->isNotEmpty()) {
            return ['reason' => self::REASON_CLAIM, 'since' => $claims->first()->created_at, 'claimed_by_me' => $claims->contains(fn ($claim) => (int) $claim->driver_id === (int) $order->driver_id)];
        }
        $check = self::openChecks($order)->first();

        return $check === null ? null : ['reason' => self::REASON_PREVIOUS_DRIVER, 'since' => $check->opened_at, 'claimed_by_me' => false];
    }

    /** The same answer from the database, for decisions made under the order's lock. */
    public static function currentFresh(Order $order): ?array
    {
        return self::current($order->unsetRelation('restaurantPayment')->unsetRelation('restaurantPaymentClaims')->unsetRelation('restaurantPaymentChecks'));
    }

    /** Open questions about OTHER drivers: the driver who has the order again knows whether they paid. */
    public static function openChecks(Order $order)
    {
        return $order->restaurantPaymentChecks->where('status', RestaurantPaymentCheck::STATUS_OPEN)
            ->filter(fn ($check) => (int) $check->driver_id !== (int) $order->driver_id)->sortBy('id')->values();
    }

    /** Whether taking the order from its driver now needs an answer about the restaurant payment. */
    public static function needsAnswer(Order $order): bool
    {
        return $order->driver_id !== null && $order->status === OrderStatus::Assigned
            && $order->restaurant_payable_amount !== null && Money::of((string) $order->restaurant_payable_amount)->isPositive()
            && ! OrderRestaurantPayment::query()->where('order_id', $order->id)->exists();
    }

    /**
     * The order (locked by the caller, already changed) was taken from $previousDriverId. No statement counts as
     * "unknown". "paid" does not record a payment: it states a claim, which still needs a decision.
     */
    public function handover(Order $order, int $previousDriverId, Admin $admin, ?string $statement): void
    {
        $previous = Driver::withTrashed()->find($previousDriverId);
        if ($statement === self::PAID && $previous !== null) {
            $claim = app(RestaurantPaymentClaimService::class)->recordForDriver($order, $previous, $admin, null, announce: false);
            if ($claim->status === RestaurantPaymentClaim::STATUS_PENDING) {
                return;
            }
            // An earlier claim was rejected and the driver is said to have paid again: nobody knows until it is checked.
        }
        $cleared = $statement === self::NOT_PAID;
        $check = RestaurantPaymentCheck::query()->where('order_id', $order->id)->where('driver_id', $previousDriverId)->lockForUpdate()->first() ?? new RestaurantPaymentCheck;
        $check->forceFill([
            'order_id' => $order->id, 'driver_id' => $previousDriverId, 'opened_at' => now(), 'opened_by_admin_id' => $admin->id,
            'status' => $cleared ? RestaurantPaymentCheck::STATUS_CLEARED : RestaurantPaymentCheck::STATUS_OPEN,
            'cleared_at' => $cleared ? now() : null, 'cleared_by_admin_id' => $cleared ? $admin->id : null, 'note' => null,
        ])->save();
        AdminAudit::log('restaurant_payment_check.'.($cleared ? 'cleared' : 'opened'), $order, ['driver_id' => $previousDriverId, 'statement' => $statement ?? self::UNKNOWN], $admin);
        if (! $cleared) {
            AdminAlerts::send('driver.restaurant_payment_check', (int) $order->id, $order->order_number, ['driver' => (string) ($previous?->name ?? '—')], 'check:'.$check->id.':'.$check->opened_at->getTimestamp());
        }
    }

    /** The operations team found that the previous drivers did not pay. Does not touch claims. */
    public function clear(Order $order, Admin $admin, string $note): void
    {
        if (! AdminPermissions::allows($admin, 'orders.assign')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
        if (trim($note) === '') {
            throw new BusinessRuleException(__('settlement_receipts.note_required'), 422);
        }
        DB::transaction(function () use ($order, $admin, $note) {
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $before = self::currentFresh($order);
            $checks = RestaurantPaymentCheck::query()->where('order_id', $order->id)->where('status', RestaurantPaymentCheck::STATUS_OPEN)->lockForUpdate()->get();
            if ($checks->isEmpty()) {
                throw new BusinessRuleException(__('admin.restaurant_payment_checks.nothing_open'), 409, errorCode: 'restaurant_payment_check_closed');
            }
            foreach ($checks as $check) {
                $check->forceFill(['status' => RestaurantPaymentCheck::STATUS_CLEARED, 'cleared_at' => now(), 'cleared_by_admin_id' => $admin->id, 'note' => mb_substr(trim($note), 0, 500)])->save();
                AdminAudit::log('restaurant_payment_check.cleared', $order, ['driver_id' => (int) $check->driver_id, 'note' => $check->note], $admin);
            }
            $this->announceChange($order, $before);
        }, 3);
    }

    /** A claim of this driver answers the question about them. */
    public function answeredByClaim(int $orderId, int $driverId): void
    {
        RestaurantPaymentCheck::query()->where('order_id', $orderId)->where('driver_id', $driverId)->where('status', RestaurantPaymentCheck::STATUS_OPEN)
            ->update(['status' => RestaurantPaymentCheck::STATUS_CLAIMED, 'updated_at' => now()]);
    }

    /** A driver just received the order: said once more as a message, because older apps do not show the hold. */
    public function announceToNewDriver(Order $order, Driver $driver): void
    {
        $hold = self::currentFresh($order);
        if ($hold !== null && ! $hold['claimed_by_me']) {
            Notify::send($driver, new DriverRestaurantPaymentClaimUpdate('on_hold', null, $order), storeWhenMuted: true);
        }
    }

    /** Tells the driver who has the order that the payment stopped, or may be made again. */
    public function announceChange(Order $order, ?array $before): void
    {
        $now = self::currentFresh($order);
        $kind = match (true) {
            $order->driver_id === null, $now === $before => null,
            $now !== null && ($before === null || $now['reason'] !== $before['reason']) && ! $now['claimed_by_me'] => 'on_hold',
            $now === null && $before !== null && $order->restaurantPayment === null => 'released',
            default => null,
        };
        if ($kind !== null && ($driver = Driver::query()->find($order->driver_id)) !== null) {
            Notify::send($driver, new DriverRestaurantPaymentClaimUpdate($kind, null, $order), storeWhenMuted: true);
        }
    }

    /** API shape inside `restaurant_payment`. */
    public static function present(Order $order): array
    {
        $hold = self::current($order);

        return [
            'on_hold' => $hold !== null,
            'hold' => $hold === null ? null : [
                'reason' => $hold['reason'],
                'message' => __('messages.driver.restaurant_payment.hold.'.($hold['claimed_by_me'] ? 'own_claim' : $hold['reason'])),
                'since' => $hold['since']?->toIso8601String(),
                'claimed_by_me' => $hold['claimed_by_me'],
            ],
        ];
    }
}
