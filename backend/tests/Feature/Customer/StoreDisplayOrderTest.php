<?php

namespace Tests\Feature\Customer;

use App\Models\Branch;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\User;
use App\Services\Customer\CustomerCatalogService;
use App\Support\Catalog\StoreDisplayOrder;

/**
 * WAFFRLI (2026-12-14) — mixed fixed and seeded store order on the customer
 * branch listing (Home suggested stores, category listing, store list) and
 * search: positive sort_order first ascending, then 0/NULL stores in an order
 * fixed by `sort_seed`, stable across pages.
 */
class StoreDisplayOrderTest extends CustomerTestCase
{
    protected User $user;

    protected string $token;

    protected StoreCategory $category;

    /** @var array<string, int> branch id by fixture key */
    protected array $branch = [];

    protected int $total = 13;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->demoCustomer(1);
        $this->token = $this->loginCustomer($this->user);
        $cityId = $this->user->addresses()->where('is_default', true)->value('city_id');
        // Only the fixture stores are ranked; the seeded demo stores are all 0.
        Store::query()->update(['sort_order' => 0]);
        $this->category = StoreCategory::create(['name' => ['en' => 'Order fixture', 'ar' => 'ترتيب'], 'slug' => 'order-fixture', 'is_active' => true]);

        // Positive ranks inserted out of order; ten 0-order stores to shuffle
        // (stores.sort_order is NOT NULL; the query also treats NULL as 0).
        $ranks = ['p3' => 3, 'p1' => 1, 'p2' => 2];
        foreach (range(1, 10) as $i) {
            $ranks['z'.$i] = 0;
        }
        foreach ($ranks as $key => $rank) {
            $store = Store::create(['name' => ['en' => "OrderFixture {$key}", 'ar' => "ترتيب {$key}"], 'slug' => "order-fixture-{$key}", 'sort_order' => $rank, 'is_active' => true]);
            $store->categories()->attach($this->category->id);
            $this->branch[$key] = Branch::create([
                'store_id' => $store->id, 'city_id' => $cityId,
                'name' => ['en' => "Branch {$key}", 'ar' => "فرع {$key}"], 'address' => ['en' => 'Address', 'ar' => 'عنوان'],
                'lat' => 33.5, 'lng' => 36.3, 'is_active' => true, 'is_accepting_orders' => true,
            ])->id;
        }
    }

    /** @return list<int> every branch id of the category listing, page by page */
    protected function categoryPages(?string $seed, int $perPage = 4): array
    {
        $ids = [];
        for ($page = 1; $page <= 20; $page++) {
            $query = http_build_query(array_filter(['store_category_id' => $this->category->id, 'per_page' => $perPage, 'page' => $page, 'sort_seed' => $seed], fn ($v) => $v !== null));
            $rows = $this->api($this->token)->getJson('/api/v1/customer/branches?'.$query)->assertOk()
                ->assertJsonPath('data.pagination.total', $this->total)->json('data.branches');
            if ($rows === []) {
                break;
            }
            array_push($ids, ...array_column($rows, 'id'));
        }

        return $ids;
    }

    protected function positives(): array
    {
        return [$this->branch['p1'], $this->branch['p2'], $this->branch['p3']];
    }

    protected function zeros(): array
    {
        return array_values(array_diff($this->branch, $this->positives()));
    }

    public function test_positive_orders_come_first_ascending_with_and_without_a_seed(): void
    {
        foreach ([null, '1', 'abc', '987654321'] as $seed) {
            $ids = $this->categoryPages($seed);
            $this->assertSame($this->positives(), array_slice($ids, 0, 3), 'seed '.var_export($seed, true));
            $this->assertEqualsCanonicalizing($this->zeros(), array_slice($ids, 3), 'Every 0/NULL store follows.');
        }
    }

    public function test_without_a_seed_zero_and_null_stores_keep_the_stable_id_order(): void
    {
        $zeros = $this->zeros();
        sort($zeros);
        $this->assertSame(array_merge($this->positives(), $zeros), $this->categoryPages(null));
        $this->assertSame($this->categoryPages(null), $this->categoryPages(null));
    }

    public function test_the_same_seed_gives_the_same_order_on_every_page_size_with_no_duplicates_or_gaps(): void
    {
        $full = $this->categoryPages('42', 50);
        $this->assertCount(13, $full);
        foreach ([1, 2, 4, 5] as $perPage) {
            $paged = $this->categoryPages('42', $perPage);
            $this->assertSame($full, $paged, "per_page={$perPage}");
            $this->assertSame($paged, array_values(array_unique($paged)), 'No duplicates.');
        }
        $this->assertSame($full, $this->categoryPages('42', 3), 'Repeat requests with the same seed are identical.');
    }

    public function test_different_seeds_shuffle_the_zero_order_stores_differently(): void
    {
        $orders = [];
        foreach (['1', '2', '3', 'refresh-a', 'refresh-b'] as $seed) {
            $orders[$seed] = array_slice($this->categoryPages($seed, 50), 3);
        }
        $this->assertGreaterThanOrEqual(4, count(array_unique(array_map('json_encode', $orders))), 'Seeds give different shuffles.');
        $sorted = $this->zeros();
        sort($sorted);
        $this->assertNotSame($sorted, $orders['1'], 'A seeded order is not just the id order.');
    }

    public function test_the_seed_applies_to_the_unfiltered_listing_and_search_with_the_same_rules(): void
    {
        $listing = collect($this->api($this->token)->getJson('/api/v1/customer/branches?per_page=50&sort_seed=7')->assertOk()->json('data.branches'))
            ->pluck('id')->filter(fn ($id) => in_array($id, $this->branch, true))->values()->all();
        $this->assertSame($this->categoryPages('7', 50), $listing, 'Home/store list order (demo stores interleave as 0-order stores).');

        $search = array_column($this->api($this->token)->getJson('/api/v1/customer/search?q=OrderFixture&sort_seed=7')->assertOk()->json('data.branches'), 'id');
        $this->assertSame($this->categoryPages('7', 50), $search);
        $this->assertSame(array_slice($search, 0, 5), app(CustomerCatalogService::class)->search($this->user, 'OrderFixture', 5, '7')['branches']->pluck('id')->all(), 'Ordered before the search limit.');

        $plain = array_column($this->api($this->token)->getJson('/api/v1/customer/search?q=OrderFixture')->assertOk()->json('data.branches'), 'id');
        $this->assertSame($this->categoryPages(null, 50), $plain, 'Search without a seed keeps the stable order.');
    }

    public function test_filters_and_availability_are_unchanged(): void
    {
        Branch::whereKey($this->branch['z1'])->update(['is_active' => false]);
        Store::whereKey(Branch::find($this->branch['p2'])->store_id)->update(['is_active' => false]);
        $rows = $this->api($this->token)->getJson("/api/v1/customer/branches?store_category_id={$this->category->id}&per_page=50&sort_seed=9")->assertOk()
            ->assertJsonPath('data.pagination.total', 11)->json('data.branches');
        $ids = array_column($rows, 'id');
        $this->assertNotContains($this->branch['z1'], $ids);
        $this->assertNotContains($this->branch['p2'], $ids);
        $this->assertSame([$this->branch['p1'], $this->branch['p3']], array_slice($ids, 0, 2));
        $this->assertSame(array_keys($rows[0]), array_keys($this->api($this->token)->getJson('/api/v1/customer/branches?per_page=1')->json('data.branches.0')), 'Same response shape.');
    }

    public function test_several_branches_of_one_store_are_ordered_by_branch_id_and_stable_on_every_page(): void
    {
        $cityId = Branch::findOrFail($this->branch['p1'])->city_id;
        $extra = [];
        foreach (['p1', 'z1', 'z5'] as $key) {
            $storeId = Branch::findOrFail($this->branch[$key])->store_id;
            foreach ([1, 2] as $n) {
                $extra[$key][] = Branch::create([
                    'store_id' => $storeId, 'city_id' => $cityId,
                    'name' => ['en' => "Branch {$key}-{$n}", 'ar' => "فرع {$key}-{$n}"], 'address' => ['en' => 'Address', 'ar' => 'عنوان'],
                    'lat' => 33.5, 'lng' => 36.3, 'is_active' => true, 'is_accepting_orders' => true,
                ])->id;
            }
        }
        $this->total = 19;

        foreach ([null, '42', 'other-seed'] as $seed) {
            $full = $this->categoryPages($seed, 50);
            $this->assertCount(19, $full);
            $this->assertSame(array_values(array_unique($full)), $full);
            // p1 (rank 1) has three branches: all first, by branch id; then p2, p3.
            $this->assertSame([$this->branch['p1'], ...$extra['p1'], $this->branch['p2'], $this->branch['p3']], array_slice($full, 0, 5));
            if ($seed === null) {
                // Unchanged legacy order for 0-order stores: plain branch id.
                $rest = array_slice($full, 5);
                $sorted = $rest;
                sort($sorted);
                $this->assertSame($sorted, $rest);
            } else {
                foreach (['z1', 'z5'] as $key) {
                    $group = [$this->branch[$key], ...$extra[$key]];
                    $at = array_search($group[0], $full, true);
                    $this->assertSame($group, array_slice($full, $at, 3), "Branches of {$key} are adjacent, by id (seed {$seed}).");
                }
            }
            foreach ([1, 2, 3, 7] as $perPage) {
                $this->assertSame($full, $this->categoryPages($seed, $perPage), "per_page={$perPage}");
            }
        }
    }

    public function test_an_invalid_seed_is_a_validation_error_like_other_customer_query_checks(): void
    {
        foreach (['bad seed', str_repeat('a', 65), 'x;drop'] as $seed) {
            $this->api($this->token)->getJson('/api/v1/customer/branches?sort_seed='.urlencode($seed))->assertStatus(422);
            $this->api($this->token)->getJson('/api/v1/customer/search?q=Order&sort_seed='.urlencode($seed))->assertStatus(422);
        }
        $this->api($this->token)->getJson('/api/v1/customer/branches?sort_seed[]=1')->assertStatus(422);
    }

    public function test_seed_keys_are_valid_permutation_parameters(): void
    {
        $this->assertNull(StoreDisplayOrder::keys(null));
        $this->assertNull(StoreDisplayOrder::keys(''));
        foreach (['0', '1', 'abc', str_repeat('z', 64)] as $seed) {
            [$m, $c] = StoreDisplayOrder::keys($seed);
            $this->assertTrue($m >= 1 && $m < StoreDisplayOrder::PRIME);
            $this->assertTrue($c >= 0 && $c < StoreDisplayOrder::PRIME);
            $this->assertSame([$m, $c], StoreDisplayOrder::keys($seed));
        }
    }
}
