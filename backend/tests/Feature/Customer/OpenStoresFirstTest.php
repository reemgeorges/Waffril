<?php

namespace Tests\Feature\Customer;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchHourException;
use App\Models\BranchOpeningHour;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * 2026-12-23 — open stores are always listed before closed ones; each group
 * keeps the session's seeded random order. Same opening-hours rule as
 * `is_open_now` (platform timezone, overnight slots, open/closed exceptions),
 * applied before pagination, with a per-session snapshot so a store opening
 * or closing mid-listing never duplicates or skips a row.
 */
class OpenStoresFirstTest extends CustomerTestCase
{
    protected User $user;

    protected string $token;

    protected StoreCategory $category;

    /** @var array<string, int> */
    protected array $branch = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Wednesday 2026-12-23 10:00 in Damascus.
        $this->travelTo(Carbon::parse('2026-12-23 10:00:00', 'Asia/Damascus'));
        $this->user = $this->demoCustomer(1);
        $this->token = $this->loginCustomer($this->user);
        $cityId = $this->user->addresses()->where('is_default', true)->value('city_id');
        $this->category = StoreCategory::create(['name' => ['en' => 'Open first', 'ar' => 'المفتوح أولاً'], 'slug' => 'open-first', 'is_active' => true]);

        // o* open now, c* closed now.
        foreach (['o1', 'o2', 'o3', 'o4', 'oOvernight', 'oException', 'c1', 'c2', 'c3', 'cException', 'cOvernightEnded'] as $key) {
            $store = Store::create(['name' => ['en' => "OpenFirst {$key}", 'ar' => "مفتوح {$key}"], 'slug' => 'open-first-'.strtolower($key), 'sort_order' => null, 'is_active' => true]);
            $store->categories()->attach($this->category->id);
            $branch = Branch::create([
                'store_id' => $store->id, 'city_id' => $cityId, 'name' => ['en' => "Branch {$key}", 'ar' => "فرع {$key}"],
                'address' => ['en' => 'Address', 'ar' => 'عنوان'], 'lat' => 33.5, 'lng' => 36.3, 'is_active' => true, 'is_accepting_orders' => true,
            ]);
            $this->branch[$key] = $branch->id;
            $hours = match ($key) {
                'o1', 'o2', 'o3', 'o4', 'cException' => [[3, '09:00:00', '17:00:00']],
                // Tuesday 20:00 → Wednesday 11:00 (overnight, still open at 10:00).
                'oOvernight' => [[2, '20:00:00', '11:00:00']],
                // Tuesday 20:00 → Wednesday 09:00 (ended).
                'cOvernightEnded' => [[2, '20:00:00', '09:00:00']],
                'c1' => [[3, '12:00:00', '23:00:00']],
                default => [],
            };
            foreach ($hours as [$day, $opens, $closes]) {
                BranchOpeningHour::create(['branch_id' => $branch->id, 'day_of_week' => $day, 'opens_at' => $opens, 'closes_at' => $closes]);
            }
            if ($key === 'oException') {
                BranchHourException::create(['branch_id' => $branch->id, 'kind' => BranchHourException::KIND_OPEN, 'created_by_admin_id' => $this->adminId(), 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(3)]);
            }
            if ($key === 'cException') {
                BranchHourException::create(['branch_id' => $branch->id, 'kind' => BranchHourException::KIND_CLOSED, 'created_by_admin_id' => $this->adminId(), 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(3)]);
            }
        }
    }

    protected function adminId(): int
    {
        return (int) (Admin::query()->value('id') ?? Admin::query()->create(['name' => 'Hours', 'email' => 'hours@example.test', 'password' => 'secret-password-1', 'is_active' => true])->id);
    }

    /** @return list<array<string, mixed>> */
    protected function listing(?string $seed, int $perPage = 50, string $extra = ''): array
    {
        $rows = [];
        for ($page = 1; $page <= 20; $page++) {
            $query = "store_category_id={$this->category->id}&per_page={$perPage}&page={$page}".($seed !== null ? "&sort_seed={$seed}" : '').$extra;
            $chunk = $this->api($this->token)->getJson('/api/v1/customer/branches?'.$query)->assertOk()->json('data.branches');
            if ($chunk === []) {
                break;
            }
            array_push($rows, ...$chunk);
        }

        return $rows;
    }

    protected function open(): array
    {
        return array_values(array_filter($this->branch, fn ($id, $key) => str_starts_with($key, 'o'), ARRAY_FILTER_USE_BOTH));
    }

    public function test_open_stores_always_come_first_and_each_group_is_randomized_per_seed(): void
    {
        $openOrders = [];
        $closedOrders = [];
        foreach (['s1', 's2', 's3', 's4', 's5', 's6'] as $seed) {
            $rows = $this->listing($seed);
            $ids = array_column($rows, 'id');
            $this->assertCount(11, $ids);
            $this->assertEqualsCanonicalizing($this->open(), array_slice($ids, 0, 6), "Open first (seed {$seed}).");
            // The flag agrees with the grouping: no closed store before an open one.
            $flags = array_column($rows, 'is_open_now');
            $this->assertSame(array_merge(array_fill(0, 6, true), array_fill(0, 5, false)), $flags);
            $openOrders[] = json_encode(array_slice($ids, 0, 6));
            $closedOrders[] = json_encode(array_slice($ids, 6));
        }
        $this->assertGreaterThanOrEqual(4, count(array_unique($openOrders)), 'Open stores are shuffled between sessions.');
        $this->assertGreaterThanOrEqual(3, count(array_unique($closedOrders)), 'Closed stores are shuffled between sessions.');
    }

    public function test_pagination_is_deterministic_for_a_seed_and_ordered_before_paging(): void
    {
        $full = array_column($this->listing('fixed', 50), 'id');
        foreach ([1, 2, 3, 4] as $perPage) {
            $this->assertSame($full, array_column($this->listing('fixed', $perPage), 'id'), "per_page={$perPage}");
        }
    }

    public function test_a_store_closing_mid_listing_neither_duplicates_nor_skips_rows(): void
    {
        $first = $this->api($this->token)->getJson("/api/v1/customer/branches?store_category_id={$this->category->id}&per_page=3&page=1&sort_seed=mid")->assertOk();
        $ids = array_column($first->json('data.branches'), 'id');
        // An open store that is not on page 1 closes now.
        $closing = collect($this->open())->first(fn ($id) => ! in_array($id, $ids, true));
        BranchHourException::create(['branch_id' => $closing, 'kind' => BranchHourException::KIND_CLOSED, 'created_by_admin_id' => $this->adminId(), 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHours(2)]);

        for ($page = 2; $page <= 4; $page++) {
            $rows = $this->api($this->token)->getJson("/api/v1/customer/branches?store_category_id={$this->category->id}&per_page=3&page={$page}&sort_seed=mid")->assertOk()->json('data.branches');
            array_push($ids, ...array_column($rows, 'id'));
            foreach ($rows as $row) {
                if ($row['id'] === $closing) {
                    $this->assertFalse($row['is_open_now'], 'The flag stays live.');
                }
            }
        }
        $this->assertCount(11, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)), 'No duplicates, no gaps.');

        // A new page 1 (new listing) takes a fresh snapshot: the closed store moves to the closed group.
        $fresh = array_column($this->listing('mid', 50), 'id');
        $this->assertNotContains($closing, array_slice($fresh, 0, 5));
        $this->assertContains($closing, array_slice($fresh, 5));
    }

    public function test_search_and_session_without_seed_follow_the_same_rule(): void
    {
        $session = $this->api($this->token)->getJson("/api/v1/customer/branches?store_category_id={$this->category->id}&per_page=50")->assertOk();
        $seed = $session->json('data.sort_seed');
        $this->assertEqualsCanonicalizing($this->open(), array_slice(array_column($session->json('data.branches'), 'id'), 0, 6));

        $search = array_column($this->api($this->token)->getJson('/api/v1/customer/search?q=OpenFirst&sort_seed='.$seed)->assertOk()->json('data.branches'), 'id');
        $this->assertEqualsCanonicalizing($this->open(), array_slice($search, 0, 6));
        $this->assertSame(array_column($session->json('data.branches'), 'id'), $search);
    }

    public function test_category_and_search_filters_and_inactive_stores_are_unchanged(): void
    {
        Store::query()->whereKey(Branch::findOrFail($this->branch['o1'])->store_id)->update(['is_active' => false]);
        $ids = array_column($this->listing('filters', 50), 'id');
        $this->assertNotContains($this->branch['o1'], $ids);
        $this->assertCount(10, $ids);
        $this->assertEqualsCanonicalizing(array_values(array_diff($this->open(), [$this->branch['o1']])), array_slice($ids, 0, 5));

        $searched = array_column($this->listing('filters', 50, '&search=OpenFirst%20c'), 'id');
        $this->assertEqualsCanonicalizing([$this->branch['c1'], $this->branch['c2'], $this->branch['c3'], $this->branch['cException'], $this->branch['cOvernightEnded']], $searched);
    }
}
