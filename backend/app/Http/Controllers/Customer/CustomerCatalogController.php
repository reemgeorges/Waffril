<?php

namespace App\Http\Controllers\Customer;

use App\Services\Customer\CustomerCatalogService;
use App\Services\Customer\CustomerPackageService;
use App\Support\Catalog\StoreDisplayOrder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/** WAFFRLI customer API (2026-11-03) — browsing limited to the delivery city. */
class CustomerCatalogController extends CustomerController
{
    public function __construct(protected CustomerCatalogService $catalog) {}

    public function storeCategories()
    {
        return $this->respond(fn () => ['store_categories' => $this->catalog->storeCategories()]);
    }

    public function productCategories()
    {
        return $this->respond(fn () => ['categories' => $this->catalog->productCategories()]);
    }

    public function branches(Request $request)
    {
        return $this->respond(function () use ($request) {
            $request->validate(['sort_seed' => StoreDisplayOrder::SEED_RULE]);
            $customer = $this->customer($request);
            // 2026-12-20: fair order — a new seed per session (page 1 without a seed), echoed back
            // so the app pages with it; the same seed is stable across pages.
            $pageNumber = max(1, (int) $request->query('page', 1));
            $seed = StoreDisplayOrder::sessionSeed($customer->id, $request->query('sort_seed'), $pageNumber);
            // 2026-12-23: open stores first, then closed; random within each group (same seed).
            $page = $this->catalog->branches($customer, ['sort_seed' => $seed, 'page' => $pageNumber] + $request->only(['store_category_id', 'search']), $this->perPage($request));

            return $this->paginated($page, 'branches', fn ($row) => $row) + ['sort_seed' => $seed];
        });
    }

    public function branch(Request $request, string $branch)
    {
        return $this->respond(fn () => ['branch' => $this->catalog->branchDetail($this->customer($request), $branch)]);
    }

    public function branchProducts(Request $request, string $branch)
    {
        return $this->respond(function () use ($request, $branch) {
            $page = $this->catalog->branchProducts($this->customer($request), $branch, [
                'category_id' => $request->query('category_id'), 'search' => $request->query('search'),
                'include_unavailable' => $request->boolean('include_unavailable'),
            ], $this->perPage($request, 30));

            return $this->paginated($page, 'products', fn ($row) => $row);
        });
    }

    public function product(Request $request, string $branch, string $product)
    {
        return $this->respond(fn () => ['product' => $this->catalog->productDetail($this->customer($request), $branch, $product)]);
    }

    /** 2026-12-23: the store packages (bundles) offered at a branch. */
    public function packages(Request $request, string $branch)
    {
        return $this->respond(fn () => ['packages' => app(CustomerPackageService::class)->forBranch($this->customer($request), $branch)]);
    }

    public function package(Request $request, string $branch, string $package)
    {
        return $this->respond(fn () => ['package' => app(CustomerPackageService::class)->show($this->customer($request), $branch, $package)]);
    }

    /** 2026-12-29: the packages of every restaurant in the delivery city, with the restaurants for the filter. */
    public function restaurantPackages(Request $request)
    {
        return $this->respond(function () use ($request) {
            $request->validate(['store_id' => ['nullable', 'integer', 'min:1']]);
            $storeId = $request->query('store_id');
            [$page, $stores] = app(CustomerPackageService::class)->forCity($this->customer($request), $storeId === null ? null : (int) $storeId, $this->perPage($request));

            return $this->paginated($page, 'packages', fn ($row) => $row) + ['stores' => $stores];
        });
    }

    public function search(Request $request)
    {
        return $this->respond(function () use ($request) {
            // 2026-12-31: `type` pages one list; without it the answer is both lists (first 20) and their totals.
            $request->validate(['sort_seed' => StoreDisplayOrder::SEED_RULE, 'type' => ['nullable', 'string', 'in:products,branches']]);
            $term = trim((string) $request->query('q'));
            $type = $request->query('type');
            $tooShort = mb_strlen($term) < 2;
            $term = mb_substr($term, 0, 60);
            if ($type !== null && $type !== '') {
                $page = $tooShort
                    ? new LengthAwarePaginator([], 0, $this->perPage($request))
                    : $this->catalog->searchPage($this->customer($request), $term, $type, $this->perPage($request), $request->query('sort_seed'));

                return $this->paginated($page, $type, fn ($row) => $row);
            }
            if ($tooShort) {
                return ['branches' => [], 'products' => [], 'totals' => ['products' => 0, 'branches' => 0]];
            }

            return $this->catalog->search($this->customer($request), $term, 20, $request->query('sort_seed'));
        });
    }

    public function featuredProducts(Request $request)
    {
        return $this->respond(function () use ($request) {
            $page = $this->catalog->featuredProducts($this->customer($request), $this->perPage($request, 20));

            return $this->paginated($page, 'products', fn ($row) => $row);
        });
    }

    public function offers(Request $request)
    {
        return $this->respond(fn () => ['offers' => $this->catalog->offers($this->customer($request))]);
    }
}
