<?php

namespace Tests\Feature\Customer;

use App\Models\Branch;
use App\Models\BranchOpeningHour;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreCategory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 2027-01-05 — the place an administrator gives a store (stores.sort_order):
 * open stores first, then the chosen places ascending, then the stores
 * without one in the session's fair order; the same on every list and page.
 */
class StoreManualOrderTest extends CustomerTestCase
{
    private string $token;

    private StoreCategory $category;

    private int $cityId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-23 10:00:00', 'Asia/Damascus'));
        $user = $this->demoCustomer(1);
        $this->token = $this->loginCustomer($user);
        $this->cityId = (int) $user->addresses()->where('is_default', true)->value('city_id');
        $this->category = StoreCategory::create(['name' => ['en' => 'Manual', 'ar' => 'يدوي'], 'slug' => 'manual-order', 'is_active' => true]);
    }

    private function place(string $key, ?int $order, bool $open = true, string $name = 'Placed'): int
    {
        $store = Store::create(['name' => ['en' => "{$name} {$key}", 'ar' => "مرتب {$key}"], 'slug' => 'placed-'.strtolower($key), 'sort_order' => $order, 'is_active' => true]);
        $store->categories()->attach($this->category->id);
        $branch = Branch::create(['store_id' => $store->id, 'city_id' => $this->cityId, 'name' => ['en' => $key, 'ar' => $key], 'address' => ['en' => 'A', 'ar' => 'ع'],
            'lat' => 33.5, 'lng' => 36.3, 'is_active' => true, 'is_accepting_orders' => true]);
        // Wednesday 10:00: open 09–17, or from noon.
        BranchOpeningHour::create(['branch_id' => $branch->id, 'day_of_week' => 3, 'opens_at' => $open ? '09:00:00' : '12:00:00', 'closes_at' => '17:00:00']);

        return $branch->id;
    }

    /** @return list<int> */
    private function pages(string $query, int $perPage = 50, string $seed = 's1'): array
    {
        $ids = [];
        for ($page = 1; $page <= 30; $page++) {
            $rows = $this->api($this->token)->getJson("/api/v1/customer/branches?{$query}&sort_seed={$seed}&per_page={$perPage}&page={$page}")->assertOk()->json('data.branches');
            if ($rows === []) {
                break;
            }
            array_push($ids, ...array_column($rows, 'id'));
        }

        return $ids;
    }

    public function test_the_example_of_the_specification(): void
    {
        // Created in an order that helps nobody.
        $e = $this->place('E', 2, false);
        $c = $this->place('C', null);
        $b = $this->place('B', 2);
        $d = $this->place('D', 1, false);
        $a = $this->place('A', 1);
        foreach (['s1', 'other', '77'] as $seed) {
            $this->assertSame([$a, $b, $c, $d, $e], $this->pages("store_category_id={$this->category->id}", 50, $seed));
            $this->assertSame([$a, $b, $c, $d, $e], $this->pages("store_category_id={$this->category->id}", 2, $seed), 'Before pagination.');
        }
    }

    public function test_home_list_category_list_search_and_products_agree(): void
    {
        $branches = [$this->place('n1', null), $this->place('p2', 2), $this->place('c1', 1, false), $this->place('p1', 1)];
        $expected = [$branches[3], $branches[1], $branches[0], $branches[2]];
        $ours = fn (array $ids) => array_values(array_intersect($ids, $branches));

        $this->assertSame($expected, $this->pages("store_category_id={$this->category->id}"));
        // The unfiltered list (home, all stores): numbered stores lead every open store.
        $home = $this->pages('');
        $this->assertSame([$expected[0], $expected[1]], array_slice($home, 0, 2));
        $this->assertSame($expected, $ours($home));
        $this->assertSame($expected, array_column($this->api($this->token)->getJson('/api/v1/customer/search?q=Placed&sort_seed=s1')->assertOk()->json('data.branches'), 'id'));

        foreach ($branches as $branchId) {
            $branch = Branch::query()->findOrFail($branchId);
            $product = Product::query()->create(['store_id' => $branch->store_id, 'name' => ['en' => 'Zzmanakish', 'ar' => 'مناقيشزز'], 'is_active' => true]);
            DB::table('branch_products')->insert(['branch_id' => $branchId, 'product_id' => $product->id, 'store_id' => $branch->store_id, 'price' => 1, 'is_available' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        $products = $this->api($this->token)->getJson('/api/v1/customer/search?q=Zzmanakish&sort_seed=s1')->assertOk()->json('data.products');
        $this->assertSame($expected, array_map(fn ($p) => $p['branch_id'] ?? $p['branch']['id'], $products));
    }

    public function test_a_better_search_match_still_beats_a_chosen_place(): void
    {
        $numbered = $this->place('first', 1, true, 'Grand Zaitouna');
        $exact = $this->place('exact', null, true, 'Zaitouna');
        $ids = array_column($this->api($this->token)->getJson('/api/v1/customer/search?q=Zaitouna&sort_seed=s1')->assertOk()->json('data.branches'), 'id');
        $this->assertSame([$exact, $numbered], $ids);
    }

    public function test_equal_places_follow_the_store_id_and_branches_stay_together(): void
    {
        $x = $this->place('x', 5);
        $y = $this->place('y', 5);
        $x2 = Branch::query()->findOrFail($x)->replicate(['search_text']);
        $x2->name = ['en' => 'x2', 'ar' => 'x2'];
        $x2->save();
        BranchOpeningHour::create(['branch_id' => $x2->id, 'day_of_week' => 3, 'opens_at' => '09:00:00', 'closes_at' => '17:00:00']);
        foreach (['s1', 's2', 's3'] as $seed) {
            foreach ([1, 50] as $perPage) {
                $this->assertSame([$x, $x2->id, $y], $this->pages("store_category_id={$this->category->id}", $perPage, $seed));
            }
        }
    }

    public function test_stores_without_a_place_keep_the_fair_order_after_the_numbered_ones(): void
    {
        $free = array_map(fn ($i) => $this->place("f{$i}", null), range(1, 8));
        $p = [$this->place('p9', 9), $this->place('p3', 3)];
        $orders = [];
        foreach (range(1, 6) as $i) {
            $ids = $this->pages("store_category_id={$this->category->id}", 3, "seed{$i}");
            $this->assertSame([$p[1], $p[0]], array_slice($ids, 0, 2));
            $this->assertEqualsCanonicalizing($free, array_slice($ids, 2));
            $orders[] = json_encode($ids);
        }
        $this->assertGreaterThan(3, count(array_unique($orders)));
    }

    public function test_zero_empty_and_negative_mean_no_place(): void
    {
        foreach ([0, '0', '', null, -3, 'x'] as $value) {
            $this->assertNull((new Store(['sort_order' => $value]))->sort_order);
        }
        $this->assertSame(7, (new Store(['sort_order' => '7']))->sort_order);
    }
}
