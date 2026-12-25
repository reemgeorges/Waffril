<?php

namespace App\Http\Controllers\Driver;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Model\Driver\DriverRestaurantPaymentClaimRequest;
use App\Http\Resources\Model\Driver\DriverRestaurantPaymentClaimResource;
use App\Http\Traits\GeneralTrait;
use App\Models\RestaurantPaymentClaim;
use App\Services\Driver\RestaurantPaymentClaimService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** WAFFRLI (driver phase 7) — late restaurant payments: state one, and read the administrators' decisions. */
class DriverRestaurantPaymentClaimController extends Controller
{
    use GeneralTrait;

    public function index(Request $request)
    {
        try {
            $request->validate(['status' => ['nullable', Rule::in(RestaurantPaymentClaim::STATUSES)]]);
            $page = RestaurantPaymentClaim::query()->where('driver_id', $request->user('driver')->id)
                ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
                ->with(['order', 'currency'])->orderByDesc('id')->paginate(min(max((int) $request->query('per_page', 20), 1), 50));

            return $this->apiResponse([
                'claims' => DriverRestaurantPaymentClaimResource::collection($page->getCollection()),
                'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
            ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function show(Request $request, string $claim)
    {
        try {
            $model = RestaurantPaymentClaim::query()->where('driver_id', $request->user('driver')->id)->whereKey($claim)->with(['order', 'currency'])->first()
                ?? throw new BusinessRuleException(__('messages.driver.restaurant_payment_claim.not_found'), 404);

            return $this->apiResponse(['claim' => DriverRestaurantPaymentClaimResource::make($model)]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    public function store(DriverRestaurantPaymentClaimRequest $request, RestaurantPaymentClaimService $claims)
    {
        try {
            $data = $request->validated();
            $result = $claims->submit($request->user('driver'), (int) $data['order_id'], $data['amount'], $data['currency'] ?? null, $data['operation_id'],
                isset($data['paid_at']) ? Carbon::parse($data['paid_at'])->utc() : null, $data['note'] ?? null);

            return $this->apiResponse([
                'message' => __('messages.driver.restaurant_payment_claim.submitted'),
                'replayed' => $result['replayed'],
                'claim' => DriverRestaurantPaymentClaimResource::make($result['claim']->load(['order', 'currency'])),
            ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }
}
