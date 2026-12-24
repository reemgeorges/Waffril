<?php

namespace Tests\Feature\Performance;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Currency;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\StorePackage;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * 2026-12-24 (phase 5) — database query budgets for the package endpoints.
 *
 *  - GET branches/{id}/packages and GET carts must not grow by a fixed
 *    number of queries per package / package line (the N+1 found by the
 *    mobile integration tests).
 *  - The benchmark (WAFFRLI_BENCHMARK=1) prints the measured counts for the
 *    phase 5 report; it never runs in CI.
 */
class PackageQueryBudgetTest extends CustomerTestCase
{
    protected Branch $branch;

    /** @var list<int> */
    protected array $products = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $this->branch->store->forceFill(['usd_to_syp_rate' => '12000', 'restaurant_discount_percent' => 20])->save();
        $this->demoCustomer(6)->forceFill(['display_currency_id' => Currency::query()->where('code', 'SYP')->value('id')])->save();
    }

    /**
     * Synthetic products of the store, each available at the branch with
     * $groups option groups (the first one required) of two options each.
     *
     * @return list<int> product ids
     */
    protected function products(int $count, int $groups = 2): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $product = Product::query()->create(['store_id' => $this->branch->store_id, 'name' => ['en' => "Bench product {$i}", 'ar' => "منتج {$i}"], 'is_active' => true]);
            $bp = BranchProduct::query()->create(['branch_id' => $this->branch->id, 'product_id' => $product->id, 'price' => '1', 'price_currency' => 'SYP', 'price_amount' => (string) (10000 + $i * 100), 'is_available' => true]);
            for ($g = 0; $g < $groups; $g++) {
                $group = ProductOptionGroup::query()->create(['product_id' => $product->id, 'name' => ['en' => "Group {$g}", 'ar' => "مجموعة {$g}"], 'kind' => 'choice', 'min_select' => $g === 0 ? 1 : 0, 'max_select' => 1, 'is_active' => true]);
                foreach ([0, 1] as $o) {
                    $option = ProductOption::query()->create(['option_group_id' => $group->id, 'product_id' => $product->id, 'name' => ['en' => "Option {$g}.{$o}", 'ar' => "خيار {$g}.{$o}"], 'max_quantity' => 1, 'is_active' => true]);
                    BranchProductOption::query()->create(['branch_product_id' => $bp->id, 'product_option_id' => $option->id, 'price_delta' => '0', 'is_available' => true]);
                }
            }
            $ids[] = $product->id;
        }

        return $ids;
    }

    /** A fixed configuration for a synthetic product: the first option of its required group. */
    protected function fixedOptions(int $productId): array
    {
        $first = ProductOption::query()->where('product_id', $productId)->whereHas('group', fn ($q) => $q->where('min_select', '>', 0))->orderBy('id')->value('id');

        return $first ? [['id' => $first, 'quantity' => 1]] : [];
    }

    /** @param  list<int>  $productIds */
    protected function packages(int $count, array $productIds, string $currency = 'SYP'): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $package = StorePackage::query()->create(['store_id' => $this->branch->store_id, 'name' => ['en' => "Box {$i}", 'ar' => "صندوق {$i}"],
                'price_currency' => $currency, 'price_amount' => $currency === 'USD' ? '5' : '50000', 'is_active' => true, 'sort_order' => $i]);
            foreach ($productIds as $n => $productId) {
                $package->items()->create(['product_id' => $productId, 'quantity' => 1 + ($n % 2), 'is_free' => $n === 0, 'options' => $this->fixedOptions($productId)]);
            }
            $package->branches()->create(['branch_id' => $this->branch->id, 'is_available' => true, 'stock_quantity' => 500]);
            $ids[] = $package->id;
        }

        return $ids;
    }

    protected function queries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    protected function packagesEndpoint(string $token): int
    {
        return $this->queries(fn () => $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages")->assertOk());
    }

    protected function cartsEndpoint(string $token): int
    {
        return $this->queries(fn () => $this->api($token)->getJson('/api/v1/customer/carts')->assertOk());
    }

    protected function fillCart(string $token, array $packageIds): void
    {
        foreach ($packageIds as $id) {
            $this->api($token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $id, 'quantity' => 1])->assertOk();
        }
    }

    public function test_the_packages_endpoint_does_not_grow_per_package(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $components = $this->products(2);
        $this->packages(1, $components);
        $one = $this->packagesEndpoint($token);
        $this->packages(19, $components);
        $twenty = $this->packagesEndpoint($token);
        $this->packages(40, $this->products(5));
        $sixty = $this->packagesEndpoint($token);

        $this->assertLessThanOrEqual($one + 2, $twenty, "1 package: {$one} queries; 20 packages: {$twenty}.");
        $this->assertLessThanOrEqual($one + 2, $sixty, "1 package: {$one} queries; 60 packages (mixed sizes): {$sixty}.");
        $this->assertLessThanOrEqual(25, $sixty);
    }

    public function test_the_carts_endpoint_does_not_grow_per_package_line(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $ids = $this->packages(20, $this->products(2));
        $this->fillCart($token, [$ids[0]]);
        $one = $this->cartsEndpoint($token);
        $this->fillCart($token, array_slice($ids, 1));
        $twenty = $this->cartsEndpoint($token);

        $this->assertLessThanOrEqual($one + 3, $twenty, "1 package line: {$one} queries; 20 lines: {$twenty}.");
        $this->assertLessThanOrEqual(45, $twenty);
    }

    /** Measurements for the phase 5 report (WAFFRLI_BENCHMARK=1 WAFFRLI_BENCHMARK_OUT=/path.json). */
    public function test_benchmark(): void
    {
        if (! getenv('WAFFRLI_BENCHMARK')) {
            $this->markTestSkipped('Benchmark only (set WAFFRLI_BENCHMARK=1).');
        }
        $out = ['packages_endpoint' => [], 'packages_endpoint_shapes' => [], 'carts_endpoint' => []];
        $token = $this->loginCustomer($this->demoCustomer(6));

        // Packages endpoint: N packages of 2 products.
        $two = $this->products(2);
        $made = 0;
        foreach ([0, 1, 5, 10, 20, 40, 62, 100] as $n) {
            $this->packages($n - $made, $two);
            $made = $n;
            $out['packages_endpoint'][$n] = $this->packagesEndpoint($token);
        }
        StorePackage::query()->delete();

        // Shapes (20 packages each).
        $five = $this->products(5);
        $ten = $this->products(10, 3);
        foreach ([
            '2_products' => fn () => $this->packages(20, $two),
            '5_products' => fn () => $this->packages(20, $five),
            '10_products_3_groups' => fn () => $this->packages(20, $ten),
            'shared_components' => fn () => $this->packages(20, [$two[0], $five[0], $ten[0]]),
            'missing_usd_rate' => function () use ($two) {
                $this->packages(20, $two, 'USD');
                $this->branch->store->forceFill(['usd_to_syp_rate' => null])->save();
            },
            'unavailable_component' => function () use ($two) {
                $this->packages(20, $two);
                BranchProduct::query()->where('branch_id', $this->branch->id)->where('product_id', $two[1])->update(['is_available' => false]);
            },
            'out_of_stock' => function () use ($two) {
                $this->packages(20, $two);
                DB::table('store_package_branches')->update(['stock_quantity' => 0]);
            },
        ] as $shape => $build) {
            StorePackage::query()->delete();
            $this->branch->store->forceFill(['usd_to_syp_rate' => '12000'])->save();
            BranchProduct::query()->where('branch_id', $this->branch->id)->update(['is_available' => true]);
            $build();
            $out['packages_endpoint_shapes'][$shape] = $this->packagesEndpoint($token);
        }
        StorePackage::query()->delete();
        $this->branch->store->forceFill(['usd_to_syp_rate' => '12000'])->save();
        BranchProduct::query()->where('branch_id', $this->branch->id)->update(['is_available' => true]);

        // Carts endpoint: N package lines (2 products each).
        $ids = $this->packages(100, $two);
        $made = 0;
        foreach ([1, 5, 10, 20, 50, 100] as $n) {
            $this->fillCart($token, array_slice($ids, $made, $n - $made));
            $made = $n;
            $out['carts_endpoint'][$n] = $this->cartsEndpoint($token);
        }

        file_put_contents(getenv('WAFFRLI_BENCHMARK_OUT') ?: storage_path('logs/package-benchmark.json'), json_encode($out, JSON_PRETTY_PRINT));
        $this->assertTrue(true);
    }
}
