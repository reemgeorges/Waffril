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

/** Shared synthetic fixtures and query counting for the performance tests (no tests of its own). */
abstract class PerformanceTestCase extends CustomerTestCase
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
}
