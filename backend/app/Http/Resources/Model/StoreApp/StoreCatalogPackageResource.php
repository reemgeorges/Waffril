<?php

namespace App\Http\Resources\Model\StoreApp;

use App\Models\Branch;
use App\Services\Customer\CustomerCatalogService;
use App\Services\StoreApp\StoreCatalogService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * WAFFRLI Store Application (2026-12-26, phase 6) — a package at a branch.
 * `is_available` is the store's switch; `problem` says why customers still
 * cannot order it (e.g. a component is unavailable), from the same rule as
 * the customer catalog.
 */
class StoreCatalogPackageResource extends JsonResource
{
    public function __construct($package, protected Branch $branch)
    {
        parent::__construct($package);
    }

    public function toArray(Request $request): array
    {
        $package = $this->resource;
        $url = fn (?string $path) => app(CustomerCatalogService::class)->url($path);

        return [
            'id' => (int) $package->id,
            'name' => $package->name,
            'image_url' => $url($package->image),
            'image_thumb_url' => $url($package->image_thumb),
            'is_available' => (bool) $package->branches->firstWhere('branch_id', $this->branch->id)?->is_available,
            'problem' => app(StoreCatalogService::class)->packageProblem($package, $this->branch),
            'components' => $package->items->map(fn ($item) => ['product_id' => (int) $item->product_id, 'name' => $item->product?->name, 'quantity' => (int) $item->quantity, 'is_free' => (bool) $item->is_free])->values(),
        ];
    }
}
