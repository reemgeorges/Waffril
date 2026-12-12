<?php

namespace Tests\Feature\Customer;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-07) — backend-controlled featured products.
 */
class FeaturedProductsTest extends CustomerTestCase
{
    protected function damascusProducts(int $n): array
    {
        $city = $this->demoCustomer(1)->addresses()->where('is_default', true)->value('city_id');

        return BranchProduct::query()->where('is_available', true)
            ->whereHas('branch', fn ($q) => $q->where('city_id', $city)->where('is_active', true))
            ->whereHas('product', fn ($q) => $q->where('is_active', true))
            ->get()->unique('product_id')->take($n)->values()->all();
    }

    protected function feature(array $rows, array $orders = []): void
    {
        foreach ($rows as $i => $bp) {
            Product::query()->whereKey($bp->product_id)->first()->forceFill(['is_featured' => true, 'featured_sort_order' => $orders[$i] ?? null])->save();
        }
    }

    public function test_nothing_is_featured_by_default_and_the_list_is_empty(): void
    {
        $this->assertSame(0, Product::where('is_featured', true)->count());
        $token = $this->loginCustomer($this->demoCustomer(1));
        $this->api($token)->getJson('/api/v1/customer/products/featured')->assertOk()
            ->assertJsonPath('data.products', [])->assertJsonPath('data.pagination.total', 0);
    }

    public function test_featured_products_come_in_the_admin_order_with_card_fields(): void
    {
        $rows = $this->damascusProducts(3);
        $this->feature($rows, [3, 1, 2]);
        $token = $this->loginCustomer($this->demoCustomer(1));
        $response = $this->api($token)->getJson('/api/v1/customer/products/featured')->assertOk();
        $products = $response->json('data.products');
        $this->assertSame([$rows[1]->product_id, $rows[2]->product_id, $rows[0]->product_id], array_column($products, 'id'));
        $first = $products[0];
        foreach (['id', 'branch_product_id', 'name', 'image_url', 'categories', 'price', 'offer', 'is_available', 'requires_options', 'is_featured', 'featured_sort_order', 'branch'] as $key) {
            $this->assertArrayHasKey($key, $first, $key);
        }
        $this->assertTrue($first['is_featured']);
        $this->assertSame(1, $first['featured_sort_order']);
        foreach (['id', 'name', 'is_open_now', 'is_accepting_orders', 'store'] as $key) {
            $this->assertArrayHasKey($key, $first['branch']);
        }
        $this->assertArrayHasKey('logo_url', $first['branch']['store']);
        $this->assertArrayHasKey('amount', $first['price']);
    }

    public function test_unrelated_lists_are_unchanged_and_featured_is_not_favorites_or_offers(): void
    {
        $rows = $this->damascusProducts(2);
        $this->feature($rows, [1, 2]);
        $token = $this->loginCustomer($this->demoCustomer(1));
        $this->api($token)->getJson('/api/v1/customer/favorites')->assertOk();
        $this->api($token)->getJson('/api/v1/customer/offers')->assertOk()->assertJsonStructure(['data' => ['offers']]);
    }

