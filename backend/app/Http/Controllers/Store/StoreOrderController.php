<?php

namespace App\Http\Controllers\Store;

use App\Http\Requests\Model\StoreApp\StoreConfirmRequest;
use App\Http\Requests\Model\StoreApp\StoreEstimateRequest;
use App\Http\Requests\Model\StoreApp\StoreHandoverRequest;
use App\Http\Requests\Model\StoreApp\StoreIssueRequest;
use App\Http\Requests\Model\StoreApp\StoreOrderListRequest;
use App\Http\Requests\Model\StoreApp\StorePackedRequest;
use App\Http\Requests\Model\StoreApp\StoreReadyRequest;
use App\Http\Resources\Model\StoreApp\StoreBranchResource;
use App\Models\Order;
use App\Services\Fulfilment\FulfilmentPresenter;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\StoreApp\StoreAppAccess;
use App\Services\StoreApp\StoreOrderQuery;
use App\Support\Fulfilment\FulfilmentPolicy;
use App\Support\Settings\PlatformSettings;
use Illuminate\Http\Request;

/**
 * WAFFRLI Store Application (2026-12-26, phase 6) — dashboard and orders.
 * All rules live in FulfilmentService; this controller only translates.
 * Every action accepts an optional `operation_id`: repeating a request with
 * the same id returns the current order without a second effect.
 */
class StoreOrderController extends StoreController
{
    public function __construct(protected StoreOrderQuery $orders, protected FulfilmentService $fulfilment) {}

    public function dashboard(Request $request, StoreAppAccess $access)
    {
        return $this->respond(function () use ($request, $access) {
            $account = $this->account($request);
            $branchId = $request->query('branch_id');
            $ids = $this->orders->scope($account, filled($branchId) ? (int) $branchId : null);
            $counters = $this->orders->counters($ids);
            $attention = $this->orders->paginate($ids, ['status' => 'attention'], 10)->getCollection();
            $new = $this->orders->paginate($ids, ['status' => 'new'], 20)->getCollection();
            $offers = FulfilmentPresenter::pendingOffers($attention->merge($new));

            return [
                'counters' => $counters['open'],
                'today' => $counters['today'],
                'new_orders' => $new->map(fn (Order $o) => FulfilmentPresenter::forStore($o, $account, offerPending: $offers[$o->id] ?? false))->values(),
                'attention' => $attention->map(fn (Order $o) => FulfilmentPresenter::forStore($o, $account, offerPending: $offers[$o->id] ?? false))->values(),
                'branches' => StoreBranchResource::collection($access->branches($account)->load(['store', 'activePause', 'openingHours'])),
                'settings' => [
                    'confirmation_deadline_minutes' => (int) PlatformSettings::get('fulfilment.confirmation_deadline_minutes'),
                    'quick_minutes' => FulfilmentPolicy::quickMinutes(),
                    'quick_extensions' => FulfilmentPolicy::QUICK_EXTENSIONS,
                    'min_preparation_minutes' => FulfilmentPolicy::min(), 'max_preparation_minutes' => FulfilmentPolicy::max(),
                    'extension_reason_minutes' => (int) PlatformSettings::get('fulfilment.extension_reason_minutes'),
                    'extension_reason_from' => (int) PlatformSettings::get('fulfilment.extension_reason_from'),
                ],
                'unread_notifications' => $account->unreadNotifications()->count(),
                'timezone' => PlatformSettings::timezone(),
                'server_time' => now()->toIso8601String(),
            ];
        });
    }

    public function index(StoreOrderListRequest $request)
    {
        return $this->respond(function () use ($request) {
            $account = $this->account($request);
            $ids = $this->orders->scope($account, $request->filled('branch_id') ? (int) $request->input('branch_id') : null);
            $page = $this->orders->paginate($ids, $request->validated(), $this->perPage($request));
            $offers = FulfilmentPresenter::pendingOffers($page->getCollection());

            return [
                'orders' => $page->getCollection()->map(fn (Order $o) => FulfilmentPresenter::forStore($o, $account, offerPending: $offers[$o->id] ?? false))->values(),
                'pagination' => $this->pagination($page),
                'server_time' => now()->toIso8601String(),
            ];
        });
    }

    public function show(Request $request, string $order)
    {
        return $this->respond(fn () => $this->present($request, (int) $order));
    }

    public function timeline(Request $request, string $order)
    {
        return $this->respond(fn () => ['timeline' => FulfilmentPresenter::storeTimeline($this->orders->find($this->account($request), (int) $order)), 'server_time' => now()->toIso8601String()]);
    }

    public function confirm(StoreConfirmRequest $request, string $order)
    {
        return $this->respond(function () use ($request, $order) {
            $this->fulfilment->confirmByStore($this->account($request), (int) $order, (int) $request->input('preparation_minutes'), $request->input('operation_id'));

            return ['message' => __('fulfilment.messages.confirmed')] + $this->present($request, (int) $order);
        });
    }

    public function reject(StoreIssueRequest $request, string $order)
    {
        return $this->respond(function () use ($request, $order) {
            $this->fulfilment->rejectByStore($this->account($request), (int) $order, $request->validated(), $request->input('operation_id'));

            return ['message' => __('fulfilment.messages.rejected')] + $this->present($request, (int) $order);
        });
    }

    public function issue(StoreIssueRequest $request, string $order)
    {
        return $this->respond(function () use ($request, $order) {
            $this->fulfilment->reportIssue($this->account($request), (int) $order, $request->validated(), $request->input('operation_id'));

            return ['message' => __('fulfilment.messages.issue_reported')] + $this->present($request, (int) $order);
        });
    }

    public function estimate(StoreEstimateRequest $request, string $order)
    {
        return $this->respond(function () use ($request, $order) {
            $this->fulfilment->changeEstimateByStore(
                $this->account($request), (int) $order, $request->input('mode'), (int) $request->input('minutes'), $request->input('reason'),
                $request->filled('revision') ? (int) $request->input('revision') : null, $request->input('operation_id'),
            );

            return ['message' => __('fulfilment.messages.estimate_changed')] + $this->present($request, (int) $order);
        });
    }

    public function ready(StoreReadyRequest $request, string $order)
    {
        return $this->respond(function () use ($request, $order) {
            $this->fulfilment->markReadyByStore($this->account($request), (int) $order, $request->input('operation_id'));

            return ['message' => __('fulfilment.messages.ready')] + $this->present($request, (int) $order);
        });
    }

    /** Packing marks shared by the store's devices. Each line names its final state, so a repeated request is safe. */
    public function packed(StorePackedRequest $request, string $order)
    {
        return $this->respond(fn () => $this->fulfilment->setPackedByStore(
            $this->account($request), (int) $order, $request->validated('lines'), $request->filled('expected_version') ? (int) $request->input('expected_version') : null,
        ));
    }

    /** Self-pickup: the customer is at the counter and gave the order's code. */
    public function handover(StoreHandoverRequest $request, string $order)
    {
        return $this->respond(function () use ($request, $order) {
            $this->fulfilment->handOverByStore($this->account($request), (int) $order, (string) $request->input('code'), $request->boolean('cash_received'), $request->input('operation_id'));

            return ['message' => __('fulfilment.messages.handed_over')] + $this->present($request, (int) $order);
        });
    }

    /** @return array{order: array<string, mixed>} the order re-read after the change */
    private function present(Request $request, int $orderId): array
    {
        return ['order' => FulfilmentPresenter::forStore($this->orders->find($this->account($request), $orderId), $this->account($request), detailed: true)];
    }
}
