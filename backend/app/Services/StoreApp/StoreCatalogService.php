<?php

namespace App\Services\StoreApp;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\StoreAccount;
use App\Models\StorePackage;
use App\Models\StorePackageBranch;
use App\Services\Audit\AdminAudit;
use App\Services\Catalog\StorePackageService;
use App\Support\Database\JsonSearch;
use App\Support\StoreApp\StorePermissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI (2026-12-26, phase 6) — the branch catalog as its employees see
 * it: names, pictures and availability. The only thing that can change is
 * `is_available` of an existing branch row: no prices, discounts,
 * categories, archiving, and no products the administrators did not put at
 * this branch.
 */
class StoreCatalogService
{
    public function __construct(protected StorePackageService $packages) {}

    /** @param array{search?: ?string, available?: ?bool} $filters */
    public function products(Branch $branch, array $filters, int $perPage): LengthAwarePaginator
    {
        return BranchProduct::query()->where('branch_id', $branch->id)
            ->whereHas('product', fn (Builder $q) => $q->where('is_active', true)
                ->when($filters['search'] ?? null, fn (Builder $w, string $term) => JsonSearch::apply($w, 'name', $term)))
            ->when(($filters['available'] ?? null) !== null, fn (Builder $q) => $q->where('is_available', $filters['available']))
            ->with('product.categories')->orderBy('product_id')->paginate($perPage);
    }

    public function setProduct(StoreAccount $account, Branch $branch, int $productId, bool $available): BranchProduct
    {
        $this->authorize($account);
        $row = BranchProduct::query()->where('branch_id', $branch->id)->where('product_id', $productId)->whereHas('product', fn (Builder $q) => $q->where('is_active', true))->first();
        if ($row === null) {
            throw new BusinessRuleException(__('fulfilment.errors.item_not_found'), 404, errorCode: 'item_not_found');
        }
        if ((bool) $row->is_available !== $available) {
            // Only this column: the price rules of the model are not part of a store's action.
            BranchProduct::query()->whereKey($row->id)->update(['is_available' => $available, 'updated_at' => now()]);
            AdminAudit::log('store_catalog.product_availability', $row, ['username' => $account->username, 'available' => $available]);
        }

        return $row->fresh(['product.categories']);
    }

    /** @param array{search?: ?string} $filters */
    public function packages(Branch $branch, array $filters, int $perPage): LengthAwarePaginator
    {
        $page = StorePackage::query()->where('store_id', $branch->store_id)->where('is_active', true)
            ->whereHas('branches', fn (Builder $q) => $q->where('branch_id', $branch->id))
            ->when($filters['search'] ?? null, fn (Builder $q, string $term) => JsonSearch::apply($q, 'name', $term))
            ->with(['branches', 'items.product'])->orderBy('id')->paginate($perPage);
        $branch->loadMissing('store');
        $this->packages->prime($branch, $page->getCollection()->all());

        return $page;
    }

    public function setPackage(StoreAccount $account, Branch $branch, int $packageId, bool $available): StorePackage
    {
        $this->authorize($account);
        $package = StorePackage::query()->where('store_id', $branch->store_id)->where('is_active', true)->whereKey($packageId)->first();
        $row = $package !== null ? StorePackageBranch::query()->where('store_package_id', $package->id)->where('branch_id', $branch->id)->first() : null;
        if ($row === null) {
            throw new BusinessRuleException(__('fulfilment.errors.item_not_found'), 404, errorCode: 'item_not_found');
        }
        if ((bool) $row->is_available !== $available) {
            $row->update(['is_available' => $available]);
            AdminAudit::log('store_catalog.package_availability', $package, ['username' => $account->username, 'branch_id' => $branch->id, 'available' => $available]);
        }

        return $package->load(['branches', 'items.product']);
    }

    /** Why customers cannot order the package at the branch although the store left it on (null = they can). */
    public function packageProblem(StorePackage $package, Branch $branch): ?string
    {
        return $this->packages->unavailableReason($package, $branch);
    }

    private function authorize(StoreAccount $account): void
    {
        if (! $account->mayDo(StorePermissions::CATALOG_AVAILABILITY)) {
            throw new BusinessRuleException(__('fulfilment.errors.store_forbidden'), 403, errorCode: 'permission_denied');
        }
    }
}
