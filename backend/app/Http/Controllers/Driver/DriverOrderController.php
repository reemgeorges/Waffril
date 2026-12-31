<?php

namespace App\Http\Controllers\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Model\Driver\DriverDeliverRequest;
use App\Http\Requests\Model\Driver\DriverProblemRequest;
use App\Http\Resources\Model\Driver\DriverOrderResource;
use App\Http\Traits\GeneralTrait;
use App\Models\Order;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\RestaurantPaymentService;
use App\Services\Fulfilment\FulfilmentService;
use App\Support\Money\Denomination;
use Illuminate\Http\Request;

/**
 * WAFFRLI driver API (2026-11-02) — the driver's own orders and delivery
 * actions. Every lookup is scoped to `driver_id = authenticated driver`;
 * other drivers' orders answer 404.
 */
class DriverOrderController extends Controller
{
    use GeneralTrait;

    protected const WITH = ['branch.storeOfRecord', 'city', 'deliveryArea', 'user', 'currency', 'items.options', 'items.product', 'items.package', 'payments.method', 'restaurantPayment', 'restaurantPaymentClaims', 'restaurantPaymentChecks', 'driverAssignments', 'fulfilment'];

    public function __construct(protected DriverDeliveryService $deliveries) {}

    public function active(Request $request)
    {
        try {
            $orders = Order::query()->where('driver_id', $request->user('driver')->id)
                ->whereIn('status', OrderStatus::onTheRoad())
                ->with(self::WITH)->orderBy('assigned_at')->get();

            return $this->apiResponse(['orders' => DriverOrderResource::collection($orders)]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function history(Request $request)
    {
        try {
            $perPage = min(max((int) $request->query('per_page', 20), 1), 50);
            $page = Order::query()->where('driver_id', $request->user('driver')->id)
                ->whereIn('status', [OrderStatus::Delivered->value, OrderStatus::Cancelled->value])
                ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
                ->with(self::WITH)->orderByDesc('updated_at')->orderByDesc('id')
                ->paginate($perPage);

            return $this->apiResponse([
                'orders' => DriverOrderResource::collection($page->getCollection()),
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function show(Request $request, string $order)
    {
        try {
            $model = $this->deliveries->ownOrder($request->user('driver'), $order)->load(self::WITH);

            return $this->apiResponse(['order' => DriverOrderResource::make($model)]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function pickup(Request $request, string $order)
    {
        try {
            $model = $this->deliveries->pickUp($request->user('driver'), $order)->load(self::WITH);

            return $this->apiResponse(['message' => __('messages.driver.picked_up'), 'order' => DriverOrderResource::make($model)]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * 2026-12-23: confirm the restaurant was paid the order's restaurant
     * payable (idempotent). amount in the DISPLAYED denomination of the
     * order currency, converted to stored units exactly once, here.
     */
    public function restaurantPayment(Request $request, string $order)
    {
        try {
            $data = $request->validate([
                'amount' => ['required', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
                'currency' => ['nullable', 'string', 'size:3'],
                'operation_id' => ['nullable', 'uuid'],
            ]);
            $driver = $request->user('driver');
            $currency = $this->deliveries->ownOrder($driver, $order)->currency;
            $stored = Denomination::toStored((string) $data['amount'], $currency);
            if ($stored === null) {
                throw new BusinessRuleException(__('validation.decimal', ['attribute' => 'amount', 'decimal' => Denomination::decimals($currency)]), 422);
            }
            $result = app(RestaurantPaymentService::class)->confirm($driver, $order, (string) $stored, $data['currency'] ?? null, $data['operation_id'] ?? null);
            $model = $this->deliveries->ownOrder($driver, $order)->load(self::WITH);

            return $this->apiResponse([
                'message' => __('messages.driver.restaurant_payment.confirmed'),
                'replayed' => $result['replayed'],
                'order' => DriverOrderResource::make($model),
            ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * 2026-12-26 (phase 6): the driver reached the STORE (idempotent; not the
     * customer-side `arrived`). Operational only: the order status, the
     * customer and the driver's pay do not change.
     */
    public function arrivedAtStore(Request $request, string $order)
    {
        try {
            $driver = $request->user('driver');
            app(FulfilmentService::class)->arriveAtStore($driver, $this->deliveries->ownOrder($driver, $order));
            $model = $this->deliveries->ownOrder($driver, $order)->load(self::WITH);

            return $this->apiResponse(['message' => __('fulfilment.messages.arrived_at_store'), 'order' => DriverOrderResource::make($model)]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function arrived(Request $request, string $order)
    {
        try {
            $model = $this->deliveries->arrive($request->user('driver'), $order)->load(self::WITH);

            return $this->apiResponse(['message' => __('messages.driver.arrived'), 'order' => DriverOrderResource::make($model)]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function deliver(DriverDeliverRequest $request, string $order)
    {
        try {
            $driver = $request->user('driver');
            // cash_collected is typed in the DISPLAYED denomination (new SYP, up
            // to 2 decimals) of the ORDER's frozen currency; the service compares
            // stored units (old SYP). Converted exactly once, here.
            $cash = null;
            if ($request->filled('cash_collected')) {
                $currency = $this->deliveries->ownOrder($driver, $order)->currency;
                $cash = Denomination::toStored((string) $request->input('cash_collected'), $currency);
                if ($cash === null) {
                    throw new BusinessRuleException(__('validation.decimal', ['attribute' => 'cash_collected', 'decimal' => Denomination::decimals($currency)]), 422);
                }
            }
            $model = $this->deliveries->deliver(
                $driver, $order,
                $cash !== null ? (string) $cash : null,
                $request->input('currency'),
                $request->file('photo'),
            )->load(self::WITH);

            return $this->apiResponse(['message' => __('messages.driver.delivered'), 'order' => DriverOrderResource::make($model)]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function reportProblem(DriverProblemRequest $request, string $order)
    {
        try {
            $result = $this->deliveries->reportProblem($request->user('driver'), $order, $request->input('type'), $request->input('note'));

            return $this->apiResponse(['message' => __('messages.driver.problem_reported')] + $result);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}
