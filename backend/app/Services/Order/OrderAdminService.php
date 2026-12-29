<?php

namespace App\Services\Order;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\BranchProduct;
use App\Models\DeliveryOffer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderCancellation;
use App\Models\OrderCancellationRequest;
use App\Models\OrderPayment;
use App\Models\PlusCycle;
use App\Models\StorePackage;
use App\Notifications\CustomerOrderUpdate;
use App\Notifications\DriverOrderUpdate;
use App\Services\Audit\AdminAudit;
use App\Services\Catalog\BranchHoursService;
use App\Services\Catalog\StorePackageService;
use App\Services\Delivery\DeliveryOfferService;
use App\Services\Driver\DriverRecommendationService;
use App\Services\Driver\RestaurantPaymentHoldService;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Plus\PlusService;
use App\Services\Realtime\Notify;
use App\Services\StoreApp\BranchPauseService;
use App\Services\Wallet\WalletLedger;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Money;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WAFFRLI (2026-10-31) — admin order workflow (also reusable by future
 * APIs). Every method checks its own permission, runs in one transaction
 * and goes through OrderStateMachine.
 *
 * Cancellation financial rules:
 *  - before pickup: every wallet payment is reversed in full, pending cash
 *    is cancelled, a used PLUS free delivery is restored;
 *  - after pickup (needs `orders.cancel_after_pickup`): the admin records
 *    the driver's handling and the cash actually collected; the wallet
 *    reversal is chosen between 0 and the reversible amount; collected
 *    cash can only go back to the customer as a capped wallet refund; the
 *    free-delivery restore is the admin's choice.
 *  - one cancellation per order (unique), idempotent on its key; a wallet
 *    payment can be reversed only once (ledger unique key).
 */
class OrderAdminService
{
    public function __construct(
        protected OrderStateMachine $machine,
        protected WalletLedger $ledger,
        protected RefundService $refunds,
        protected BranchHoursService $hours,
        protected DriverRecommendationService $recommendations,
        protected PlusService $plus,
        protected BranchPauseService $pauses,
    ) {}

    protected function authorize(Admin $admin, string $permission): void
    {
        if (! AdminPermissions::allows($admin, $permission)) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
    }

    /** Scheduled orders become acceptable this many minutes before their time. */
    public function acceptanceOpensAt(Order $order): ?Carbon
    {
        if (! $order->isScheduled()) {
            return null;
        }

        return $order->scheduled_for->copy()->subMinutes((int) PlatformSettings::get('orders.scheduled_acceptance_window_minutes'));
    }

