<?php

namespace App\Services\Driver;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Currency;
use App\Models\Driver;
use App\Models\DriverCashSettlement;
use App\Models\DriverCashSettlementReceipt;
use App\Models\OrderPayment;
use App\Models\OrderRestaurantPayment;
use App\Services\Audit\AdminAudit;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Money;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** All writes to the reconciliation and its append-only receipt ledger. */
class DriverCashSettlementService
{
    public function prepare(Driver $driver, Currency $currency, string $businessDate, Admin $admin): DriverCashSettlement
    {
        $this->authorize($admin);

        $businessDate = Carbon::parse($businessDate, PlatformSettings::timezone())->toDateString();

        return DB::transaction(function () use ($driver, $currency, $businessDate, $admin) {
            [$settlement, $added, $wasSettled] = $this->refreshDay($driver, $currency, $businessDate);
            // Refresh a closed day only when genuinely new collections arrived.
            if ($wasSettled && $added === 0) {
                throw new BusinessRuleException(__('admin.errors.settlement_closed'));
            }
            AdminAudit::log('settlement.prepared', $settlement, ['expected' => $settlement->expected_amount, 'restaurant_paid' => $settlement->restaurant_paid_amount], $admin);

            return $settlement;
        }, 3);
    }

    /**
     * Attaches the day's customer cash and restaurant payments and recomputes its totals; a closed day with
     * a new amount due opens again. Shared by the administrator's "prepare" and the driver's request.
     *
     * @return array{0: DriverCashSettlement, 1: int, 2: bool} the day, what was newly attached, whether it was settled before
     */
    public function refreshDay(Driver $driver, Currency $currency, string $businessDate): array
    {
        return DB::transaction(function () use ($driver, $currency, $businessDate) {
            // Serialize prepare calls even before a settlement row exists.
            Driver::withTrashed()->whereKey($driver->id)->lockForUpdate()->firstOrFail();

            // SQLite may store the Eloquent date cast with midnight appended;
            // MySQL stores a DATE. Match the calendar date on both engines.
            $settlement = DriverCashSettlement::query()
                ->where('driver_id', $driver->id)
                ->where('currency_id', $currency->id)
                ->whereDate('business_date', $businessDate)
                ->lockForUpdate()->first();

            if ($settlement === null) {
                $settlement = DriverCashSettlement::create([
                    'driver_id' => $driver->id,
                    'currency_id' => $currency->id,
                    'business_date' => $businessDate,
                    'status' => DriverCashSettlement::STATUS_OPEN,
                    'expected_amount' => 0,
                ]);
            }

            $localStart = Carbon::parse($businessDate, PlatformSettings::timezone())->startOfDay();
            $start = $localStart->copy()->utc();
            $end = $localStart->copy()->addDay()->utc();
            $added = OrderPayment::query()
                ->where('collected_by_driver_id', $driver->id)
                ->where('currency_id', $currency->id)
                ->whereNull('driver_cash_settlement_id')
                ->where('collected_amount', '>', 0)
                ->whereHas('method', fn ($q) => $q->where('kind', 'cash'))
                ->where('paid_at', '>=', $start)->where('paid_at', '<', $end)
                ->update(['driver_cash_settlement_id' => $settlement->id, 'updated_at' => now()]);
            // 2026-12-23: restaurant payments the driver made that day, kept apart from customer cash.
            $added += OrderRestaurantPayment::query()
                ->where('driver_id', $driver->id)->where('currency_id', $currency->id)
                ->whereNull('driver_cash_settlement_id')
                ->where('confirmed_at', '>=', $start)->where('confirmed_at', '<', $end)
                ->update(['driver_cash_settlement_id' => $settlement->id, 'updated_at' => now()]);

            $wasSettled = $settlement->status === DriverCashSettlement::STATUS_SETTLED;
            if ($wasSettled && $added === 0) {
                return [$settlement, 0, true];
            }
            $total = Money::of('0');
            foreach ($settlement->payments()->lockForUpdate()->get(['collected_amount']) as $payment) {
                $total = $total->plus((string) $payment->collected_amount);
            }
            $expected = Money::toStorage($total);
            $settlement->expected_amount = $expected;
            $restaurantPaid = Money::of('0');
            foreach ($settlement->restaurantPayments()->lockForUpdate()->get(['amount']) as $payment) {
                $restaurantPaid = $restaurantPaid->plus((string) $payment->amount);
            }
            $settlement->restaurant_paid_amount = Money::toStorage($restaurantPaid);
            if (Money::of($settlement->remaining_amount)->isPositive() || Money::of($settlement->reimbursement_due_amount)->isPositive()) {
                $settlement->status = DriverCashSettlement::STATUS_OPEN;
                $settlement->settled_by_admin_id = null;
                $settlement->settled_at = null;
                $settlement->completion = null;
            }
            $settlement->save();

            return [$settlement->refresh(), $added, $wasSettled];
        }, 3);
    }

    /** Compatibility entry for existing internal callers; UI supplies a persistent operation UUID. */
    public function settle(DriverCashSettlement $settlement, string $received, ?string $note, Admin $admin, string $operationId): DriverCashSettlement
    {
        return $this->recordPayment($settlement, $received, $note, $admin, $operationId);
    }

    /** Each receipt is a NEW payment, never a replacement of the cumulative total. */
    public function recordPayment(DriverCashSettlement $settlement, string $received, ?string $note, Admin $admin, string $operationId): DriverCashSettlement
    {
        $this->authorize($admin);
        $value = $this->positiveAmount($received);

        return $this->record($settlement, DriverCashSettlementReceipt::KIND_PAYMENT, $value, $note, $admin, $operationId);
    }

