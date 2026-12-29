<?php

namespace App\Services\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Currency;
use App\Models\Driver;
use App\Models\DriverCashSettlement;
use App\Models\DriverTrip;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderRestaurantPayment;
use App\Models\RestaurantPaymentCheck;
use App\Models\RestaurantPaymentClaim;
use App\Services\Audit\AdminAudit;
use App\Services\Currency\CurrencyPolicy;
use App\Services\Notifications\AdminAlerts;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Money;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2027-01-01) — the driver asks for their cash to be settled.
 *
 * Every open day, in every currency, is brought up to date by the existing
 * settlement service. When each of them is exactly zero and nothing else is
 * unresolved, they are closed at once: no administrator, no receipt, no
 * payment. Otherwise they stay open in the administrators' queue and the
 * existing steps apply (receipt, reimbursement, write-off, review).
 *
 * Days are never offset against each other: +10 yesterday and −10 today is
 * not a settled balance.
 */
class DriverSettlementRequestService
{
    public const AUTO = 'completed_automatically';

    public const ALREADY = 'already_settled';

    public const PENDING = 'pending_review';

    public function __construct(protected DriverCashSettlementService $settlements) {}

    /** @return array{outcome: string, settlements: Collection<int, DriverCashSettlement>, unresolved: array<string, int>} */
    public function request(Driver $driver): array
    {
        return DB::transaction(function () use ($driver) {
            // Same lock order as an order step (order, then driver): cash, restaurant payments and
            // assignments of this driver wait for this decision, or this decision sees them.
            Order::query()->where('driver_id', $driver->id)->whereIn('status', OrderStatus::onTheRoad())->orderBy('id')->lockForUpdate()->get(['id']);
            Driver::query()->whereKey($driver->id)->lockForUpdate()->firstOrFail();

            $days = $this->openDays((int) $driver->id);
            $today = now(PlatformSettings::timezone())->toDateString();
            if ($days === []) {
                $latest = DriverCashSettlement::query()->where('driver_id', $driver->id)->whereDate('business_date', $today)->lockForUpdate()->get();
                if ($latest->isEmpty()) {
                    $days = [[(int) CurrencyPolicy::displayCurrency(null)->id, $today]];
                } elseif (($unresolved = $this->unresolved((int) $driver->id)) === []) {
                    // Nothing happened since: the same answer, no new entry.
                    $auto = $latest->every(fn (DriverCashSettlement $s) => $s->completion === DriverCashSettlement::COMPLETION_ZERO_AUTO);

                    return ['outcome' => $auto ? self::AUTO : self::ALREADY, 'settlements' => $latest->load('currency'), 'unresolved' => []];
                } else {
                    return ['outcome' => self::PENDING, 'settlements' => $latest->load('currency'), 'unresolved' => $unresolved];
                }
            }

            $rows = collect($days)->map(fn (array $day) => $this->settlements->refreshDay($driver, Currency::query()->findOrFail($day[0]), $day[1])[0]);
            $unresolved = $this->unresolved((int) $driver->id);
            $balanced = $rows->every(fn (DriverCashSettlement $s) => $s->isBalanced() && $s->status !== DriverCashSettlement::STATUS_DISPUTED);
            $auto = $balanced && $unresolved === [];

            foreach ($rows as $row) {
                $again = $row->requested_at !== null;
                $row->requested_at = now();
                if ($auto && $row->status === DriverCashSettlement::STATUS_SETTLED) {
                    $row->save(); // closed before; what was added since cancels out
                } elseif ($auto) {
                    $this->close($row, DriverCashSettlement::COMPLETION_ZERO_AUTO, null);
                    AdminAudit::log('settlement.auto_completed', $row, ['reason' => 'zero_balance', 'expected' => (string) $row->expected_amount, 'restaurant_paid' => (string) $row->restaurant_paid_amount, 'driver_id' => $driver->id]);
                } else {
                    $row->save();
                    if (! $again) {
                        AdminAudit::log('settlement.requested', $row, ['driver_id' => $driver->id, 'unresolved' => array_keys($unresolved)]);
                    }
                }
            }
            if (! $auto) {
                AdminAlerts::send('driver.settlement_requested', null, (string) $driver->name, [], 'settlement:'.$driver->id.':'.$today);
            }

            return ['outcome' => $auto ? self::AUTO : self::PENDING, 'settlements' => $rows->map->refresh()->each->load('currency')->values(), 'unresolved' => $unresolved];
        }, 3);
    }

