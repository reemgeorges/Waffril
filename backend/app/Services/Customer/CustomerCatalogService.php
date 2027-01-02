<?php

namespace App\Services\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Category;
use App\Models\City;
use App\Models\Currency;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\User;
use App\Services\Catalog\BranchHoursService;
use App\Services\Currency\CurrencyPolicy;
use App\Services\Functional\Currency\CurrencyConverter;
use App\Services\Order\PickupService;
use App\Support\Catalog\CatalogPrice;
use App\Support\Catalog\StoreDisplayOrder;
use App\Support\Database\JsonSearch;
use App\Support\Fulfilment\FulfilmentPolicy;
use App\Support\Localization\Label;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use App\Support\Search\NameSearch;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * WAFFRLI customer API (2026-11-03) — read-only catalog for the customer's
 * EFFECTIVE DELIVERY CITY (city of the selected/default address). Each
 * branch is listed independently; branches of other cities are never
 * returned (404 when addressed directly). Listings eager-load everything
 * they render (no N+1). Delivery coverage/distance is checked at checkout.
 *
 * Prices are stored in the default currency; when the customer chose a
 * display currency, a converted `display` amount is added (informational —
 * the payable amount is fixed at checkout).
 */
class CustomerCatalogService
{
    protected ?Currency $default = null;

    /** @var array<int|string, ?Currency> display currency per user, resolved once per request (lists price many products) */
    protected array $displayCurrencies = [];

    public function __construct(protected BranchHoursService $hours) {}

    public function deliveryCity(User $user): City
    {
        $city = $user->addresses()->where('is_default', true)->with('city')->first()?->city;
        if (! $city || ! $city->is_active) {
            throw new BusinessRuleException(__('messages.customer.no_delivery_address'), 409, errorCode: 'delivery_address_required');
        }

        return $city;
    }

    /** Active branches of active stores in the city. */
    public function branchQuery(City $city): Builder
    {
        return Branch::query()->where('branches.city_id', $city->id)->where('branches.is_active', true)
            ->whereHas('store', fn ($query) => $query->where('is_active', true));
    }

    /** Apply store display order (StoreDisplayOrder) before limiting or paginating branch results. */
    protected function orderBranchesByStore(Builder $query, ?string $seed = null, ?array $openBranchIds = null): Builder
    {
        return StoreDisplayOrder::apply($query, $seed, $openBranchIds);
    }

