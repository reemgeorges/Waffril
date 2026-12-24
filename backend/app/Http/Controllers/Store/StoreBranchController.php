<?php

namespace App\Http\Controllers\Store;

use App\Http\Requests\Model\StoreApp\StoreAvailabilityRequest;
use App\Http\Requests\Model\StoreApp\StorePauseRequest;
use App\Http\Resources\Model\StoreApp\StoreBranchResource;
use App\Http\Resources\Model\StoreApp\StoreCatalogPackageResource;
use App\Http\Resources\Model\StoreApp\StoreCatalogProductResource;
use App\Services\StoreApp\BranchPauseService;
use App\Services\StoreApp\StoreAppAccess;
use App\Services\StoreApp\StoreCatalogService;
use App\Services\StoreApp\StoreOrderQuery;
use Illuminate\Http\Request;

/**
 * WAFFRLI Store Application (2026-12-26, phase 6) — the account's branches,
 * pausing new orders, and product/package availability at a branch. Every
 * {branch} is resolved inside the account's scope (404 otherwise).
 */
class StoreBranchController extends StoreController
{
    public function __construct(protected StoreOrderQuery $scope, protected StoreCatalogService $catalog, protected BranchPauseService $pauses) {}

    public function index(Request $request, StoreAppAccess $access)
    {
        return $this->respond(fn () => ['branches' => StoreBranchResource::collection(
            $access->branches($this->account($request))->load(['store', 'activePause', 'openingHours'])
        )]);
    }

    public function pause(StorePauseRequest $request, string $branch)
    {
        return $this->respond(function () use ($request, $branch) {
            $model = $this->scope->branch($this->account($request), (int) $branch);
            $this->pauses->pause($this->account($request), $model, $request->validated());

            return ['message' => __('fulfilment.messages.paused'), 'branch' => StoreBranchResource::make($this->scope->branch($this->account($request), (int) $branch))];
        });
    }

    public function resume(Request $request, string $branch)
    {
        return $this->respond(function () use ($request, $branch) {
            $model = $this->scope->branch($this->account($request), (int) $branch);
            $this->pauses->resume($this->account($request), $model);

            return ['message' => __('fulfilment.messages.resumed'), 'branch' => StoreBranchResource::make($this->scope->branch($this->account($request), (int) $branch))];
        });
    }

    public function products(Request $request, string $branch)
    {
        return $this->respond(function () use ($request, $branch) {
            $filters = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'available' => ['nullable', 'boolean']]);
            $page = $this->catalog->products($this->scope->branch($this->account($request), (int) $branch), [
                'search' => $filters['search'] ?? null, 'available' => isset($filters['available']) ? (bool) $filters['available'] : null,
            ], $this->perPage($request));

            return ['products' => StoreCatalogProductResource::collection($page->getCollection()), 'pagination' => $this->pagination($page)];
        });
    }

    public function setProduct(StoreAvailabilityRequest $request, string $branch, string $product)
    {
        return $this->respond(fn () => [
            'product' => StoreCatalogProductResource::make($this->catalog->setProduct($this->account($request), $this->scope->branch($this->account($request), (int) $branch), (int) $product, $request->boolean('is_available'))),
            'message' => __('fulfilment.messages.availability_changed'),
        ]);
    }

    public function packages(Request $request, string $branch)
    {
        return $this->respond(function () use ($request, $branch) {
            $filters = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
            $model = $this->scope->branch($this->account($request), (int) $branch);
            $page = $this->catalog->packages($model, $filters, $this->perPage($request));

            return ['packages' => $page->getCollection()->map(fn ($package) => new StoreCatalogPackageResource($package, $model))->values(), 'pagination' => $this->pagination($page)];
        });
    }

    public function setPackage(StoreAvailabilityRequest $request, string $branch, string $package)
    {
        return $this->respond(function () use ($request, $branch, $package) {
            $model = $this->scope->branch($this->account($request), (int) $branch);
            $changed = $this->catalog->setPackage($this->account($request), $model, (int) $package, $request->boolean('is_available'));

            return ['message' => __('fulfilment.messages.availability_changed'), 'package' => new StoreCatalogPackageResource($changed, $model)];
        });
    }
}
