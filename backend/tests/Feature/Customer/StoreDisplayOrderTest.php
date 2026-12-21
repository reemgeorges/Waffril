<?php

namespace Tests\Feature\Customer;

use App\Models\Branch;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\User;
use App\Services\Customer\CustomerCatalogService;
use App\Support\Catalog\StoreDisplayOrder;

/**
 * WAFFRLI (2026-12-14, fair order 2026-12-20) — seeded store order on the
 * customer branch listing (Home suggested stores, category listing, store
 * list) and search. No store is permanently first (sort_order, featured
 * flags and creation dates give no priority); a new seed per session; the
 * same seed is stable across pages.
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

    public function test_no_store_is_permanently_first_whatever_its_sort_order(): void
    {
        $firsts = [];
        foreach (range(1, 30) as $n) {
            $ids = $this->categoryPages('fair-'.$n, 50);
            $this->assertEqualsCanonicalizing(array_values($this->branch), $ids, 'Every eligible store appears once.');
            $firsts[] = $ids[0];
        }
        $this->assertGreaterThanOrEqual(5, count(array_unique($firsts)), 'Different sessions start with different stores.');
        $ranked = 0;
        foreach (range(1, 30) as $n) {
            $ranked += array_slice($this->categoryPages('fair-'.$n, 50), 0, 3) === $this->positives() ? 1 : 0;
        }
        $this->assertLessThan(3, $ranked, 'sort_order gives no priority.');
    }

    public function test_without_a_seed_each_session_gets_a_new_order_and_pages_stay_consistent(): void
    {
        $first = $this->api($this->token)->getJson("/api/v1/customer/branches?store_category_id={$this->category->id}&per_page=5&page=1")->assertOk();
        $seed = $first->json('data.sort_seed');
        $this->assertIsString($seed);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{12}$/', $seed);

        // An older app paging WITHOUT the seed gets the same session order: no duplicates, no gaps.
        $ids = array_column($first->json('data.branches'), 'id');
        foreach ([2, 3] as $page) {
            $rows = $this->api($this->token)->getJson("/api/v1/customer/branches?store_category_id={$this->category->id}&per_page=5&page={$page}")
                ->assertOk()->assertJsonPath('data.sort_seed', $seed)->json('data.branches');
            array_push($ids, ...array_column($rows, 'id'));
        }
        $this->assertSame($this->categoryPages($seed, 50), $ids);

        // A new launch (page 1 again, no seed) draws a new seed.
        $seeds = [$seed];
        foreach (range(1, 5) as $i) {
            $seeds[] = $this->api($this->token)->getJson("/api/v1/customer/branches?store_category_id={$this->category->id}&per_page=5")->json('data.sort_seed');
        }
        $this->assertCount(6, array_unique($seeds), 'No permanently fixed seed.');

        // An explicit seed is echoed back unchanged.
        $this->api($this->token)->getJson('/api/v1/customer/branches?sort_seed=abc')->assertJsonPath('data.sort_seed', 'abc');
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

    public function test_different_seeds_shuffle_the_stores_differently(): void
    {
        $orders = [];
        foreach (['1', '2', '3', 'refresh-a', 'refresh-b'] as $seed) {
            $orders[$seed] = $this->categoryPages($seed, 50);
        }
        $this->assertGreaterThanOrEqual(4, count(array_unique(array_map('json_encode', $orders))), 'Seeds give different shuffles.');
        $sorted = array_values($this->branch);
        sort($sorted);
        $this->assertNotSame($sorted, $orders['1'], 'A seeded order is not just the id order.');
    }

    public function test_the_seed_applies_to_the_unfiltered_listing_and_search_with_the_same_rules(): void
    {
        $listing = collect($this->api($this->token)->getJson('/api/v1/customer/branches?per_page=50&sort_seed=7')->assertOk()->json('data.branches'))
            ->pluck('id')->filter(fn ($id) => in_array($id, $this->branch, true))->values()->all();
        $this->assertSame($this->categoryPages('7', 50), $listing, 'Home/store list order (demo stores interleave).');

        $search = array_column($this->api($this->token)->getJson('/api/v1/customer/search?q=OrderFixture&sort_seed=7')->assertOk()->json('data.branches'), 'id');
        $this->assertSame($this->categoryPages('7', 50), $search);
        $this->assertSame(array_slice($search, 0, 5), app(CustomerCatalogService::class)->search($this->user, 'OrderFixture', 5, '7')['branches']->pluck('id')->all(), 'Ordered before the search limit.');

        // Search without a seed follows the customer's current session order.
        $session = $this->api($this->token)->getJson("/api/v1/customer/branches?store_category_id={$this->category->id}&per_page=50")->json('data.sort_seed');
        $plain = array_column($this->api($this->token)->getJson('/api/v1/customer/search?q=OrderFixture')->assertOk()->json('data.branches'), 'id');
        $this->assertSame($this->categoryPages($session, 50), $plain);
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
        $this->assertEqualsCanonicalizing(array_values(array_diff($this->branch, [$this->branch['z1'], $this->branch['p2']])), $ids, 'Eligibility filters unchanged.');
        $this->assertSame(array_keys($rows[0]), array_keys($this->api($this->token)->getJson('/api/v1/customer/branches?per_page=1')->json('data.branches.0')), 'Same response shape.');
    }

    public function test_several_branches_of_one_store_stay_adjacent_by_branch_id_on_every_page(): void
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

        foreach (['42', 'other-seed'] as $seed) {
            $full = $this->categoryPages($seed, 50);
            $this->assertCount(19, $full);
            $this->assertSame(array_values(array_unique($full)), $full);
            foreach (['p1', 'z1', 'z5'] as $key) {
                $group = [$this->branch[$key], ...$extra[$key]];
                $at = array_search($group[0], $full, true);
                $this->assertSame($group, array_slice($full, $at, 3), "Branches of {$key} are adjacent, by id (seed {$seed}).");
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
