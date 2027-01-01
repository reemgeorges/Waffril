<?php

namespace App\Services\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\City;
use App\Models\Offer;
use App\Models\Store;
use App\Models\StorePackage;
use App\Models\StorePackageBranch;
use App\Models\User;
use App\Services\Catalog\StorePackageService;
use App\Support\Catalog\CatalogPrice;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * WAFFRLI (2026-12-23) — packages in the customer catalog: listed per
 * branch, priced like products (CatalogPrice, the store's own USD rate), one
 * item with its contents. Prices are display-only; checkout re-prices.
 *
 * 2026-12-29: the packages of every restaurant in the delivery city
 * (forCity), and the comparison with the contents' separate prices.
 */
class CustomerPackageService
{
    public function __construct(protected CustomerCatalogService $catalog, protected StorePackageService $packages) {}

    public function forBranch(User $user, int|string $branchId): array
    {
        $branch = $this->catalog->branchInCity($user, $branchId);
        $packages = $this->packages->forBranch($branch);
        $onOffer = $this->productsOnOffer($packages->isEmpty() ? [] : [$branch->store_id]);

        return $packages->map(fn (StorePackage $p) => $this->summary($p, $branch, $user, $onOffer))->values()->all();
    }

    public function show(User $user, int|string $branchId, int|string $packageId): array
    {
        $branch = $this->catalog->branchInCity($user, $branchId);
        $package = $this->packages->forBranch($branch)->firstWhere('id', (int) $packageId);
        if (! $package) {
            throw new BusinessRuleException(__('messages.customer.not_found'), 404);
        }

        return $this->summary($package, $branch, $user, $this->productsOnOffer([$branch->store_id])) + [
            'description' => $package->description,
            'branch' => ['id' => $branch->id, 'name' => $branch->name, 'store' => ['id' => $branch->store->id, 'name' => $branch->store->name]],
        ];
    }

    /**
     * 2026-12-29 — the orderable packages of every RESTAURANT in the customer's
     * delivery city. Each package appears once, at an open branch when it has
     * one; open first, then the package's display order, then its id.
     * Availability is decided before pagination, so pages are full and the
     * total is exact. The restaurants (for the app's filter) depend on neither
     * the page nor $storeId. The number of queries is fixed.
     *
     * @return array{0: LengthAwarePaginator, 1: Collection}
     */
    public function forCity(User $user, ?int $storeId, int $perPage): array
    {
        $city = $this->catalog->deliveryCity($user);
        $rows = $this->orderableRows($city);
        $open = $this->catalog->openBranchIds($city);
        $isOpen = 'store_package_branches.branch_id IN ('.implode(',', $open ?: [0]).')'; // integers from the database

        $page = (clone $rows)->when($storeId, fn ($q, $id) => $q->where('store_packages.store_id', $id))
            ->groupBy('store_packages.id', 'store_packages.sort_order')
            ->selectRaw("store_packages.id AS package_id, MAX(CASE WHEN {$isOpen} THEN 1 ELSE 0 END) AS is_open,
                COALESCE(MIN(CASE WHEN {$isOpen} THEN store_package_branches.branch_id END), MIN(store_package_branches.branch_id)) AS at_branch")
            ->orderByDesc('is_open')->orderBy('store_packages.sort_order')->orderBy('store_packages.id')
            ->paginate($perPage);

        $listed = $page->getCollection();
        $branches = $this->primeRows($listed->pluck('at_branch', 'package_id'));
        $onOffer = $this->productsOnOffer($branches->pluck('store_id')->unique()->values()->all());
        $page->setCollection($listed->toBase()->map(function ($row) use ($branches, $onOffer, $open, $user) {
            $branch = $branches->find($row->at_branch);

            return $this->summary($this->packages->package($branch, (int) $row->package_id), $branch, $user, $onOffer) + [
                'branch' => [
                    'id' => $branch->id, 'name' => $branch->name,
                    'is_open_now' => in_array($branch->id, $open, true),
                    'is_accepting_orders' => (bool) $branch->is_accepting_orders,
                    'store' => $this->store($branch->store),
                ],
            ];
        }));

        $stores = Store::query()->whereIn('id', (clone $rows)->select('store_packages.store_id'))
            ->orderByRaw('sort_order IS NULL')->orderBy('sort_order')->orderBy('id')->get()->map(fn (Store $store) => $this->store($store));

        return [$page, $stores];
    }

    /**
     * store_package_branches rows of the city's restaurants whose package can be ordered there: the rules
     * of StorePackageService::unavailableReason(). SQL covers all but the option rules; packages with
     * options (or with a product that requires some) are decided by the service itself.
     */
    protected function orderableRows(City $city): Builder
    {
        $rows = StorePackageBranch::query()
            ->join('store_packages', 'store_packages.id', '=', 'store_package_branches.store_package_id')
            ->join('branches', fn ($j) => $j->on('branches.id', '=', 'store_package_branches.branch_id')->on('branches.store_id', '=', 'store_packages.store_id'))
            ->join('stores', 'stores.id', '=', 'store_packages.store_id')
            ->where('store_package_branches.is_available', true)
            ->whereIn('store_package_branches.branch_id', $this->catalog->branchQuery($city)->select('branches.id'))
            ->whereIn('store_packages.store_id', Store::query()->select('stores.id')
                ->whereHas('categories', fn ($q) => $q->whereIn('slug', (array) config('waffrli.restaurant_category_slugs'))))
            ->where('store_packages.is_active', true)->whereNull('store_packages.deleted_at')
            ->where(fn ($q) => $q->where('store_packages.price_currency', '!=', CatalogPrice::USD)->orWhere('stores.usd_to_syp_rate', '>', 0))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('store_package_items as i')->whereColumn('i.store_package_id', 'store_packages.id'))
            // No component that is missing, off sale or inactive at this branch.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('store_package_items as i')
                ->leftJoin('branch_products as bp', fn ($j) => $j->on('bp.product_id', '=', 'i.product_id')
                    ->on('bp.branch_id', '=', 'store_package_branches.branch_id')->where('bp.is_available', true))
                ->leftJoin('products as p', fn ($j) => $j->on('p.id', '=', 'bp.product_id')->where('p.is_active', true)->whereNull('p.deleted_at'))
                ->whereColumn('i.store_package_id', 'store_packages.id')
                ->where(fn ($w) => $w->whereNull('p.id')->orWhereColumn('p.store_id', '!=', 'store_packages.store_id')));

        $withOptions = (clone $rows)->whereExists(fn ($q) => $q->selectRaw('1')->from('store_package_items as i')
            ->whereColumn('i.store_package_id', 'store_packages.id')
            ->where(fn ($w) => $w->whereRaw("CAST(i.options AS CHAR) NOT IN ('[]', '{}', 'null')")
                ->orWhereExists(fn ($g) => $g->selectRaw('1')->from('product_option_groups as g')->whereColumn('g.product_id', 'i.product_id')
                    ->where('g.is_active', true)->whereNull('g.deleted_at')->where('g.min_select', '>', 0))))
            ->toBase()->get(['store_package_branches.id', 'store_package_branches.store_package_id', 'store_package_branches.branch_id']);
        $branches = $this->primeRows($withOptions->pluck('branch_id', 'store_package_id'), $withOptions->pluck('branch_id'));
        $refused = $withOptions->filter(function ($row) use ($branches) {
            $branch = $branches->find($row->branch_id);

            return $this->packages->unavailableReason($this->packages->package($branch, (int) $row->store_package_id), $branch) !== null;
        })->pluck('id');

        return $rows->when($refused->isNotEmpty(), fn ($q) => $q->whereNotIn('store_package_branches.id', $refused));
    }

    /**
     * Loads the branches (with their store) and everything the packages need there.
     *
     * @param  Collection<int, int>  $branchByPackage  package id => a branch id
     * @param  Collection<int, int>|null  $branchIds  every branch, when a package has several
     * @return \Illuminate\Database\Eloquent\Collection<int, Branch>
     */
    protected function primeRows(Collection $branchByPackage, ?Collection $branchIds = null): \Illuminate\Database\Eloquent\Collection
    {
        if ($branchByPackage->isEmpty()) {
            return new \Illuminate\Database\Eloquent\Collection;
        }
        $branches = Branch::query()->whereIn('id', ($branchIds ?? $branchByPackage)->unique()->values())->with('store')->get();
        $this->packages->primeBranches($branches, $branchByPackage->keys()->map(fn ($id) => (int) $id)->all());

        return $branches;
    }

    /** @return array{id: int, name: mixed, logo_url: ?string, logo_thumb_url: ?string} */
    protected function store(Store $store): array
    {
        return ['id' => $store->id, 'name' => $store->name, 'logo_url' => $this->catalog->url($store->logo), 'logo_thumb_url' => $this->catalog->url($store->logo_thumb)];
    }

    /** @param  array<int, true>  $onOffer  see productsOnOffer() */
    protected function summary(StorePackage $package, $branch, User $user, array $onOffer): array
    {
        $reason = $this->packages->unavailableReason($package, $branch);
        $price = CatalogPrice::priceable($package->price_currency, $branch->store)
            ? $this->catalog->displayAmount($package->price_currency, $package->price_amount, null, $branch->store, $user) : null;

        return [
            'id' => $package->id,
            'kind' => 'package',
            'name' => $package->name,
            'image_url' => $this->catalog->url($package->image),
            'image_thumb_url' => $this->catalog->url($package->image_thumb),
            'price' => $this->catalog->present($price, $user),
        ] + $this->savings($reason === null ? $this->separatePrice($package, $branch, $user, $onOffer) : null, $price, $user) + [
            'is_available' => $reason === null,
            'unavailable_reason' => $reason,
            'stock_left' => null, // always unlimited; kept for older apps
            'contents' => $this->contents($package),
        ];
    }

    /**
     * What a package contains (delegates to the operation-scoped StorePackageService: no query per
     * package), with each product's picture.
     */
    public function contents(StorePackage $package): array
    {
        $products = $package->loadMissing('items.product')->items->pluck('product', 'product_id');

        return array_map(fn (array $row) => $row + [
            'image_url' => $this->catalog->url($products[$row['product_id']]?->image),
            'image_thumb_url' => $this->catalog->url($products[$row['product_id']]?->image_thumb),
        ], $this->packages->contents($package));
    }

    /**
     * What the same contents cost at this branch when bought one by one (options and quantities
     * included, free items at their normal price). Null when that is not certain: an item without a
     * price, a product with a running public offer (its separate price is then lower), or a display
     * currency other than SYP, the operational one (every amount would be a rounded conversion).
     */
    protected function separatePrice(StorePackage $package, Branch $branch, User $user, array $onOffer): ?BigDecimal
    {
        if ($this->catalog->present(null, $user)['currency'] !== CatalogPrice::SYP) {
            return null;
        }
        $total = BigDecimal::zero();
        foreach ($this->packages->components($package, $branch) as ['item' => $item, 'branch_product' => $bp, 'options' => $options]) {
            if (isset($onOffer[$item->product_id])) {
                return null;
            }
            $unit = $this->catalog->displayAmount($bp->price_currency, $bp->price_amount, $bp->price, $branch->store, $user);
            foreach ($options as [, $option, $quantity]) {
                $delta = $this->catalog->displayAmount($option->price_delta_currency, $option->price_delta_amount, $option->price_delta, $branch->store, $user);
                $unit = $delta === null ? null : $unit?->plus($delta->multipliedBy($quantity));
            }
            if ($unit === null) {
                return null;
            }
            $total = $total->plus($unit->multipliedBy($item->quantity));
        }

        return $total;
    }

    /** The comparison fields; all null unless the separate price is really higher. The percent is rounded down. */
    protected function savings(?BigDecimal $separate, ?BigDecimal $price, User $user): array
    {
        if ($separate === null || $price === null || ! $separate->isGreaterThan($price)) {
            return ['original_price' => null, 'savings_amount' => null, 'savings_percent' => null];
        }
        $saved = $separate->minus($price);
        $percent = (string) $saved->multipliedBy(100)->dividedBy($separate, 0, RoundingMode::DOWN);

        return [
            'original_price' => $this->catalog->present($separate, $user),
            'savings_amount' => $this->catalog->present($saved, $user),
            'savings_percent' => $percent === '0' ? null : $percent,
        ];
    }

    /**
     * Products with a running public offer at any branch of these stores.
     *
     * @param  list<int>  $storeIds
     * @return array<int, true>
     */
    protected function productsOnOffer(array $storeIds): array
    {
        return $storeIds === [] ? [] : Offer::query()->currentlyActive()->whereIn('store_id', $storeIds)->whereNotNull('product_id')
            ->pluck('product_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }
}