    /**
     * An administrator closes a day without money to hand over, after checking what kept it from closing
     * by itself. Never for a day with an amount due in either direction.
     */
    public function closeReviewed(DriverCashSettlement $settlement, Admin $admin, string $note): DriverCashSettlement
    {
        if (! AdminPermissions::allows($admin, 'settlements.manage')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
        $note = trim($note);
        if ($note === '') {
            throw new BusinessRuleException(__('settlement_receipts.note_required'), 422);
        }

        return DB::transaction(function () use ($settlement, $admin, $note) {
            $row = DriverCashSettlement::query()->lockForUpdate()->findOrFail($settlement->getKey());
            if ($row->status === DriverCashSettlement::STATUS_SETTLED) {
                throw new BusinessRuleException(__('admin.errors.settlement_closed'), 409);
            }
            if (! $row->isBalanced()) {
                throw new BusinessRuleException(__('settlement_receipts.balance_changed'), 409);
            }
            $row->note = mb_substr($note, 0, 500);
            $this->close($row, DriverCashSettlement::COMPLETION_ZERO_REVIEWED, $admin);
            AdminAudit::log('settlement.zero_closed', $row, ['note' => $row->note], $admin);

            return $row->refresh();
        }, 3);
    }

    private function close(DriverCashSettlement $row, string $completion, ?Admin $admin): void
    {
        $row->forceFill(['status' => DriverCashSettlement::STATUS_SETTLED, 'completion' => $completion, 'settled_at' => now(), 'settled_by_admin_id' => $admin?->id])->save();
    }

    /** Currency and business day of everything not settled yet. @return list<array{0: int, 1: string}> */
    private function openDays(int $driverId): array
    {
        $zone = PlatformSettings::timezone();
        $day = fn (mixed $at) => Carbon::parse($at)->setTimezone($zone)->toDateString();
        $payments = OrderPayment::query()->where('collected_by_driver_id', $driverId)->whereNull('driver_cash_settlement_id')->where('collected_amount', '>', 0)
            ->whereHas('method', fn ($q) => $q->where('kind', 'cash'))->lockForUpdate()->get(['id', 'currency_id', 'paid_at'])->map(fn ($p) => [(int) $p->currency_id, $day($p->paid_at)]);
        $restaurants = OrderRestaurantPayment::query()->where('driver_id', $driverId)->whereNull('driver_cash_settlement_id')
            ->lockForUpdate()->get(['id', 'currency_id', 'confirmed_at'])->map(fn ($p) => [(int) $p->currency_id, $day($p->confirmed_at)]);
        $open = DriverCashSettlement::query()->where('driver_id', $driverId)->where('status', '!=', DriverCashSettlement::STATUS_SETTLED)
            ->lockForUpdate()->get()->map(fn ($s) => [(int) $s->currency_id, $s->business_date->toDateString()]);

        return $payments->concat($restaurants)->concat($open)->unique(fn ($d) => $d[0].'|'.$d[1])->sortBy(fn ($d) => $d[1].'|'.$d[0])->values()->all();
    }

    /**
     * What still ties the driver and the platform besides the cash days: code => how many.
     *
     * @return array<string, int>
     */
    public function unresolved(int $driverId): array
    {
        $active = Order::query()->where('driver_id', $driverId)->whereIn('status', OrderStatus::onTheRoad())->with('payments.method')->get();
        $restaurantOwed = fn ($q) => $q->where('restaurant_payable_amount', '>', 0)->whereDoesntHave('restaurantPayment');
        // An administrator who settled a day has already looked at the deliveries before it.
        $reviewedAt = DriverCashSettlement::query()->where('driver_id', $driverId)->where('status', DriverCashSettlement::STATUS_SETTLED)->max('settled_at');

        return array_filter([
            'cash_to_collect' => $active->filter(fn (Order $order) => $order->payments->contains(fn (OrderPayment $p) => $p->isCash() && $p->status === OrderPayment::STATUS_PENDING && Money::of((string) $p->amount)->isPositive()))->count(),
            'restaurant_payment_pending' => Order::query()->where('driver_id', $driverId)->tap($restaurantOwed)
                ->where(fn ($q) => $q->whereIn('status', OrderStatus::onTheRoad())
                    ->orWhere(fn ($d) => $d->where('status', OrderStatus::Delivered->value)->when($reviewedAt, fn ($w) => $w->where('delivered_at', '>', $reviewedAt))))->count(),
            'restaurant_payment_hold' => RestaurantPaymentCheck::query()->where('driver_id', $driverId)->where('status', RestaurantPaymentCheck::STATUS_OPEN)->count()
                + RestaurantPaymentClaim::query()->where('driver_id', $driverId)->where('status', RestaurantPaymentClaim::STATUS_PENDING)->count(),
            'trip_earnings_unsettled' => DriverTrip::query()->where('driver_id', $driverId)->where('status', DriverTrip::STATUS_COMPLETED)
                ->whereIn('settlement_status', [DriverTrip::SETTLEMENT_PENDING, DriverTrip::SETTLEMENT_APPROVED])->where('total_amount', '>', 0)->count(),
        ]);
    }
}