    /**
     * Administrative approval. All checks below are unchanged.
     *
     * 2026-12-26 (phase 6): what follows depends on the branch
     * (FulfilmentService::approve):
     *  - Store Application in use: the order stays `pending` and the store is
     *    asked to confirm; `accepted` happens at that confirmation;
     *  - otherwise the administrator confirms for the store in this same
     *    action, with the mandatory preparation time in minutes, and the
     *    order becomes `accepted` immediately, exactly as before.
     */
    public function accept(Order $order, Admin $admin, ?int $preparationMinutes = null): Order
    {
        $this->authorize($admin, 'orders.accept');

        return DB::transaction(function () use ($order, $admin, $preparationMinutes) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            if ($order->status !== OrderStatus::Pending) {
                throw new BusinessRuleException(__('admin.errors.order_not_pending'));
            }
            if ($order->fulfilment()->exists()) {
                throw new BusinessRuleException(__('fulfilment.errors.already_approved'), 409, errorCode: 'already_approved');
            }

            $opensAt = $this->acceptanceOpensAt($order);
            if ($opensAt && now()->lt($opensAt)) {
                throw new BusinessRuleException(__('admin.errors.scheduled_not_yet_acceptable', ['at' => $opensAt->toDateTimeString()]));
            }

            $branch = $order->branch;
            $at = $order->isScheduled() ? $order->scheduled_for : now();
            if (! $branch || ! $this->hours->isOpenAt($branch, $at) || (! $order->isScheduled() && ! $branch->is_accepting_orders && ! $this->pauses->startedAfter($branch, $order->created_at))) {
                throw new BusinessRuleException(__('admin.errors.branch_closed'), errorCode: 'store_closed');
            }

            foreach ($order->items()->with('options')->get() as $item) {
                // 2026-12-23: a package line — still orderable at the branch.
                if ($item->store_package_id !== null) {
                    $package = StorePackage::withTrashed()->find($item->store_package_id);
                    if (! $package || app(StorePackageService::class)->unavailableReason($package, $branch) !== null) {
                        throw new BusinessRuleException(__('admin.errors.item_unavailable_cancel_instead'));
                    }

                    continue;
                }
                $branchProduct = $item->branch_product_id ? BranchProduct::find($item->branch_product_id) : null;
                if (! $branchProduct || ! $branchProduct->is_available || ! $item->product || ! $item->product->is_active || $item->product->trashed()) {
                    throw new BusinessRuleException(__('admin.errors.item_unavailable_cancel_instead'));
                }
                foreach ($item->options as $option) {
                    $available = $option->product_option_id && $branchProduct->options()
                        ->where('product_option_id', $option->product_option_id)->where('is_available', true)->exists();
                    if (! $available) {
                        throw new BusinessRuleException(__('admin.errors.item_unavailable_cancel_instead'));
                    }
                }
            }

            $order = app(FulfilmentService::class)->approve($order, $admin, $preparationMinutes);
            if ($order->status === OrderStatus::Pending) {
                return $order; // waiting for the store's confirmation (audited as order.approved)
            }

            AdminAudit::log('order.accepted', $order, [], $admin);

            return $order;
        });
    }

    /**
     * Direct assignment (the workflow before delivery offers). While
     * delivery offers are enabled it is refused: drivers must accept an
     * offer; the only direct path is forceAssignDriver (emergencies).
     */
    public function assignDriver(Order $order, Driver $driver, Admin $admin, ?string $restaurantPaymentStatement = null): Order
    {
        $this->authorize($admin, 'orders.assign');
        if (DeliveryOfferService::enabled()) {
            throw new BusinessRuleException(__('admin.errors.dispatch_direct_assignment_disabled'), 409);
        }

        return $this->assignDirectly($order, $driver, $admin, 'order.driver_assigned', [], $restaurantPaymentStatement);
    }

    /**
     * Dispatch B4 (2026-11-10): emergency override while delivery offers are
     * enabled. Requires `orders.force_assign` and a written reason; keeps the
     * usual status and eligibility rules; any pending offer is withdrawn in
     * the same transaction (OrderStateMachine hook, reason admin_override).
     */
    public function forceAssignDriver(Order $order, Driver $driver, Admin $admin, string $reason, ?string $restaurantPaymentStatement = null): Order
    {
        $this->authorize($admin, 'orders.force_assign');
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new BusinessRuleException(__('admin.errors.force_assign_reason_required'), 422);
        }

        return $this->assignDirectly($order, $driver, $admin, 'order.driver_force_assigned', [
            'reason' => mb_substr($reason, 0, 500),
            'pending_offer_id' => DeliveryOffer::query()->where('pending_order_marker', $order->getKey())->value('id'),
        ], $restaurantPaymentStatement);
    }

    /**
     * @param  string|null  $restaurantPaymentStatement  driver phase 7.1: whether the previous driver already paid the
     *                                                   restaurant (RestaurantPaymentHoldService::PAID|NOT_PAID); anything else is "unknown"
     */
    protected function assignDirectly(Order $order, Driver $driver, Admin $admin, string $auditAction, array $auditExtra, ?string $restaurantPaymentStatement): Order
    {
        return DB::transaction(function () use ($order, $driver, $admin, $auditAction, $auditExtra, $restaurantPaymentStatement) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            PickupService::assertNotPickup($order);
            if (! in_array($order->status, [OrderStatus::Accepted, OrderStatus::Assigned], true)) {
                throw new BusinessRuleException(__('admin.errors.order_not_assignable'));
            }

            if (! $this->recommendations->isEligible($driver, $order)) {
                throw new BusinessRuleException(__('admin.errors.driver_not_eligible'));
            }

            $previousDriverId = $order->driver_id;
            $paymentUnclear = (int) $previousDriverId !== (int) $driver->id && RestaurantPaymentHoldService::needsAnswer($order);
            $order = $this->machine->transition($order, OrderStatus::Assigned, 'admin', $admin->id, [
                'driver_id' => $driver->id,
                'assigned_at' => now(),
                'assigned_by_admin_id' => $admin->id,
                // Dispatch B2: a direct (re)assignment is not an accepted offer.
                'assigned_via_offer_id' => null,
            ], null, $driver->id);

            AdminAudit::log($auditAction, $order, ['driver_id' => $driver->id] + array_filter($auditExtra, fn ($v) => $v !== null), $admin);

            if ($paymentUnclear) {
                app(RestaurantPaymentHoldService::class)->handover($order, (int) $previousDriverId, $admin, $restaurantPaymentStatement);
            }

            // WAFFRLI driver API (2026-11-02): stored driver notifications.
            Notify::send($driver, new DriverOrderUpdate('assigned', $order), storeWhenMuted: true);
            app(RestaurantPaymentHoldService::class)->announceToNewDriver($order, $driver);
            if ($previousDriverId && $previousDriverId !== $driver->id) {
                if ($previous = Driver::find($previousDriverId)) {
                    Notify::send($previous, new DriverOrderUpdate('unassigned', $order), storeWhenMuted: true);
                }
            }

            return $order;
        });
    }

    public function unassignDriver(Order $order, Admin $admin, ?string $restaurantPaymentStatement = null): Order
    {
        $this->authorize($admin, 'orders.assign');

        return DB::transaction(function () use ($order, $admin, $restaurantPaymentStatement) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $previous = $order->driver_id;
            $paymentUnclear = RestaurantPaymentHoldService::needsAnswer($order);

            $order = $this->machine->transition($order, OrderStatus::Accepted, 'admin', $admin->id, [
                'driver_id' => null,
                'assigned_at' => null,
                'assigned_by_admin_id' => null,
                'assigned_via_offer_id' => null,
            ], 'driver unassigned', $previous);

            AdminAudit::log('order.driver_unassigned', $order, ['driver_id' => $previous], $admin);
            if ($paymentUnclear) {
                app(RestaurantPaymentHoldService::class)->handover($order, (int) $previous, $admin, $restaurantPaymentStatement);
            }
            if ($previous) {
                if ($previousDriver = Driver::find($previous)) {
                    Notify::send($previousDriver, new DriverOrderUpdate('unassigned', $order), storeWhenMuted: true);
                }
            }

            return $order;
        });
    }

    /**
     * @param array{reason_code: string, note?: ?string, driver_handling?: string,
     *     cash_collected_amount?: string|int|float|null, wallet_reversal_amount?: string|int|float|null,
     *     refund_collected_cash_amount?: string|int|float|null, restore_free_delivery?: bool,
     *     idempotency_key?: ?string} $data
     */
    public function cancelByAdmin(Order $order, Admin $admin, array $data, ?OrderCancellationRequest $request = null): OrderCancellation
    {
        $this->authorize($admin, 'orders.cancel');

        return $this->cancel($order, 'admin', $admin, $data, $request);
    }

    /** Customer self-cancellation: only while the order is still pending (decided in cancel(), under the order's lock). */
    public function cancelByCustomer(Order $order, ?string $note = null, ?string $idempotencyKey = null): OrderCancellation
    {
        return $this->cancel($order, 'customer', null, [
            'reason_code' => 'customer_request',
            'note' => $note,
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    /**
     * 2026-12-25 (customer phase 7): the order's row lock is the FIRST statement,
     * and the status, the customer's right to cancel and the "after pickup"
     * permission are decided from the locked row only. The store, an
     * administrator or a driver may have moved the order between the caller's
     * read and this lock. On MySQL (REPEATABLE READ) a plain read before the
     * lock would also freeze an old snapshot for the reads that follow it.
     */
    protected function cancel(Order $order, string $by, ?Admin $admin, array $data, ?OrderCancellationRequest $request = null): OrderCancellation
    {
        $key = $data['idempotency_key'] ?? null ?: 'order:'.$order->getKey().':cancel:'.Str::uuid();

        return DB::transaction(function () use ($order, $by, $admin, $data, $request, $key) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());

            // Cancellation audit (2026-11-16): a repeated submit with the same key
            // (a second tap, a retry after a lost answer) returns the first
            // result instead of failing with "not cancellable".
            $existing = OrderCancellation::query()->where('idempotency_key', $key)->first();
            if ($existing) {
                return $existing;
            }

            $from = $order->status;

            if ($by === 'customer' && $from !== OrderStatus::Pending) {
                throw new BusinessRuleException(__('messages.customer.cancel_not_allowed'), 409, errorCode: 'cancel_not_allowed');
            }
            if (! in_array($from, [OrderStatus::Pending, OrderStatus::Accepted, ...OrderStatus::onTheRoadCases()], true)) {
                throw new BusinessRuleException(__('admin.errors.order_not_cancellable'));
            }
            if ($admin && $from->isAfterPickup()) {
                $this->authorize($admin, 'orders.cancel_after_pickup');
            }

            // The customer's request is re-checked under a row lock (lock order:
            // order, then request): an admin who rejected it a moment ago wins,
            // and its "rejected" is never overwritten by "approved".
            if ($request) {
                $request = OrderCancellationRequest::query()->lockForUpdate()->findOrFail($request->getKey());
                if ($request->status !== OrderCancellationRequest::STATUS_PENDING || (int) $request->order_id !== (int) $order->id) {
                    throw new BusinessRuleException(__('admin.errors.request_not_pending'));
                }
            } elseif ($by === 'admin') {
                // A direct admin cancellation also answers the customer's open
                // request for this order (approved, linked), so it never stays
                // pending forever (it blocks anonymization and the dashboard).
                $request = OrderCancellationRequest::query()->where('order_id', $order->id)
                    ->where('status', OrderCancellationRequest::STATUS_PENDING)->lockForUpdate()->first();
            }

            if (! in_array($data['reason_code'] ?? null, OrderCancellation::REASONS, true)) {
                throw new BusinessRuleException(__('admin.errors.invalid_reason'));
            }

            $afterPickup = $from->isAfterPickup();
            $handling = $afterPickup ? ($data['driver_handling'] ?? null) : 'not_applicable';
            if ($afterPickup && ! in_array($handling, array_diff(OrderCancellation::DRIVER_HANDLING, ['not_applicable']), true)) {
                throw new BusinessRuleException(__('admin.errors.driver_handling_required'));
            }

            $this->machine->transition($order, OrderStatus::Cancelled, $by, $admin?->id, [], $data['note'] ?? null, $order->driver_id);

            $walletReversed = Money::of(0);
            $cashCollected = Money::of(0);
            $collectedCashPayment = null;

            foreach (OrderPayment::query()->where('order_id', $order->id)->lockForUpdate()->get() as $payment) {
                $kind = $payment->method->kind;

                if ($kind === 'wallet' && $payment->status === OrderPayment::STATUS_PAID) {
                    $reversible = $payment->returnableAmount();
                    $amount = $afterPickup && array_key_exists('wallet_reversal_amount', $data) && $data['wallet_reversal_amount'] !== null
                        ? Money::of((string) $data['wallet_reversal_amount'])
                        : $reversible;

                    if ($amount->isLessThan(0) || $amount->isGreaterThan($reversible)) {
                        throw new BusinessRuleException(__('admin.errors.reversal_exceeds_reversible', ['max' => (string) $reversible]));
                    }

                    if ($amount->isGreaterThan(0)) {
                        $this->ledger->creditReversal($payment, $amount);
                        $newReversed = Money::of((string) $payment->reversed_amount)->plus($amount);
                        OrderPayment::query()->whereKey($payment->id)->update([
                            'reversed_amount' => Money::toStorage($newReversed),
                            'status' => $newReversed->isEqualTo((string) $payment->collected_amount) ? OrderPayment::STATUS_REVERSED : OrderPayment::STATUS_PAID,
                            'updated_at' => now(),
                        ]);
                        $walletReversed = $walletReversed->plus($amount);
                    }
                } elseif ($kind === 'cash' && $payment->status === OrderPayment::STATUS_PENDING) {
                    $collected = $afterPickup ? Money::of((string) ($data['cash_collected_amount'] ?? 0)) : Money::of(0);

                    if ($collected->isLessThan(0) || $collected->isGreaterThan((string) $payment->amount)) {
                        throw new BusinessRuleException(__('admin.errors.cash_collected_exceeds_amount'));
                    }

                    if ($collected->isGreaterThan(0)) {
                        OrderPayment::query()->whereKey($payment->id)->update([
                            'collected_amount' => Money::toStorage($collected),
                            'collected_by_driver_id' => $order->driver_id,
                            'status' => OrderPayment::STATUS_PAID,
                            'paid_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $cashCollected = $collected;
                        $collectedCashPayment = $payment;
                    } else {
                        OrderPayment::query()->whereKey($payment->id)->update(['status' => OrderPayment::STATUS_CANCELLED, 'updated_at' => now()]);
                    }
                } elseif ($payment->status === OrderPayment::STATUS_PENDING) {
                    OrderPayment::query()->whereKey($payment->id)->update(['status' => OrderPayment::STATUS_CANCELLED, 'updated_at' => now()]);
                }
            }

            $restore = $order->free_delivery_applied && $order->plus_cycle_id
                && ($afterPickup ? (bool) ($data['restore_free_delivery'] ?? false) : true);
            if ($restore) {
                $restore = $this->plus->restoreFreeDelivery(PlusCycle::findOrFail($order->plus_cycle_id));
            }

            $cancellation = OrderCancellation::create([
                'order_id' => $order->id,
                'from_status' => $from->value,
                'cancelled_by' => $by,
                'admin_id' => $admin?->id,
                'cancellation_request_id' => $request?->id,
                'reason_code' => $data['reason_code'],
                'note' => $data['note'] ?? null,
                'driver_id' => $order->driver_id,
                'driver_handling' => $handling,
                'cash_collected_amount' => Money::toStorage($cashCollected),
                'wallet_reversed_amount' => Money::toStorage($walletReversed),
                'free_delivery_restored' => (bool) $restore,
                'idempotency_key' => $key,
            ]);

            $refundCash = Money::of((string) ($data['refund_collected_cash_amount'] ?? 0));
            if ($refundCash->isGreaterThan(0)) {
                if (! $collectedCashPayment || ! $admin) {
                    throw new BusinessRuleException(__('admin.errors.no_collected_cash_to_refund'));
                }
                $this->refunds->refund($collectedCashPayment, (string) $refundCash, 'order_cancelled', $data['note'] ?? null, $admin, $key.':cash-refund', $cancellation);
            }

            if ($request) {
                $request->forceFill([
                    'status' => OrderCancellationRequest::STATUS_APPROVED,
                    'resolved_by_admin_id' => $admin?->id,
                    'resolved_at' => now(),
                ])->save();
            }

            if ($order->driver_id) {
                if ($assigned = Driver::find($order->driver_id)) {
                    Notify::send($assigned, new DriverOrderUpdate('cancelled', $order), storeWhenMuted: true);
                }
            }

            if ($admin) {
                AdminAudit::log('order.cancelled', $order, [
                    'from' => $from->value,
                    'reason' => $data['reason_code'],
                    'wallet_reversed' => Money::toStorage($walletReversed),
                    'cash_collected' => Money::toStorage($cashCollected),
                ], $admin);
            }

            return $cancellation;
        });
    }

    public function rejectCancellationRequest(OrderCancellationRequest $request, Admin $admin, ?string $note): OrderCancellationRequest
    {
        $this->authorize($admin, 'orders.resolve_cancellation_requests');

        return DB::transaction(function () use ($request, $admin, $note) {
            $request = OrderCancellationRequest::query()->lockForUpdate()->findOrFail($request->getKey());
            if ($request->status !== OrderCancellationRequest::STATUS_PENDING) {
                throw new BusinessRuleException(__('admin.errors.request_not_pending'));
            }

            $request->forceFill([
                'status' => OrderCancellationRequest::STATUS_REJECTED,
                'resolved_by_admin_id' => $admin->id,
                'resolved_at' => now(),
                'admin_note' => $note,
            ])->save();

            AdminAudit::log('order.cancellation_request_rejected', $request->order, ['request_id' => $request->id], $admin);
            if ($request->order?->user) {
                Notify::send($request->order->user, new CustomerOrderUpdate('cancellation_rejected', $request->order));
            }

            return $request;
        });
    }

    public function approveCancellationRequest(OrderCancellationRequest $request, Admin $admin, array $data): OrderCancellation
    {
        $this->authorize($admin, 'orders.resolve_cancellation_requests');

        if ($request->fresh()->status !== OrderCancellationRequest::STATUS_PENDING) {
            throw new BusinessRuleException(__('admin.errors.request_not_pending'));
        }

        return $this->cancelByAdmin($request->order, $admin, array_merge(['reason_code' => 'customer_request'], $data), $request);
    }

    /** Scheduler: late scheduled orders stay pending and are flagged urgent (never auto-cancelled). */
    public function flagLateScheduledOrders(): int
    {
        return Order::query()
            ->where('status', OrderStatus::Pending->value)
            ->where('type', Order::TYPE_SCHEDULED)
            ->whereNull('urgent_at')
            ->where('scheduled_for', '<', now())
            // 2026-12-26: approved orders waiting for their store have their own deadline alerts.
            ->whereDoesntHave('fulfilment')
            ->update(['urgent_at' => now()]);
    }

    /* ---- Driver-side transitions (future driver API; used by tests). ---- */

    public function markPickedUp(Order $order, Driver $driver): Order
    {
        try {
            return DB::transaction(function () use ($order, $driver) {
                $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
                if ($order->driver_id !== $driver->id) {
                    throw new BusinessRuleException(__('admin.errors.not_assigned_driver'), 403);
                }
                // 2026-12-26 (phase 6): an order of a Store Application branch must be ready (or its pickup
                // authorized by an administrator); every other order is collected exactly as before.
                app(FulfilmentService::class)->assertPickupAllowed($order);

                return $this->machine->transition($order, OrderStatus::PickedUp, 'driver', $driver->id, ['picked_up_at' => now()], null, $driver->id);
            });
        } catch (BusinessRuleException $e) {
            if ($e->errorCode === 'order_not_ready') {
                app(FulfilmentService::class)->pickupRefused((int) $order->getKey());
            }
            throw $e;
        }
    }

    /**
     * 2026-12-20: the driver is at the customer's address. Idempotent: a retry on an
     * order already marked arrived by this driver returns it unchanged (no second
     * notification). Nothing financial happens here; delivery stays a separate step.
     */
    public function markArrived(Order $order, Driver $driver): Order
    {
        return DB::transaction(function () use ($order, $driver) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            if ($order->driver_id !== $driver->id) {
                throw new BusinessRuleException(__('admin.errors.not_assigned_driver'), 403);
            }
            if ($order->status === OrderStatus::DriverArrived) {
                return $order;
            }

            return $this->machine->transition($order, OrderStatus::DriverArrived, 'driver', $driver->id, ['driver_arrived_at' => now()], null, $driver->id);
        });
    }

    public function markDelivered(Order $order, Driver $driver): Order
    {
        return DB::transaction(function () use ($order, $driver) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            if ($order->driver_id !== $driver->id) {
                throw new BusinessRuleException(__('admin.errors.not_assigned_driver'), 403);
            }

            foreach (OrderPayment::query()->where('order_id', $order->id)->lockForUpdate()->get() as $payment) {
                if ($payment->method->kind === 'cash' && $payment->status === OrderPayment::STATUS_PENDING) {
                    OrderPayment::query()->whereKey($payment->id)->update([
                        'collected_amount' => (string) $payment->amount,
                        'collected_by_driver_id' => $driver->id,
                        'status' => OrderPayment::STATUS_PAID,
                        'paid_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $collected = Money::of((string) (OrderPayment::where('order_id', $order->id)->sum('collected_amount') ?: '0'));
            if (! $collected->isEqualTo((string) $order->total)) {
                throw new BusinessRuleException(__('admin.errors.payments_do_not_cover_total'));
            }

            return $this->machine->transition($order, OrderStatus::Delivered, 'driver', $driver->id, ['delivered_at' => now()], null, $driver->id);
        });
    }
}