    /**
     * 2026-12-23: the platform paid the driver back for restaurant payments
     * beyond the customer cash of the day (never a trip earning).
     */
    public function recordReimbursement(DriverCashSettlement $settlement, string $amount, ?string $note, Admin $admin, string $operationId): DriverCashSettlement
    {
        $this->authorize($admin);

        return $this->record($settlement, DriverCashSettlementReceipt::KIND_REIMBURSEMENT, $this->positiveAmount($amount), $note, $admin, $operationId);
    }

    /** Explicitly waive the shown remaining balance; no cash is invented. */
    public function writeOff(DriverCashSettlement $settlement, string $remaining, string $note, Admin $admin, string $operationId): DriverCashSettlement
    {
        $this->authorize($admin);
        $note = trim($note);
        if ($note === '') {
            throw new BusinessRuleException(__('settlement_receipts.note_required'), 422);
        }

        return $this->record($settlement, DriverCashSettlementReceipt::KIND_WRITE_OFF, $this->positiveAmount($remaining), $note, $admin, $operationId);
    }

    /** Older internal callers may still resolve a disputed day, now explicitly as a write-off. */
    public function resolveDispute(DriverCashSettlement $settlement, string $note, Admin $admin): DriverCashSettlement
    {
        if ($settlement->status !== DriverCashSettlement::STATUS_DISPUTED) {
            throw new BusinessRuleException(__('admin.errors.settlement_not_disputed'));
        }

        return $this->writeOff($settlement, $settlement->remaining_amount, $note, $admin, (string) Str::uuid());
    }

    private function record(DriverCashSettlement $settlement, string $kind, string $amount, ?string $note, Admin $admin, string $operationId): DriverCashSettlement
    {
        $operationId = strtolower(trim($operationId));
        $note = filled($note) ? trim($note) : null;
        if (! Str::isUuid($operationId) || ($note !== null && mb_strlen($note) > 500)) {
            throw new BusinessRuleException(__('settlement_receipts.invalid_submission'), 422);
        }

        return DB::transaction(function () use ($settlement, $kind, $amount, $note, $admin, $operationId) {
            $settlement = DriverCashSettlement::query()->lockForUpdate()->findOrFail($settlement->getKey());
            $existing = $settlement->receipts()->where('operation_id', $operationId)->lockForUpdate()->first();
            if ($existing) {
                if ($existing->kind !== $kind || ! Money::of((string) $existing->amount)->isEqualTo($amount)
                    || (int) $existing->admin_id !== (int) $admin->id || $existing->note !== $note) {
                    throw new BusinessRuleException(__('settlement_receipts.conflicting_submission'), 409);
                }

                return $settlement; // Same operation, including retry after closure.
            }
            if (! in_array($settlement->status, [DriverCashSettlement::STATUS_OPEN, DriverCashSettlement::STATUS_DISPUTED], true)) {
                throw new BusinessRuleException(__('admin.errors.settlement_closed'), 409);
            }
            $remaining = Money::of($kind === DriverCashSettlementReceipt::KIND_REIMBURSEMENT
                ? $settlement->reimbursement_due_amount : $settlement->remaining_amount);
            if (Money::of($amount)->isGreaterThan($remaining)) {
                throw new BusinessRuleException(__('settlement_receipts.overpayment'), 422);
            }
            if ($kind === DriverCashSettlementReceipt::KIND_WRITE_OFF && ! $remaining->isEqualTo($amount)) {
                throw new BusinessRuleException(__('settlement_receipts.balance_changed'), 409);
            }

            $receipt = $settlement->receipts()->create([
                'admin_id' => $admin->id, 'operation_id' => $operationId,
                'kind' => $kind, 'amount' => $amount, 'note' => $note,
            ]);
            $field = match ($kind) {
                DriverCashSettlementReceipt::KIND_PAYMENT => 'received_amount',
                DriverCashSettlementReceipt::KIND_REIMBURSEMENT => 'reimbursed_amount',
                default => 'written_off_amount',
            };
            $settlement->{$field} = Money::toStorage(Money::of((string) ($settlement->{$field} ?? '0'))->plus($amount));
            $closed = Money::of($settlement->remaining_amount)->isZero() && Money::of($settlement->reimbursement_due_amount)->isZero();
            $settlement->status = $closed ? DriverCashSettlement::STATUS_SETTLED : DriverCashSettlement::STATUS_OPEN;
            $settlement->settled_by_admin_id = $closed ? $admin->id : null;
            $settlement->settled_at = $closed ? now() : null;
            $settlement->note = $note ?? $settlement->note;
            $settlement->save();

            $action = match ($kind) {
                DriverCashSettlementReceipt::KIND_PAYMENT => 'settlement.recorded',
                DriverCashSettlementReceipt::KIND_REIMBURSEMENT => 'settlement.reimbursed',
                default => 'settlement.written_off',
            };
            AdminAudit::log($action, $settlement, [
                'receipt_id' => $receipt->id, 'amount' => $amount,
                'remaining_amount' => $settlement->remaining_amount, 'status' => $settlement->status, 'note' => $note,
            ], $admin);

            return $settlement->refresh();
        }, 3);
    }

    private function positiveAmount(string $value): string
    {
        if (! preg_match('/^\d{1,14}(?:\.\d{1,4})?$/D', $value) || ! Money::of($value)->isPositive()) {
            throw new BusinessRuleException(__('settlement_receipts.positive_amount'), 422);
        }

        return Money::toStorage($value);
    }

    protected function authorize(Admin $admin): void
    {
        if (! AdminPermissions::allows($admin, 'settlements.manage')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
    }
}