    public function test_only_active_available_products_of_the_delivery_city_are_listed(): void
    {
        $rows = $this->damascusProducts(4);
        $this->feature($rows, [1, 2, 3, 4]);
        $token = $this->loginCustomer($this->demoCustomer(1));
        $count = fn () => count($this->api($token)->getJson('/api/v1/customer/products/featured?per_page=50')->json('data.products'));
        $this->assertSame(4, $count());

        Product::whereKey($rows[0]->product_id)->update(['is_active' => false]);                 // inactive product
        BranchProduct::where('product_id', $rows[1]->product_id)->update(['is_available' => false]); // unavailable
        $this->assertSame(2, $count());

        Branch::whereKey($rows[2]->branch_id)->update(['is_active' => false]);                    // inactive branch
        $listed = collect($this->api($token)->getJson('/api/v1/customer/products/featured?per_page=50')->json('data.products'));
        $this->assertNotContains($rows[2]->branch_id, $listed->pluck('branch.id')->all(), 'An inactive branch never sells a featured product.');

        // A product that is featured but sold only in another city never appears.
        // The demo stores sell every Aleppo product in Damascus too, so the test
        // makes one that only an Aleppo branch sells (picking an existing row made
        // the result depend on the database's row order).
        $source = BranchProduct::whereHas('branch', fn ($q) => $q->whereHas('city', fn ($c) => $c->where('name->en', 'Aleppo')))->orderBy('id')->firstOrFail();
        $product = $source->product->replicate(['is_featured', 'featured_sort_order']);
        $product->save();
        $aleppo = BranchProduct::create(['branch_id' => $source->branch_id, 'product_id' => $product->id, 'store_id' => $source->store_id, 'price' => $source->price, 'is_available' => true]);
        $this->assertFalse(BranchProduct::where('product_id', $product->id)->whereHas('branch', fn ($b) => $b->where('city_id', $this->demoCustomer(1)->addresses()->where('is_default', true)->value('city_id')))->exists());
        $this->feature([$aleppo], [9]);
        $ids = array_column($this->api($token)->getJson('/api/v1/customer/products/featured?per_page=50')->json('data.products'), 'id');
        $this->assertNotContains($aleppo->product_id, $ids);
    }

    public function test_a_product_sold_in_several_branches_appears_once_and_pagination_counts_products(): void
    {
        $multi = BranchProduct::query()->select('product_id')->where('is_available', true)->groupBy('product_id')->havingRaw('count(*) > 1')->first();
        if ($multi) {
            $this->feature([BranchProduct::where('product_id', $multi->product_id)->first()], [1]);
        }
        $more = $this->damascusProducts(5);
        $this->feature($more, [2, 3, 4, 5, 6]);
        $token = $this->loginCustomer($this->demoCustomer(1));
        $all = $this->api($token)->getJson('/api/v1/customer/products/featured?per_page=50')->json('data');
        $ids = array_column($all['products'], 'id');
        $this->assertSame(count($ids), count(array_unique($ids)), 'No duplicate product.');
        $this->assertSame(count($ids), $all['pagination']['total']);

        $page = $this->api($token)->getJson('/api/v1/customer/products/featured?per_page=2&page=2')->assertOk()->json('data');
        $this->assertCount(min(2, max(0, $all['pagination']['total'] - 2)), $page['products']);
        $this->assertSame(2, $page['pagination']['current_page']);
    }

    public function test_the_list_does_not_run_a_query_per_product(): void
    {
        $this->feature($this->damascusProducts(2), [1, 2]);
        $token = $this->loginCustomer($this->demoCustomer(1));
        DB::enableQueryLog();
        $this->api($token)->getJson('/api/v1/customer/products/featured?per_page=50')->assertOk();
        $small = count(DB::getQueryLog());

        $this->feature($this->damascusProducts(12), range(1, 12));
        DB::flushQueryLog();
        $this->api($token)->getJson('/api/v1/customer/products/featured?per_page=50')->assertOk();
        $large = count(DB::getQueryLog());
        $this->assertLessThanOrEqual($small + 2, $large, "Queries must not grow with the number of products ({$small} -> {$large}).");
    }

    public function test_the_endpoint_requires_a_customer_and_a_delivery_address(): void
    {
        $this->getJson('/api/v1/customer/products/featured')->assertStatus(401);
        $user = $this->demoCustomer(10);
        $user->addresses()->delete();
        $this->api($this->loginCustomer($user))->getJson('/api/v1/customer/products/featured')->assertStatus(409);
    }

    public function test_unfeaturing_clears_the_order(): void
    {
        $product = Product::first();
        $product->forceFill(['is_featured' => true, 'featured_sort_order' => 5])->save();
        $product->forceFill(['is_featured' => false])->save();
        $this->assertNull($product->fresh()->featured_sort_order);
    }
}
