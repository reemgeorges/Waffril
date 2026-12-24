<?php

namespace App\Services\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\StorePackage;
use App\Models\User;
use App\Services\Catalog\StorePackageService;
use App\Support\Catalog\CatalogPrice;

/**
 * WAFFRLI (2026-12-23) — packages in the customer catalog: listed per
 * branch, priced like products (CatalogPrice, the store's own USD rate), one
 * item with its contents. Prices are display-only; checkout re-prices.
 */
class CustomerPackageService
{
    public function __construct(protected CustomerCatalogService $catalog, protected StorePackageService $packages) {}

    public function forBranch(User $user, int|string $branchId): array
    {
        $branch = $this->catalog->branchInCity($user, $branchId);

        return $this->packages->forBranch($branch)->map(fn (StorePackage $p) => $this->summary($p, $branch, $user))->values()->all();
    }

    public function show(User $user, int|string $branchId, int|string $packageId): array
    {
        $branch = $this->catalog->branchInCity($user, $branchId);
        $package = $this->packages->forBranch($branch)->firstWhere('id', (int) $packageId);
        if (! $package) {
            throw new BusinessRuleException(__('messages.customer.not_found'), 404);
        }

        return $this->summary($package, $branch, $user) + [
            'description' => $package->description,
            'branch' => ['id' => $branch->id, 'name' => $branch->name, 'store' => ['id' => $branch->store->id, 'name' => $branch->store->name]],
        ];
    }

    protected function summary(StorePackage $package, $branch, User $user): array
    {
        $reason = $this->packages->unavailableReason($package, $branch);
        $price = CatalogPrice::priceable($package->price_currency, $branch->store)
            ? $this->catalog->displayAmount($package->price_currency, $package->price_amount, null, $branch->store, $user) : null;
        $row = $this->packages->branchRow($package, $branch);

        return [
            'id' => $package->id,
            'kind' => 'package',
            'name' => $package->name,
            'image_url' => $this->catalog->url($package->image),
            'image_thumb_url' => $this->catalog->url($package->image_thumb),
            'price' => $this->catalog->present($price, $user),
            'is_available' => $reason === null,
            'unavailable_reason' => $reason,
            'stock_left' => $row?->stock_quantity,
            'contents' => $this->contents($package),
        ];
    }

    /** What a package contains (delegates to the operation-scoped StorePackageService: no query per package). */
    public function contents(StorePackage $package): array
    {
        return $this->packages->contents($package);
    }
}
