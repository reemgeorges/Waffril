<?php

namespace App\Http\Controllers\Driver;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Model\Driver\DriverCashCollectionResource;
use App\Http\Resources\Model\Driver\DriverSettlementResource;
use App\Http\Traits\GeneralTrait;
use App\Models\DriverCashSettlement;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\DriverSettlementRequestService;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;

/**
 * WAFFRLI driver API (2026-11-02) — cash views of the authenticated driver.
 * Recording cash happens only in the delivery workflow; receiving it is an
 * admin action in Filament. A driver may ask for a settlement (2027-01-01).
 */
class DriverCashController extends Controller
{
    use GeneralTrait;

    protected function cashCollections(int $driverId)
    {
        return OrderPayment::query()->where('collected_by_driver_id', $driverId)
            ->where('collected_amount', '>', 0)
            ->whereHas('method', fn ($query) => $query->where('kind', 'cash'));
    }

    /** Per currency: cash to collect on active deliveries and collected cash not yet settled. */
    public function summary(Request $request)
    {
        try {
            $driver = $request->user('driver');
            $rows = [];

            foreach (Order::query()->where('driver_id', $driver->id)->whereIn('status', OrderStatus::onTheRoad())->with('currency')->get() as $order) {
                $code = $order->currency->code;
                $rows[$code] ??= ['currency' => $code, 'to_collect_on_active_deliveries' => BigDecimal::zero(), 'collected_unsettled' => BigDecimal::zero(), 'collected_in_open_or_disputed_settlements' => BigDecimal::zero()];
                $rows[$code]['to_collect_on_active_deliveries'] = $rows[$code]['to_collect_on_active_deliveries']->plus(DriverDeliveryService::cashDue($order));
            }

            foreach ($this->cashCollections($driver->id)->whereNull('driver_cash_settlement_id')->with('currency')->get() as $payment) {
                $code = $payment->currency->code;
                $rows[$code] ??= ['currency' => $code, 'to_collect_on_active_deliveries' => BigDecimal::zero(), 'collected_unsettled' => BigDecimal::zero(), 'collected_in_open_or_disputed_settlements' => BigDecimal::zero()];
                $amount = BigDecimal::of((string) $payment->collected_amount);
                $rows[$code]['collected_unsettled'] = $rows[$code]['collected_unsettled']->plus($amount);
            }

            // Count each prepared settlement once, net of receipts and write-offs.
            foreach (DriverCashSettlement::query()->where('driver_id', $driver->id)
                ->with('currency')->get() as $settlement) {
                $code = $settlement->currency->code;
                $rows[$code] ??= ['currency' => $code, 'to_collect_on_active_deliveries' => BigDecimal::zero(), 'collected_unsettled' => BigDecimal::zero(), 'collected_in_open_or_disputed_settlements' => BigDecimal::zero()];
                if ($settlement->status !== DriverCashSettlement::STATUS_SETTLED) {
                    $rows[$code]['collected_in_open_or_disputed_settlements'] = $rows[$code]['collected_in_open_or_disputed_settlements']->plus($settlement->remaining_amount);
                }
            }
            foreach ($rows as &$row) {
                $row['remaining_balance'] = $row['collected_unsettled']->plus($row['collected_in_open_or_disputed_settlements']);
            }
            unset($row);

            // Per currency, never summed across currencies; SYP in its displayed denomination (new).
            $rows = array_values(array_map(fn ($row) => array_map(fn ($v) => $v instanceof BigDecimal ? Denomination::presentString(Money::toStorage($v), $row['currency']) : $v, $row), $rows));

            return $this->apiResponse(['currencies' => $rows]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function collections(Request $request)
    {
        try {
            $perPage = min(max((int) $request->query('per_page', 20), 1), 50);
            $page = $this->cashCollections($request->user('driver')->id)
                ->with(['order', 'currency', 'settlement'])->orderByDesc('paid_at')->orderByDesc('id')->paginate($perPage);

            return $this->apiResponse([
                'collections' => DriverCashCollectionResource::collection($page->getCollection()),
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * 2027-01-01: the driver asks for a settlement. `outcome` is authoritative: completed_automatically
     * (nobody owes anything), already_settled, or pending_review (an administrator continues).
     */
    public function requestSettlement(Request $request, DriverSettlementRequestService $service)
    {
        try {
            $result = $service->request($request->user('driver'));

            return $this->apiResponse([
                'message' => __('messages.driver.settlement.'.$result['outcome']),
                'outcome' => $result['outcome'],
                'settlements' => DriverSettlementResource::collection($result['settlements']),
                'unresolved' => collect($result['unresolved'])->map(fn (int $count, string $code) => [
                    'code' => $code, 'label' => __('messages.driver.settlement.unresolved.'.$code), 'count' => $count,
                ])->values(),
            ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function settlements(Request $request)
    {
        try {
            $perPage = min(max((int) $request->query('per_page', 20), 1), 50);
            $page = DriverCashSettlement::query()->where('driver_id', $request->user('driver')->id)
                ->with('currency')->orderByDesc('business_date')->orderByDesc('id')->paginate($perPage);

            return $this->apiResponse([
                'settlements' => DriverSettlementResource::collection($page->getCollection()),
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}
