<?php

namespace Tests\Feature\Customer;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchOpeningHour;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Currency;
use App\Models\Offer;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\StorePackage;
use App\Services\Catalog\StorePackageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 2026-12-29 — GET /api/v1/customer/packages: the packages of every restaurant
 * in the delivery city, and the additive price comparison and pictures.
 */
class RestaurantPackagesTest extends CustomerTestCase
{
    protected const URL = '/api/v1/customer/packages';

    protected string $token;

    protected Branch $mazzeh;

    protected Branch $oldCity;

    protected Branch $pizza;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00', 'Asia/Damascus'));
        config(['waffrli.currency.customer_currencies' => ['SYP'], 'waffrli.currency.operational_default' => 'SYP']); // as in production
        $this->token = $this->loginCustomer($this->demoCustomer(6)); // delivery city: Damascus
        $this->mazzeh = $this->branch('demo-shami-grill', 'Mazzeh branch');
        $this->oldCity = $this->branch('demo-shami-grill', 'Old City branch');
        $this->pizza = $this->branch('demo-pizza-roma', 'West Mazzeh branch');
    }

    protected function branch(string $store, string $name): Branch
    {
        return Branch::query()->whereHas('store', fn ($q) => $q->where('slug', $store))->where('name->en', $name)->with('store')->firstOrFail();
    }

    protected function product(Branch $branch, string $price = '10000', array $attributes = []): Product
    {
        $product = Product::query()->create($attributes + ['store_id' => $branch->store_id, 'name' => ['en' => 'Item', 'ar' => 'صنف'], 'is_active' => true]);
        $this->sell($product, $branch, $price);

        return $product;
    }

    protected function sell(Product $product, Branch $branch, string $price = '10000', string $currency = 'SYP'): BranchProduct
    {
        return BranchProduct::query()->create(['branch_id' => $branch->id, 'product_id' => $product->id, 'price' => '1', 'price_currency' => $currency, 'price_amount' => $price, 'is_available' => true]);
    }

    /** @param  list<Branch>  $branches  @param  list<Product>|null  $products */
    protected function package(array $branches, ?array $products = null, array $attributes = []): StorePackage
    {
        $package = StorePackage::query()->create($attributes + ['store_id' => $branches[0]->store_id, 'name' => ['en' => 'Box', 'ar' => 'صندوق'],
            'price_currency' => 'SYP', 'price_amount' => '15000', 'is_active' => true, 'sort_order' => 0]);
        if ($products === null) {
            $products = [$this->product($branches[0])];
            foreach (array_slice($branches, 1) as $branch) {
                $this->sell($products[0], $branch);
            }
        }
        foreach ($products as $product) {
            $package->items()->create(['product_id' => $product->id, 'quantity' => 1]);
        }
        foreach ($branches as $branch) {
            $package->branches()->create(['branch_id' => $branch->id, 'is_available' => true]);
        }

        return $package;
    }

    protected function close(Branch $branch): void
    {
        BranchOpeningHour::query()->where('branch_id', $branch->id)->delete();
    }

    protected function fetch(string $query = ''): array
    {
        return $this->api($this->token)->getJson(self::URL.$query)->assertOk()->json('data');
    }

    /** @return list<int> */
    protected function ids(string $query = ''): array
    {
        return array_column($this->fetch($query)['packages'], 'id');
    }

    public function test_the_answer_has_the_documented_shape(): void
    {
        $package = $this->package([$this->mazzeh]);
        $data = $this->fetch();

        $this->assertSame(['packages', 'pagination', 'stores'], collect($data)->keys()->sort()->values()->all());
        $this->assertSame(['current_page' => 1, 'per_page' => 20, 'total' => 1, 'last_page' => 1], $data['pagination']);
        $store = ['id' => $this->mazzeh->store_id, 'name' => 'Shami Grill'];
        $this->assertSame($store, array_intersect_key($data['stores'][0], $store));
        $this->assertSame(['id', 'name', 'logo_url', 'logo_thumb_url'], array_keys($data['stores'][0]));
        $row = $data['packages'][0];
        $this->assertSame([$package->id, 'package', true, null, null], [$row['id'], $row['kind'], $row['is_available'], $row['unavailable_reason'], $row['stock_left']]);
        $this->assertSame(['amount' => '150.00', 'currency' => 'SYP', 'display' => null], $row['price']);
        $this->assertSame(['id' => $this->mazzeh->id, 'name' => 'Mazzeh branch', 'is_open_now' => true, 'is_accepting_orders' => true, 'store' => $data['stores'][0]], $row['branch']);
        // The same entry as the branch list, plus the branch.
        $inBranch = $this->api($this->token)->getJson("/api/v1/customer/branches/{$this->mazzeh->id}/packages")->assertOk()->json('data.packages.0');
        $this->assertSame($inBranch, array_diff_key($row, ['branch' => 1]));
    }

    public function test_it_needs_a_customer_and_a_delivery_address(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson(self::URL, ['Authorization' => ''])->assertUnauthorized();
        $this->demoCustomer(6)->addresses()->update(['is_default' => false]);
        $this->api($this->token)->getJson(self::URL)->assertStatus(409)->assertJsonPath('error_code', 'delivery_address_required');
    }

    public function test_only_restaurants_of_the_delivery_city_are_listed(): void
    {
        $listed = $this->package([$this->mazzeh]);
        $bakery = $this->package([$this->branch('demo-golden-bakery', 'Salhiyeh branch')]); // bakery AND restaurant
        $this->package([$this->branch('demo-shifa-pharmacy', 'Mazzeh branch')]);
        $this->package([$this->branch('demo-fresh-market', 'Shaalan branch')]);
        $this->package([$this->branch('demo-shami-grill', 'Aleppo branch')]);
        $this->assertSame([$listed->id, $bakery->id], $this->ids());

        // The classification is the store's categories, by the configured slugs.
        config(['waffrli.restaurant_category_slugs' => ['demo-bakeries']]);
        $this->assertSame([$bakery->id], $this->ids());
        config(['waffrli.restaurant_category_slugs' => []]);
        $this->assertSame([], $this->ids());
        $this->assertSame([], $this->fetch()['stores']);
    }

    public function test_the_default_classification_covers_dashboard_demo_and_hama_restaurants(): void
    {
        $slugs = config('waffrli.restaurant_category_slugs');
        $hama = array_column(json_decode(file_get_contents(database_path('seeders/Real/data/hama/catalog.json')), true)['store_categories'], 'slug');
        // Everything but supermarkets and pharmacies (owner decision: sweets, bakeries and cafés count).
        $this->assertSame(['hama-supermarkets', 'hama-pharmacies'], array_values(array_diff($hama, $slugs)));
        $this->assertContains('restaurants', $slugs);
        $this->assertTrue(StoreCategory::query()->whereIn('slug', $slugs)->exists());
    }

    public function test_inactive_stores_branches_and_packages_are_left_out(): void
    {
        $grill = $this->package([$this->mazzeh]);
        $pizza = $this->package([$this->pizza]);
        $this->package([$this->mazzeh], attributes: ['is_active' => false]);
        $this->package([$this->mazzeh])->delete();
        $this->package([$this->mazzeh])->branches()->update(['is_available' => false]);
        $this->assertSame([$grill->id, $pizza->id], $this->ids());

        $this->mazzeh->forceFill(['is_active' => false])->save();
        $this->assertSame([$pizza->id], $this->ids());
        Store::query()->whereKey($this->pizza->store_id)->update(['is_active' => false]);
        $this->assertSame([], $this->ids());
    }

    /** Every reason of StorePackageService::unavailableReason(), applied before pagination. */
    public function test_a_package_that_cannot_be_ordered_never_takes_a_place(): void
    {
        $good = $this->package([$this->mazzeh]);
        $noItems = $this->package([$this->mazzeh], []);
        $offSale = $this->package([$this->mazzeh]);
        BranchProduct::query()->where('product_id', $offSale->items()->value('product_id'))->update(['is_available' => false]);
        $inactive = $this->package([$this->mazzeh]);
        Product::query()->whereKey($inactive->items()->value('product_id'))->update(['is_active' => false]);
        $deleted = $this->package([$this->mazzeh]);
        Product::query()->whereKey($deleted->items()->value('product_id'))->delete();
        $notSold = $this->package([$this->mazzeh], [Product::query()->create(['store_id' => $this->mazzeh->store_id, 'name' => ['en' => 'Unsold', 'ar' => 'غير مباع'], 'is_active' => true])]);
        $otherStore = $this->package([$this->mazzeh], [$this->product($this->pizza)]);
        $dollars = $this->package([$this->pizza], attributes: ['price_currency' => 'USD', 'price_amount' => '2']);
        Store::query()->whereKey($this->pizza->store_id)->update(['usd_to_syp_rate' => null]);

        // Options: a fixed one that is off at the branch, one over its limit, a required group with no choice, and a valid one.
        [$optionOff, $overLimit, $noChoice, $valid] = array_map(fn () => $this->withOptions(), range(1, 4));
        BranchProductOption::query()->where('product_option_id', $optionOff[1]->id)->update(['is_available' => false]);
        $overLimit[0]->items()->update(['options' => json_encode([['id' => $overLimit[1]->id, 'quantity' => 5]])]);
        $noChoice[0]->items()->update(['options' => null]);

        $data = $this->fetch('?per_page=1');
        $this->assertSame(['current_page' => 1, 'per_page' => 1, 'total' => 2, 'last_page' => 2], $data['pagination']);
        $this->assertSame([$good->id, $valid[0]->id], $this->ids());
        $this->assertSame([$this->mazzeh->store_id], array_column($data['stores'], 'id'));

        // The service agrees on every one of them.
        foreach (StorePackage::query()->get() as $package) {
            $branch = Branch::query()->with('store')->findOrFail($package->branches()->value('branch_id'));
            $this->assertSame(in_array($package->id, [$good->id, $valid[0]->id], true), app(StorePackageService::class)->unavailableReason($package, $branch) === null, "package {$package->id}");
        }
        $this->assertCount(12, StorePackage::query()->get(), "{$noItems->id} {$notSold->id} {$otherStore->id} {$dollars->id}");

        // A rate makes the dollar package orderable.
        Store::query()->whereKey($this->pizza->store_id)->update(['usd_to_syp_rate' => '12000']);
        $this->assertSame('240.00', collect($this->fetch()['packages'])->firstWhere('id', $dollars->id)['price']['amount']);
    }

    /** @return array{0: StorePackage, 1: ProductOption} a package whose product has a required group, with its option chosen */
    protected function withOptions(array $branches = [], string $delta = '2000'): array
    {
        $branches = $branches ?: [$this->mazzeh];
        $product = $this->product($branches[0]);
        foreach (array_slice($branches, 1) as $branch) {
            $this->sell($product, $branch);
        }
        $group = ProductOptionGroup::query()->create(['product_id' => $product->id, 'name' => ['en' => 'Size', 'ar' => 'الحجم'], 'kind' => 'choice', 'min_select' => 1, 'max_select' => 1, 'is_active' => true]);
        $option = ProductOption::query()->create(['option_group_id' => $group->id, 'product_id' => $product->id, 'name' => ['en' => 'Large', 'ar' => 'كبير'], 'max_quantity' => 2, 'is_active' => true]);
        foreach (BranchProduct::query()->where('product_id', $product->id)->get() as $bp) {
            BranchProductOption::query()->create(['branch_product_id' => $bp->id, 'product_option_id' => $option->id, 'price_delta' => '0', 'price_delta_currency' => 'SYP', 'price_delta_amount' => $delta, 'is_available' => true]);
        }
        $package = $this->package($branches, []);
        $package->items()->create(['product_id' => $product->id, 'quantity' => 2, 'options' => [['id' => $option->id, 'quantity' => 1]]]);

        return [$package, $option];
    }

    public function test_a_package_of_several_branches_appears_once_at_an_open_branch(): void
    {
        $package = $this->package([$this->mazzeh, $this->oldCity]);
        [$optioned, $option] = $this->withOptions([$this->mazzeh, $this->oldCity]);
        $at = fn () => collect($this->fetch()['packages'])->map(fn ($p) => [$p['id'], $p['branch']['id'], $p['branch']['is_open_now']])->all();
        $this->assertSame([[$package->id, $this->mazzeh->id, true], [$optioned->id, $this->mazzeh->id, true]], $at());

        $this->close($this->mazzeh);
        $this->assertSame([[$package->id, $this->oldCity->id, true], [$optioned->id, $this->oldCity->id, true]], $at());
        // Not orderable at the open branch: shown at the other one, closed.
        BranchProductOption::query()->where('product_option_id', $option->id)
            ->whereIn('branch_product_id', BranchProduct::query()->where('branch_id', $this->oldCity->id)->select('id'))->update(['is_available' => false]);
        $this->assertSame([[$package->id, $this->oldCity->id, true], [$optioned->id, $this->mazzeh->id, false]], $at());
        $this->assertSame(2, $this->fetch()['pagination']['total']);
    }

    public function test_the_order_is_fixed_across_pages_with_open_restaurants_first(): void
    {
        $closed = $this->package([$this->pizza], attributes: ['sort_order' => 0]);
        $second = $this->package([$this->mazzeh], attributes: ['sort_order' => 2]);
        $first = $this->package([$this->oldCity], attributes: ['sort_order' => 1]);
        $third = $this->package([$this->mazzeh], attributes: ['sort_order' => 2]);
        $this->close($this->pizza);

        $expected = [$first->id, $second->id, $third->id, $closed->id];
        $this->assertSame($expected, $this->ids());
        $this->assertSame($expected, [...$this->ids('?per_page=3&page=1'), ...$this->ids('?per_page=3&page=2')]);
        $this->assertSame([], $this->ids('?per_page=3&page=3'));
        // The page size follows the catalog's limits.
        $this->assertSame(50, $this->fetch('?per_page=500')['pagination']['per_page']);
    }

    public function test_one_restaurant_can_be_chosen_and_the_filter_list_stays(): void
    {
        $this->package([$this->mazzeh]);
        $pizza = $this->package([$this->pizza]);
        $all = $this->fetch()['stores'];
        $this->assertEqualsCanonicalizing([$this->mazzeh->store_id, $this->pizza->store_id], array_column($all, 'id'));

        $data = $this->fetch("?store_id={$this->pizza->store_id}&per_page=1");
        $this->assertSame([$pizza->id], array_column($data['packages'], 'id'));
        $this->assertSame(1, $data['pagination']['total']);
        $this->assertSame($all, $data['stores']);
        $this->assertSame($all, $this->fetch('?page=9')['stores']);
        // Not a restaurant of this list: an empty page, not an error.
        $this->assertSame([], $this->ids('?store_id=999999'));
        $this->api($this->token)->getJson(self::URL.'?store_id=abc')->assertStatus(422);
    }

    public function test_the_separate_price_and_the_saving_are_real_or_absent(): void
    {
        // 2 × (10,000 + 2,000 option) + 1 × 5,000 free item = 29,000; sold at 20,000.
        [$package] = $this->withOptions();
        $free = $this->product($this->mazzeh, '5000');
        $package->items()->create(['product_id' => $free->id, 'quantity' => 1, 'is_free' => true]);
        $package->forceFill(['price_amount' => '20000'])->save();
        $fields = function () use ($package): array {
            $row = $this->fetch()['packages'][0];
            $detail = $this->api($this->token)->getJson("/api/v1/customer/branches/{$this->mazzeh->id}/packages/{$package->id}")->assertOk()->json('data.package');
            $keys = array_flip(['original_price', 'savings_amount', 'savings_percent']);
            $this->assertSame(array_intersect_key($row, $keys), array_intersect_key($detail, $keys));

            return [$row['original_price']['amount'] ?? null, $row['savings_amount']['amount'] ?? null, $row['savings_percent']];
        };
        $this->assertSame(['290.00', '90.00', '31'], $fields()); // 31.03 %, rounded down
        $none = [null, null, null];

        // Never below or equal to the package price.
        $package->forceFill(['price_amount' => '29000'])->save();
        $this->assertSame($none, $fields());
        $package->forceFill(['price_amount' => '28900'])->save();
        $this->assertSame(['290.00', '1.00', null], $fields()); // less than 1 %

        // A dollar item follows the store's rate.
        $package->forceFill(['price_amount' => '20000'])->save();
        Store::query()->whereKey($this->mazzeh->store_id)->update(['usd_to_syp_rate' => '12000']);
        BranchProduct::query()->where('product_id', $free->id)->update(['price_currency' => 'USD', 'price_amount' => '1']);
        $this->assertSame(['360.00', '160.00', '44'], $fields());
        // Without a rate that item has no price, so there is nothing to compare with.
        Store::query()->whereKey($this->mazzeh->store_id)->update(['usd_to_syp_rate' => null]);
        $this->assertSame($none, $fields());
        BranchProduct::query()->where('product_id', $free->id)->update(['price_currency' => 'SYP', 'price_amount' => '5000']);
        $this->assertSame('31', $fields()[2]);

        // A running public offer lowers the separate price: no claim is made.
        $offer = Offer::query()->create(['store_id' => $this->mazzeh->store_id, 'product_id' => $free->id, 'name' => ['en' => 'Deal', 'ar' => 'عرض'],
            'discount_type' => 'percent', 'discount_value' => '10', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'is_active' => true, 'created_by_admin_id' => Admin::query()->value('id')]);
        $this->assertSame($none, $fields());
        $offer->forceFill(['ends_at' => now()->subHour()])->save();
        $this->assertSame('31', $fields()[2]);
    }

    public function test_no_comparison_is_made_in_a_converted_currency(): void
    {
        config(['waffrli.currency.customer_currencies' => ['USD', 'SYP']]);
        $this->demoCustomer(6)->forceFill(['display_currency_id' => Currency::query()->where('code', 'USD')->value('id')])->save();
        $this->package([$this->mazzeh], attributes: ['price_amount' => '1300']); // the item alone costs 10,000
        $row = $this->fetch()['packages'][0];
        $this->assertSame(['0.10', 'USD'], [$row['price']['amount'], $row['price']['currency']]);
        $this->assertSame([null, null, null], [$row['original_price'], $row['savings_amount'], $row['savings_percent']]);
    }

    public function test_the_pictures_of_the_contents_are_sent(): void
    {
        $product = $this->product($this->mazzeh);
        $product->forceFill(['image' => 'products/wrap.webp', 'image_thumb' => 'products/wrap_thumb.webp'])->saveQuietly();
        $package = $this->package([$this->mazzeh], [$product, $this->product($this->mazzeh)]);
        $contents = $this->fetch()['packages'][0]['contents'];
        $this->assertStringEndsWith('products/wrap.webp', $contents[0]['image_url']);
        $this->assertStringEndsWith('products/wrap_thumb.webp', $contents[0]['image_thumb_url']);
        $this->assertSame([null, null], [$contents[1]['image_url'], $contents[1]['image_thumb_url']]);
        $this->assertSame($contents, $this->api($this->token)->getJson("/api/v1/customer/branches/{$this->mazzeh->id}/packages/{$package->id}")->json('data.package.contents'));
    }

    public function test_the_listed_package_can_be_added_to_the_cart_at_its_price(): void
    {
        $this->package([$this->mazzeh]);
        $row = $this->fetch()['packages'][0];
        $this->api($this->token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $row['branch']['id'], 'package_id' => $row['id'], 'quantity' => 1])->assertOk();
        $line = $this->api($this->token)->getJson('/api/v1/customer/carts')->assertOk()->json('data.carts.0.packages.0');
        $this->assertSame($row['price']['amount'], $line['unit_price']);
        // The cart's contents keep their shape.
        $this->assertSame(['product_id', 'name', 'quantity', 'is_free', 'options'], array_keys($line['contents'][0]));
    }

    public function test_the_number_of_queries_does_not_follow_packages_components_or_branches(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->fetch('?per_page=50');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->withOptions();
        $this->package([$this->mazzeh]);
        $few = $count();
        foreach ([$this->mazzeh, $this->oldCity, $this->pizza, $this->branch('demo-golden-bakery', 'Salhiyeh branch')] as $branch) {
            for ($i = 0; $i < 5; $i++) {
                $this->withOptions([$branch]);
                // Prices of before 2026-12-23 (base currency) go through the converter.
                $legacy = $this->product($branch);
                BranchProduct::query()->where('product_id', $legacy->id)->update(['price_currency' => null, 'price_amount' => null, 'price' => '3']);
                $this->package([$branch], [$legacy, $this->product($branch), $this->product($branch)]);
            }
        }
        $many = $count();
        $this->assertCount(42, $this->ids('?per_page=50'));
        $this->assertLessThanOrEqual($few, $many, "2 packages of 1 branch: {$few} queries; 42 of 4 branches: {$many}.");
        $this->assertLessThanOrEqual(40, $many);
    }
}
