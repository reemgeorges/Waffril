<?php

namespace App\Http\Resources\Model\StoreApp;

use App\Http\Resources\Basic\BasicResource;
use App\Services\Customer\CustomerCatalogService;
use Illuminate\Http\Request;

/** WAFFRLI Store Application (2026-12-26, phase 6) — a branch product: availability only, no prices. */
class StoreCatalogProductResource extends BasicResource
{
    public function toArray(Request $request): array
    {
        $product = $this->resource->product;
        $url = fn (?string $path) => app(CustomerCatalogService::class)->url($path);

        return [
            'id' => (int) $product->id,
            'name' => $product->name,
            'image_url' => $url($product->image),
            'image_thumb_url' => $url($product->image_thumb),
            'categories' => $product->categories->map(fn ($c) => $c->name)->values(),
            'is_available' => (bool) $this->resource->is_available,
        ];
    }
}
