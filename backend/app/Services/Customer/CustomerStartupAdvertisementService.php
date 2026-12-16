<?php

namespace App\Services\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\BranchProduct;
use App\Models\StartupAdvertisement;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * WAFFRLI (2026-12-16) — the startup advertisement for one customer.
 *
 * Candidates are published ads (enabled, inside their window) in display
 * order (priority, then id). The first one that resolves wins:
 * - image file present on the public disk;
 * - store: the store is active and has an active branch in the customer's
 *   delivery city (CustomerCatalogService::branchQuery, the same rule as the
 *   catalog) — the lowest branch id is returned, like the home sliders;
 * - product: the product is active, and an AVAILABLE branch product exists
 *   in such a branch — that branch is returned (the product screen needs it).
 * Without a delivery address (location not chosen yet) there is no ad.
 */
class CustomerStartupAdvertisementService
{
    /** Published ads examined per request; more than enough for a popup. */
    public const MAX_CANDIDATES = 50;

    public function __construct(protected CustomerCatalogService $catalog) {}

    /** @return array<string, mixed>|null */
    public function current(User $customer): ?array
    {
        try {
            $city = $this->catalog->deliveryCity($customer);
        } catch (BusinessRuleException) {
            return null;
        }

        $disk = Storage::disk('public');
        $candidates = StartupAdvertisement::query()->published()->inDisplayOrder()->limit(self::MAX_CANDIDATES)->get();

        foreach ($candidates as $ad) {
            if (blank($ad->image) || ! $disk->exists($ad->image)) {
                continue;
            }
            $target = $ad->destination_type === StartupAdvertisement::TYPE_STORE
                ? $this->storeTarget($ad, $city)
                : $this->productTarget($ad, $city);
            if ($target === null) {
                continue;
            }

            $url = $disk->url($ad->image);

            return [
                'id' => $ad->id,
                // Always absolute (a relative disk URL is resolved against APP_URL).
                'image_url' => preg_match('#^https?://#i', $url) ? $url : url($url),
                'destination_type' => $ad->destination_type,
                'destination_id' => $ad->destination_id,
            ] + $target;
        }

        return null;
    }

    /** @return array{store_id: int, branch_id: int, product_id: null}|null */
    protected function storeTarget(StartupAdvertisement $ad, $city): ?array
    {
        $branch = $this->catalog->branchQuery($city)->where('branches.store_id', $ad->destination_id)
            ->orderBy('branches.id')->first(['branches.id', 'branches.store_id']);

        return $branch ? ['store_id' => (int) $branch->store_id, 'branch_id' => (int) $branch->id, 'product_id' => null] : null;
    }

    /** @return array{store_id: int, branch_id: int, product_id: int}|null */
    protected function productTarget(StartupAdvertisement $ad, $city): ?array
    {
        $line = BranchProduct::query()
            ->where('product_id', $ad->destination_id)->where('is_available', true)
            ->whereHas('product', fn ($p) => $p->where('is_active', true))
            ->whereIn('branch_id', $this->catalog->branchQuery($city)->select('branches.id'))
            ->orderBy('branch_id')->first(['branch_id', 'product_id', 'store_id']);

        return $line ? ['store_id' => (int) $line->store_id, 'branch_id' => (int) $line->branch_id, 'product_id' => (int) $line->product_id] : null;
    }
}