    /**
     * 2026-12-23 — ids of the city's listable branches that are open now,
     * by the authoritative BranchHoursService rule (same as `is_open_now`).
     *
     * @return list<int>
     */
    public function openBranchIds(City $city): array
    {
        $now = now();

        return $this->branchQuery($city)
            ->with(['openingHours', 'hourExceptions' => fn ($q) => $q->where('ends_at', '>', $now)->where('starts_at', '<=', $now)])
            ->get()
            ->filter(fn (Branch $branch) => $this->hours->isOpenAt($branch, $now))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @return list<int> the open-branch snapshot of this customer's listing session */
    protected function openSnapshot(User $user, City $city, ?string $seed, bool $refresh): array
    {
        return $seed === null
            ? $this->openBranchIds($city)
            : StoreDisplayOrder::openSnapshot($user->id, $seed, $refresh, fn () => $this->openBranchIds($city));
    }

    public function branchInCity(User $user, int|string $branchId): Branch
    {
        $branch = $this->branchQuery($this->deliveryCity($user))->whereKey($branchId)
            ->with(['store.categories', 'openingHours', 'hourExceptions' => fn ($q) => $q->where('ends_at', '>', now())->orderBy('starts_at')])->first();
        if (! $branch) {
            throw new BusinessRuleException(__('messages.customer.not_in_your_city'), 404, errorCode: 'not_in_your_city');
        }

        return $branch;
    }

    public function storeCategories(): Collection
    {
        return StoreCategory::query()->where('is_active', true)->orderBy('sort_order')->get()
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'slug' => $c->slug, 'image_url' => $this->url($c->image), 'image_thumb_url' => $this->url($c->image_thumb)]);
    }

    public function productCategories(): Collection
    {
        $all = Category::query()->where('is_active', true)->orderBy('sort_order')->get();
        $node = function ($category) use (&$node, $all) {
            return [
                'id' => $category->id, 'name' => $category->name, 'slug' => $category->slug, 'image_url' => $this->url($category->image), 'image_thumb_url' => $this->url($category->image_thumb),
                'children' => $all->where('parent_id', $category->id)->map($node)->values(),
            ];
        };

        return $all->whereNull('parent_id')->map($node)->values();
    }

    public function branches(User $user, array $filters, int $perPage)
    {
        $city = $this->deliveryCity($user);
        $seed = $filters['sort_seed'] ?? StoreDisplayOrder::currentSeed($user->id);
        // Open stores first (snapshot refreshed on page 1 of a listing, reused on later pages).
        $open = $this->openSnapshot($user, $city, $seed, (int) ($filters['page'] ?? 1) <= 1);
        $eligible = fn () => $this->branchQuery($city)
            ->when($filters['store_category_id'] ?? null, fn ($q, $id) => $q->whereHas('store.categories', fn ($c) => $c->whereKey($id)));
        if (filled($filters['search'] ?? null)) {
            $names = NameSearch::for(mb_substr((string) $filters['search'], 0, 60));
            $matches = $this->namedBranches($eligible(), $names, $seed, $open);
            if (! (clone $matches)->reorder()->exists()) {
                $matches = $this->namedBranches($eligible(), $names, $seed, $open, similar: true);
            }
        }
        $page = ($matches ?? $this->orderBranchesByStore($eligible(), $seed, $open))
            ->with(['store.categories', 'openingHours', 'hourExceptions' => fn ($q) => $q->where('ends_at', '>', now())])
            ->paginate($perPage);

        $page->setCollection($page->getCollection()->map(fn ($b) => $this->branchSummary($b)));

        return $page;
    }

    public function branchSummary(Branch $branch): array
    {
        $now = now();

        return [
            'id' => $branch->id,
            'name' => $branch->name,
            'address' => $branch->address,
            'lat' => (float) $branch->lat, 'lng' => (float) $branch->lng,
            'store' => [
                'id' => $branch->store->id, 'name' => $branch->store->name, 'logo_url' => $this->url($branch->store->logo), 'logo_thumb_url' => $this->url($branch->store->logo_thumb),
                // 2027-01-05: the cover picture, separate from the logo; null = none (the app shows the logo instead).
                'image_url' => $this->url($branch->store->image), 'image_thumb_url' => $this->url($branch->store->image_thumb),
                // PLUS members' discount at this store (null = none); a PLUS-only benefit.
                'plus_discount_percent' => $branch->store->plusDiscountPercentText(),
                'categories' => $branch->store->categories->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
            ],
            'is_open_now' => $this->hours->isOpenAt($branch, $now),
            'is_accepting_orders' => (bool) $branch->is_accepting_orders,
            // 2027-01-02: how this branch hands over an order (checkout `fulfillment_method`).
            'fulfillment' => [
                'delivery' => (bool) $branch->delivery_enabled, 'pickup' => PickupService::offeredBy($branch),
                'estimated_preparation_minutes' => FulfilmentPolicy::defaultMinutes($branch),
            ],
            'min_order' => $branch->min_order_amount !== null ? $this->price($branch->min_order_amount, null) : null,
        ];
    }

    public function branchDetail(User $user, int|string $branchId): array
    {
        $branch = $this->branchInCity($user, $branchId);
        $categoryIds = BranchProduct::query()->where('branch_id', $branch->id)->where('is_available', true)
            ->join('product_category', 'product_category.product_id', '=', 'branch_products.product_id')
            ->distinct()->pluck('product_category.category_id');

        return $this->branchSummary($branch) + [
            'phone' => $branch->phone,
            'opening_hours' => $branch->openingHours->sortBy(['day_of_week', 'opens_at'])->map(fn ($h) => [
                'day_of_week' => $h->day_of_week, 'opens_at' => substr((string) $h->opens_at, 0, 5), 'closes_at' => substr((string) $h->closes_at, 0, 5),
            ])->values(),
            'exceptions' => $branch->hourExceptions->map(fn ($e) => [
                'kind' => $e->kind, 'kind_label' => Label::of('hours_kind', $e->kind), 'starts_at' => $e->starts_at->toIso8601String(), 'ends_at' => $e->ends_at->toIso8601String(), 'reason' => $e->reason,
            ])->values(),
            'product_categories' => Category::query()->whereIn('id', $categoryIds)->orderBy('sort_order')->get()->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
        ];
    }

    public function branchProducts(User $user, int|string $branchId, array $filters, int $perPage)
    {
        $branch = $this->branchInCity($user, $branchId);
        $page = BranchProduct::query()->where('branch_id', $branch->id)
            ->whereHas('product', fn ($q) => $q->where('is_active', true))
            ->when($filters['category_id'] ?? null, fn ($q, $id) => $q->whereHas('product.categories', fn ($c) => $c->whereKey($id)))
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->whereHas('product', fn ($p) => JsonSearch::apply($p, 'name', $term)))
            ->when(! ($filters['include_unavailable'] ?? false), fn ($q) => $q->where('is_available', true))
            ->with('store')
            ->with(['product.categories', 'product.optionGroups'])->orderBy('id')->paginate($perPage);

        $offers = $this->offersFor($branch);
        $page->setCollection($page->getCollection()->map(fn ($bp) => $this->productSummary($bp, $offers->get($bp->product_id, collect()), $user)));

        return $page;
    }

    public function productDetail(User $user, int|string $branchId, int|string $productId): array
    {
        $branch = $this->branchInCity($user, $branchId);
        $bp = BranchProduct::query()->where('branch_id', $branch->id)->where('product_id', $productId)
            ->whereHas('product', fn ($q) => $q->where('is_active', true))
            ->with(['store', 'product.categories', 'product.optionGroups' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order'), 'product.optionGroups.options' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order'), 'options'])
            ->first();
        if (! $bp) {
            throw new BusinessRuleException(__('messages.customer.not_found'), 404);
        }
        $branchOptions = $bp->options->keyBy('product_option_id');

        return $this->productSummary($bp, $this->offersFor($branch)->get($bp->product_id, collect()), $user) + [
            'description' => $bp->product->description,
            'branch' => ['id' => $branch->id, 'name' => $branch->name, 'store' => ['id' => $branch->store->id, 'name' => $branch->store->name]],
            // 2027-01-06: an `addon` group is optional extras, each taken once. Its rule is sent as
            // min 0, max = number of options, max_quantity 1, so older apps offer no counter either.
            'option_groups' => $bp->product->optionGroups->each(fn ($g) => $g->setRelation('options', $g->options->filter(fn ($o) => $branchOptions->has($o->id))->values()))
                ->reject(fn ($g) => $g->isAddon() && $g->options->isEmpty())->map(fn ($g) => [
                    'id' => $g->id, 'name' => $g->name, 'kind' => $g->kind, 'min_select' => $g->minimumChoices(), 'max_select' => $g->maximumChoices() ?? $g->options->count(),
                    'options' => $g->options->map(fn ($o) => [
                        'id' => $o->id, 'name' => $o->name, 'max_quantity' => $g->isAddon() ? 1 : $o->max_quantity,
                        'price_delta' => $this->present($this->displayAmount($branchOptions[$o->id]->price_delta_currency, $branchOptions[$o->id]->price_delta_amount, $branchOptions[$o->id]->price_delta, $branch->store, $user), $user),
                        'is_available' => (bool) $branchOptions[$o->id]->is_available && CatalogPrice::priceable($branchOptions[$o->id]->price_delta_currency, $branch->store),
                    ])->values(),
                ])->values(),
        ];
    }

    /**
     * 2026-12-31 — names are compared as SearchText writes them. Best match first (NameSearch::order),
     * then the store order of the customer's session. Spelling mistakes are only allowed when neither
     * list has a match.
     *
     * @return array{branches: Collection, products: Collection, totals: array{products: int, branches: int}}
     */
    public function search(User $user, string $term, int $limit = 20, ?string $sortSeed = null): array
    {
        ['branches' => $branches, 'products' => $products, 'totals' => $totals] = $this->searchQueries($user, $term, $sortSeed);

        return [
            'branches' => $this->searchedBranches($branches->limit($limit)->get()),
            'products' => $this->searchedProducts($products->limit($limit)->get(), $user),
            'totals' => $totals,
        ];
    }

    /** One list of the search, page by page. $type is `products` or `branches`. */
    public function searchPage(User $user, string $term, string $type, int $perPage, ?string $sortSeed = null): LengthAwarePaginator
    {
        $page = $this->searchQueries($user, $term, $sortSeed)[$type]->paginate($perPage);

        return $page->setCollection($type === 'branches' ? $this->searchedBranches($page->getCollection()) : $this->searchedProducts($page->getCollection(), $user));
    }

    /** @return array{branches: Builder, products: Builder, totals: array{products: int, branches: int}} */
    protected function searchQueries(User $user, string $term, ?string $sortSeed): array
    {
        $city = $this->deliveryCity($user);
        // Search keeps the customer's current session order (open first, chosen places, then fair).
        $seed = $sortSeed ?? StoreDisplayOrder::currentSeed($user->id);
        $open = $this->openSnapshot($user, $city, $seed, false);
        $names = NameSearch::for($term);
        foreach ([false, true] as $similar) {
            $branches = $this->namedBranches($this->branchQuery($city), $names, $seed, $open, $similar);
            $products = $this->namedProducts($city, $names, $seed, $open, $similar);
            $totals = [
                'products' => $products->toBase()->getCountForPagination(),
                'branches' => $branches->toBase()->getCountForPagination(),
            ];
            if (array_sum($totals) > 0) {
                break;
            }
        }

        return [
            'branches' => $branches->with(['store.categories', 'openingHours', 'hourExceptions' => fn ($q) => $q->where('ends_at', '>', now())]),
            'products' => $products->with(['product.categories', 'product.optionGroups', 'branch.store']),
            'totals' => $totals,
        ];
    }

    /** The branches of $eligible found by their own or their store's name; $similar allows spelling mistakes. */
    protected function namedBranches(Builder $eligible, NameSearch $names, ?string $seed, array $open, bool $similar = false): Builder
    {
        $columns = ['branches.search_text', 'display_store.search_text'];
        $query = $eligible->join('stores as display_store', 'display_store.id', '=', 'branches.store_id')->select('branches.*');
        if ($similar) {
            $rows = (clone $query)->toBase()->select(['branches.id', 'branches.search_text as branch_text', 'display_store.search_text as store_text'])->get()
                ->map(fn ($row) => (object) ['id' => $row->id, 'own' => $row->branch_text.$row->store_text, 'other' => null]);
            NameSearch::whereSimilar($query, 'branches.id', $names->similar($rows));
        } else {
            $names->order($names->where($query, $columns), $columns);
        }

        return StoreDisplayOrder::orderBy($query, $seed, $open, 'display_store', 'branches.id');
    }

    /** The products on sale in the city found by name; the store's name may complete it ("shawarma shami"). */
    protected function namedProducts(City $city, NameSearch $names, ?string $seed, array $open, bool $similar = false): Builder
    {
        $query = BranchProduct::query()->where('branch_products.is_available', true)
            ->whereIn('branch_products.branch_id', $this->branchQuery($city)->select('branches.id'))
            ->whereHas('product', fn ($p) => $p->where('is_active', true))
            ->join('products as named_product', 'named_product.id', '=', 'branch_products.product_id')
            ->join('stores as display_store', 'display_store.id', '=', 'named_product.store_id')
            ->select('branch_products.*');
        if ($similar) {
            $rows = (clone $query)->toBase()->select(['branch_products.id', 'named_product.search_text as own', 'display_store.search_text as other'])->get();
            NameSearch::whereSimilar($query, 'branch_products.id', $names->similar($rows));
        } else {
            $names->order($names->where($query, ['named_product.search_text'], ['display_store.search_text']), ['named_product.search_text']);
        }

        return StoreDisplayOrder::orderBy($query, $seed, $open, 'display_store', 'branch_products.branch_id')->orderBy('branch_products.id');
    }

    protected function searchedBranches(Collection $branches): Collection
    {
        return $branches->map(fn ($b) => $this->branchSummary($b))->values()->toBase();
    }

    protected function searchedProducts(Collection $products, User $user): Collection
    {
        $offers = Offer::query()->currentlyActive()->whereIn('store_id', $products->pluck('store_id')->unique())->whereNotNull('product_id')->get();

        return $products->map(fn ($bp) => $this->productSummary($bp, $offers->where('product_id', $bp->product_id)->filter(fn ($o) => $o->branch_id === null || $o->branch_id === $bp->branch_id), $user) + [
            'branch' => ['id' => $bp->branch->id, 'name' => $bp->branch->name, 'store' => ['id' => $bp->branch->store->id, 'name' => $bp->branch->store->name]],
        ])->values()->toBase();
    }

    /**
     * Featured products (backend-controlled: products.is_featured), ordered by
     * featured_sort_order then id. Only products sold and AVAILABLE at an
     * active branch of an active store in the customer's delivery city;
     * a product sold at several branches appears ONCE (its lowest branch
     * row id), so pagination counts products, not branch rows.
     */
    public function featuredProducts(User $user, int $perPage)
    {
        $city = $this->deliveryCity($user);
        $eligible = BranchProduct::query()->where('branch_products.is_available', true)
            ->whereIn('branch_products.branch_id', $this->branchQuery($city)->select('branches.id'))
            ->whereHas('product', fn ($p) => $p->where('is_active', true)->where('is_featured', true));
        $firstRows = (clone $eligible)->selectRaw('MIN(branch_products.id)')->groupBy('branch_products.product_id');

        $page = BranchProduct::query()->whereIn('branch_products.id', $firstRows)
            ->join('products', 'products.id', '=', 'branch_products.product_id')
            ->orderByRaw('products.featured_sort_order IS NULL')->orderBy('products.featured_sort_order')->orderBy('products.id')
            ->select('branch_products.*')
            ->with(['product.categories', 'product.optionGroups', 'branch.store', 'branch.openingHours',
                'branch.hourExceptions' => fn ($q) => $q->where('ends_at', '>', now())])
            ->paginate($perPage);

        $branches = $page->getCollection()->pluck('branch')->unique('id');
        $offers = Offer::query()->currentlyActive()->whereIn('store_id', $branches->pluck('store_id')->unique())->whereNotNull('product_id')->get();
        $page->setCollection($page->getCollection()->map(fn ($bp) => $this->productSummary($bp,
            $offers->where('product_id', $bp->product_id)->filter(fn ($o) => $o->store_id === $bp->branch->store_id && ($o->branch_id === null || $o->branch_id === $bp->branch_id)), $user) + [
                'is_featured' => true,
                'featured_sort_order' => $bp->product->featured_sort_order,
                'branch' => [
                    'id' => $bp->branch->id, 'name' => $bp->branch->name,
                    'is_open_now' => $this->hours->isOpenAt($bp->branch, now()),
                    'is_accepting_orders' => (bool) $bp->branch->is_accepting_orders,
                    'store' => ['id' => $bp->branch->store->id, 'name' => $bp->branch->store->name, 'logo_url' => $this->url($bp->branch->store->logo), 'logo_thumb_url' => $this->url($bp->branch->store->logo_thumb)],
                ],
            ]));

        return $page;
    }

    public function offers(User $user): Collection
    {
        $city = $this->deliveryCity($user);
        $branchIds = $this->branchQuery($city)->pluck('id');
        $storeIds = Branch::query()->whereIn('id', $branchIds)->distinct()->pluck('store_id');

        return Offer::query()->currentlyActive()->whereIn('store_id', $storeIds)
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhereIn('branch_id', $branchIds))
            ->with(['store', 'branch', 'product'])->orderBy('ends_at')->get()
            ->map(fn ($o) => [
                'id' => $o->id, 'name' => $o->name, 'discount_type' => $o->discount_type,
                'discount_value' => $o->discount_type === 'percent' ? (string) $o->discount_value : $this->price($o->discount_value, $user),
                'starts_at' => $o->starts_at->toIso8601String(), 'ends_at' => $o->ends_at?->toIso8601String(),
                'store' => ['id' => $o->store->id, 'name' => $o->store->name],
                'branch' => $o->branch ? ['id' => $o->branch->id, 'name' => $o->branch->name] : null,
                'product' => $o->product ? ['id' => $o->product->id, 'name' => $o->product->name, 'image_url' => $this->url($o->product->image), 'image_thumb_url' => $this->url($o->product->image_thumb)] : null,
            ])->values();
    }

    /** The branch row's store (its USD rate): eager-loaded by the listings, never cached across requests. */
    protected function storeOf(BranchProduct $bp): ?Store
    {
        if ($bp->relationLoaded('branch') && $bp->branch?->relationLoaded('store')) {
            return $bp->branch->store;
        }

        return $bp->loadMissing('store')->store;
    }

    /**
     * 2026-12-23: a branch price in the customer's display currency (stored
     * units) — the same resolver as checkout (CatalogPrice): original
     * currency × the store's own USD rate, or the legacy base price.
     * Null when the item cannot be priced (USD price, store rate missing).
     */
    public function displayAmount(?string $currency, mixed $amount, mixed $legacyBase, ?Store $store, ?User $user): ?BigDecimal
    {
        $this->default ??= Currency::query()->default()->first();
        $display = $this->displayCurrencies[$user?->id ?? 0] ??= CurrencyPolicy::displayCurrency($user);
        if (! $this->default || ! $display) {
            throw new BusinessRuleException(__('messages.customer.currency_not_payable'), 422);
        }
        if (! CatalogPrice::priceable($currency, $store)) {
            return null;
        }

        return CatalogPrice::inTarget($currency, $amount, $store, $display, $legacyBase,
            fn (string $base) => app(CurrencyConverter::class)->convert(BigDecimal::of($base), $this->default, $display));
    }

    /** A display-currency amount (stored units) as the API price object. */
    public function present(?BigDecimal $amount, ?User $user): array
    {
        $display = $this->displayCurrencies[$user?->id ?? 0] ??= CurrencyPolicy::displayCurrency($user);

        return ['amount' => $amount === null ? null : Denomination::presentString($amount, $display), 'currency' => $display?->code, 'display' => null];
    }

    /** Product card at a branch: branch price and current public offer. */
    public function productSummary(BranchProduct $bp, Collection $offers, ?User $user): array
    {
        $product = $bp->product;
        $store = $this->storeOf($bp);
        $price = $this->displayAmount($bp->price_currency, $bp->price_amount, $bp->price, $store, $user);
        $priceable = $price !== null;
        $price ??= BigDecimal::zero();
        $this->default ??= Currency::query()->default()->first();
        $display = $this->displayCurrencies[$user?->id ?? 0] ??= CurrencyPolicy::displayCurrency($user);
        $best = null;
        $bestDiscount = BigDecimal::zero();
        foreach ($priceable ? $offers : [] as $offer) {
            $discount = $offer->discount_type === 'percent'
                // Rounded like checkout (OrderPricingService::bestOffer): to the currency's stored decimals.
                ? Money::roundTo($price->multipliedBy((string) $offer->discount_value)->dividedBy(100, 8, RoundingMode::HALF_UP), (int) $display->decimals)
                // Fixed offers are stored in the accounting base: shown in the display currency.
                : app(CurrencyConverter::class)->convert(BigDecimal::of((string) $offer->discount_value), $this->default, $display);
            if ($discount->isGreaterThan($bestDiscount)) {
                [$best, $bestDiscount] = [$offer, $discount->isGreaterThan($price) ? $price : $discount];
            }
        }

        return [
            'id' => $product->id,
            'branch_product_id' => $bp->id,
            'name' => $product->name,
            'image_url' => $this->url($product->image),
            // 2026-12-24 (phase 5): ~400 px WebP for list cards; null when none exists yet.
            'image_thumb_url' => $this->url($product->image_thumb),
            'categories' => $product->categories->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values(),
            'price' => $this->present($priceable ? $price : null, $user),
            'offer' => $best ? ['id' => $best->id, 'name' => $best->name, 'price_after_offer' => $this->present($price->minus($bestDiscount), $user),
                // 2026-12-24 (phase 5, additive): the offer itself, same types as GET offers —
                // discount_type "percent" | "fixed"; discount_value: percent → string (e.g. "10"),
                // fixed → price object in the customer's display currency.
                'discount_type' => $best->discount_type,
                'discount_value' => $best->discount_type === 'percent' ? (string) BigDecimal::of((string) $best->discount_value)->stripTrailingZeros() : $this->price($best->discount_value, $user),
            ] : null,
            // An item whose USD price has no store rate cannot be ordered (never an invented rate).
            'is_available' => (bool) $bp->is_available && $priceable,
            // true: open the product to pick the required options before adding it to a cart.
            'requires_options' => $product->relationLoaded('optionGroups')
                ? $product->optionGroups->contains(fn ($g) => $g->is_active && ! $g->trashed() && $g->minimumChoices() > 0)
                : null,
        ];
    }

    /** @return Collection<int, Collection<int, Offer>> active product offers of the branch, keyed by product */
    public function offersFor(Branch $branch): Collection
    {
        return Offer::query()->currentlyActive()->where('store_id', $branch->store_id)->whereNotNull('product_id')
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))->get()->groupBy('product_id');
    }

    /** A catalog amount converted from the accounting base to the operational currency. */
    public function price(BigDecimal|string|null $amount, ?User $user): array
    {
        $this->default ??= Currency::query()->default()->first();
        $value = BigDecimal::of((string) ($amount ?? '0'));
        $display = $this->displayCurrencies[$user?->id ?? 0] ??= CurrencyPolicy::displayCurrency($user);
        if (! $this->default || ! $display) {
            throw new BusinessRuleException(__('messages.customer.currency_not_payable'), 422);
        }
        $converted = app(CurrencyConverter::class)->convert($value, $this->default, $display);

        return [
            // Stored SYP units (old) → displayed denomination (new), once.
            'amount' => Denomination::presentString($converted, $display),
            'currency' => $display->code,
            'display' => null,
        ];
    }

    public function url(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }
}
