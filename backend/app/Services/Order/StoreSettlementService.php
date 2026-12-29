<?php

namespace App\Services\Order;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Store;
use App\Models\StoreSettlement;
use App\Models\StoreSettlementEntry;
use App\Services\Audit\AdminAudit;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2027-01-02) — the account between the platform and a restaurant
 * for self-pickup orders. In a delivery the driver pays the restaurant and
 * collects from the customer; here nobody does, so at the handover one entry
 * records what is still owed:
 *
 *   amount = restaurant payable (checkout snapshot) − cash the restaurant took
 *
 * All cash: the restaurant keeps its share and owes the rest (negative).
 * All wallet: the platform owes the whole payable (positive). Mixed: the
 * difference. The amounts come from the order's own snapshot; no price,
 * discount or commission is computed here. Later refunds are credited to the
 * customer's wallet by the platform and, as with deliveries, do not change
 * the restaurant's share; an agreed correction is an explicit adjustment.
 */
class StoreSettlementService
{
    /** Runs in the handover transaction, with the order locked. One entry per order. */
    public function recordPickupSale(Order $order): StoreSettlementEntry
    {
        $payable = Money::of((string) ($order->restaurant_payable_amount ?? $order->subtotal));
        $cash = Money::of((string) (OrderPayment::query()->where('order_id', $order->id)->whereNotNull('collected_by_branch_id')->sum('collected_amount') ?: '0'));

        return StoreSettlementEntry::query()->create([
            'store_id' => $order->branch->store_id, 'branch_id' => $order->branch_id, 'order_id' => $order->id, 'currency_id' => $order->currency_id,
            'type' => StoreSettlementEntry::TYPE_PICKUP_SALE,
            'restaurant_payable' => Money::toStorage($payable), 'customer_cash' => Money::toStorage($cash), 'amount' => Money::toStorage($payable->minus($cash)),
            'idempotency_key' => 'pickup:'.$order->id,
        ]);
    }

    /** Signed open balance: positive = the platform owes the restaurant. */
    public function balance(int $storeId, int $currencyId): BigDecimal
    {
        return Money::of((string) (StoreSettlementEntry::query()->where('store_id', $storeId)->where('currency_id', $currencyId)->whereNull('store_settlement_id')->sum('amount') ?: '0'));
    }

    /** An agreed correction (e.g. food prepared for a customer who never came). Audited; never edits an entry. */
    public function adjust(Store $store, int $currencyId, string $amount, string $note, Admin $admin, string $idempotencyKey, ?Order $order = null): StoreSettlementEntry
    {
        $this->authorize($admin);
        $value = Money::of($amount);
        $note = trim($note);
        if ($value->isZero() || $value->getScale() > Money::STORAGE_SCALE) {
            throw new BusinessRuleException(__('admin.errors.amount_must_not_be_zero'), 422);
        }
        if (mb_strlen($note) < 5) {
            throw new BusinessRuleException(__('fulfilment.errors.reason_required'), 422, errorCode: 'reason_required');
        }

        return DB::transaction(function () use ($store, $currencyId, $value, $note, $admin, $idempotencyKey, $order) {
            Store::withTrashed()->lockForUpdate()->findOrFail($store->id);
            $existing = StoreSettlementEntry::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $existing;
            }
            $entry = StoreSettlementEntry::query()->create([
                'store_id' => $store->id, 'branch_id' => $order?->branch_id, 'order_id' => $order?->id, 'currency_id' => $currencyId,
                'type' => StoreSettlementEntry::TYPE_ADJUSTMENT, 'amount' => Money::toStorage($value), 'note' => mb_substr($note, 0, 500),
                'idempotency_key' => $idempotencyKey, 'created_by_admin_id' => $admin->id,
            ]);
            AdminAudit::log('store_settlement.adjusted', $store, ['entry_id' => $entry->id, 'amount' => (string) $entry->amount, 'note' => $note], $admin);

            return $entry;
        });
    }

    /**
     * Closes every open entry of the store in one currency, after the money
     * changed hands. `$expected` is the balance the administrator saw: an
     * order handed over in the meantime refuses the settlement.
     */
    public function settle(Store $store, int $currencyId, string $expected, Admin $admin, string $idempotencyKey, ?string $reference = null, ?string $note = null): StoreSettlement
    {
        $this->authorize($admin);

        return DB::transaction(function () use ($store, $currencyId, $expected, $admin, $idempotencyKey, $reference, $note) {
            Store::withTrashed()->lockForUpdate()->findOrFail($store->id);
            $existing = StoreSettlement::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $existing;
            }
            $entries = StoreSettlementEntry::query()->where('store_id', $store->id)->where('currency_id', $currencyId)->whereNull('store_settlement_id')->lockForUpdate()->get();
            if ($entries->isEmpty()) {
                throw new BusinessRuleException(__('admin.store_settlements.nothing_open'), 409, errorCode: 'nothing_to_settle');
            }
            $total = $entries->reduce(fn (BigDecimal $sum, StoreSettlementEntry $e) => $sum->plus((string) $e->amount), Money::of(0));
            if (! $total->isEqualTo($expected)) {
                throw new BusinessRuleException(__('admin.store_settlements.balance_changed'), 409, errorCode: 'balance_changed');
            }
            $settlement = StoreSettlement::query()->create([
                'store_id' => $store->id, 'currency_id' => $currencyId, 'entries_count' => $entries->count(), 'amount' => Money::toStorage($total),
                'reference' => $reference ?: null, 'note' => $note ?: null, 'idempotency_key' => $idempotencyKey, 'settled_by_admin_id' => $admin->id, 'settled_at' => now(),
            ]);
            StoreSettlementEntry::query()->whereKey($entries->modelKeys())->update(['store_settlement_id' => $settlement->id, 'updated_at' => now()]);
            AdminAudit::log('store_settlement.settled', $store, ['settlement_id' => $settlement->id, 'amount' => (string) $settlement->amount, 'entries' => $entries->count(), 'reference' => $reference], $admin);

            return $settlement;
        });
    }

    private function authorize(Admin $admin): void
    {
        if (! AdminPermissions::allows($admin, 'settlements.manage')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403, errorCode: 'permission_denied');
        }
    }
}
