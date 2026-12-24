<?php

namespace Tests\Feature\Performance;

use App\Models\BranchProduct;
use App\Models\StorePackage;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-24 (phase 5) — database query budgets for the package endpoints.
 *
 *  - GET branches/{id}/packages and GET carts must not grow by a fixed
 *    number of queries per package / package line (the N+1 found by the
 *    mobile integration tests).
 *  - The benchmark (WAFFRLI_BENCHMARK=1) prints the measured counts for the
 *    phase 5 report; it never runs in CI.
 */
class PackageQueryBudgetTest extends PerformanceTestCase
{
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
