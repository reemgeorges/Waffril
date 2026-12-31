<?php

namespace Tests\Feature\Customer;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Search\SearchText;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * WAFFRLI (2026-12-31) — customer search over normalized names: Arabic
 * spelling, several words, relevance, small mistakes, paging and totals; and
 * the store's picture with an order.
 */
class ArabicSearchTest extends CustomerTestCase
{
    private User $user;

    private string $token;

    private Branch $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->demoCustomer(1);
        $this->token = $this->loginCustomer($this->user);
        $city = $this->user->addresses()->where('is_default', true)->firstOrFail()->city_id;
        $this->template = Branch::query()->where('city_id', $city)->where('is_active', true)->firstOrFail();
    }

    private function store(string $ar, string $en, string $branch = 'فرع البحث'): Branch
    {
        $store = Store::query()->create(['name' => ['ar' => $ar, 'en' => $en], 'slug' => 'search-'.Store::query()->count(), 'is_active' => true]);
        $copy = $this->template->replicate(['search_text']);
        $copy->store_id = $store->id;
        $copy->setTranslations('name', ['ar' => $branch, 'en' => 'Search branch']);
        $copy->save();

        return $copy;
    }

    private function product(Branch $branch, string $ar, string $en): BranchProduct
    {
        $product = Product::query()->create(['store_id' => $branch->store_id, 'name' => ['ar' => $ar, 'en' => $en], 'is_active' => true]);
        $row = BranchProduct::query()->firstOrFail()->replicate();
        $row->forceFill(['branch_id' => $branch->id, 'store_id' => $branch->store_id, 'product_id' => $product->id, 'is_available' => true])->save();

        return $row;
    }

    private function search(string $q, string $more = ''): array
    {
        return $this->api($this->token)->getJson('/api/v1/customer/search?q='.rawurlencode($q).$more)->assertOk()->json('data');
    }

    /** @return list<string> */
    #[DataProvider('spellings')]
    public function test_normalize(string $typed, string $expected): void
    {
        $this->assertSame($expected, SearchText::normalize($typed));
    }

    public static function spellings(): array
    {
        return [
            'alef forms' => ['أإآٱ', 'اااا'],
            'alef maqsura' => ['مشوى', 'مشوي'],
            'diacritics and tatweel' => ['شَاوِرْمـــا', 'شاورما'],
            'arabic and persian digits' => ['٠١٢٣٤٥٦٧٨٩ ۰۱۲۳۴۵۶۷۸۹', '0123456789 0123456789'],
            'case, punctuation, spaces' => ["  Al-Sham,   GRILL's_100% ", 'al sham grill s 100'],
            'only punctuation' => ['%_\\|!', ''],
        ];
    }

    public function test_every_spelling_finds_the_same_store_in_search_and_in_the_stores_list(): void
    {
        $branch = $this->store('ألو تشِكن ٢٤', 'Zzallo Chicken 24');
        foreach (['الو', 'ألو', 'إلو تشكن', 'تشـــكن ۲٤', 'تشكن الو', 'zzALLO', 'chicken-zzallo', 'الو chicken'] as $typed) {
            $this->assertContains($branch->id, array_column($this->search($typed)['branches'], 'id'), $typed);
            $listed = $this->api($this->token)->getJson('/api/v1/customer/branches?per_page=50&search='.rawurlencode($typed))->assertOk()->json('data.branches');
            $this->assertContains($branch->id, array_column($listed, 'id'), $typed);
        }
        $this->assertSame([], $this->search('%_')['branches'], 'Wildcards are not a search.');
        $this->assertSame([], $this->search('الو غيرموجودابدا')['branches'], 'Every word must match.');
    }

    public function test_a_product_is_completed_by_its_store_but_never_found_by_it_alone(): void
    {
        $shami = $this->store('زعتر الشامي', 'Zaatar Shami');
        $other = $this->store('زعتر الحلبي', 'Zaatar Halabi');
        $here = $this->product($shami, 'فطيرة قزحة', 'Nigella pie');
        $this->product($other, 'فطيرة قزحة', 'Nigella pie');

        // ة typed as ه is one wrong letter in each word.
        $this->assertSame([$here->product_id], array_column($this->search('الشامي قزحه فطيره')['products'], 'id'));
        $found = $this->search('الشامي قزحة')['products'];
        $this->assertSame([$here->product_id], array_column($found, 'id'));
        $this->assertSame([], $this->search('زعتر الشامي')['products']);
    }

    public function test_the_best_match_comes_first_then_the_store_order(): void
    {
        $branch = $this->store('متجر الترتيب', 'Ranking store');
        foreach (['Big Xqpizza', 'Superxqpizza', 'Xqpizza Large', 'Xqpizza'] as $en) {
            $this->product($branch, 'صنف '.$en, $en);
        }
        $this->assertSame(['Xqpizza', 'Xqpizza Large', 'Big Xqpizza', 'Superxqpizza'],
            array_map(fn ($row) => Product::query()->find($row['id'])->getTranslation('name', 'en'), $this->search('xqpizza')['products']));
    }

    public function test_small_mistakes_only_when_nothing_else_matches(): void
    {
        $branch = $this->store('متجر الأخطاء', 'Mistakes store');
        $right = $this->product($branch, 'بقلاوة', 'Qwbaklava');
        $this->assertSame([$right->product_id], array_column($this->search('qwbaclaba')['products'], 'id'), 'Two letters from seven.');
        $this->assertSame([], $this->search('qwbaclabo')['products'], 'Never three.');

        $short = $this->product($branch, 'صنف', 'Zxqv');
        $this->assertSame([$short->product_id], array_column($this->search('zxqw')['products'], 'id'), 'One letter from four.');
        $this->assertSame([], $this->search('zxww')['products']);
        $near = $this->product($branch, 'صنف', 'Zxqw');
        $this->assertSame([$near->product_id], array_column($this->search('zxqw')['products'], 'id'), 'An exact match hides the similar ones.');

        $listed = $this->api($this->token)->getJson('/api/v1/customer/branches?search=mistakez')->assertOk()->json('data.branches');
        $this->assertSame([$branch->id], array_column($listed, 'id'));
    }

    public function test_totals_and_pages(): void
    {
        $branch = $this->store('متجر الصفحات', 'Paging store');
        foreach (range(1, 23) as $n) {
            $this->product($branch, 'لوزينة '.$n, 'Lwzpage '.$n);
        }
        $all = $this->search('lwzpage');
        $this->assertSame(['products' => 23, 'branches' => 0], $all['totals']);
        $this->assertCount(20, $all['products']);
        $this->assertArrayNotHasKey('pagination', $all);

        $ids = [];
        foreach ([1, 2, 3] as $page) {
            $data = $this->search('lwzpage', '&type=products&per_page=10&sort_seed=s1&page='.$page);
            $this->assertSame(['products', 'pagination'], array_keys($data));
            $this->assertSame(['current_page' => $page, 'per_page' => 10, 'total' => 23, 'last_page' => 3], $data['pagination']);
            $ids = [...$ids, ...array_column($data['products'], 'id')];
        }
        $this->assertCount(23, array_unique($ids));
        $this->assertSame($branch->id, $this->search('Paging store', '&type=branches')['branches'][0]['id']);

        $this->assertSame(['branches' => [], 'products' => [], 'totals' => ['products' => 0, 'branches' => 0]], $this->search('x'));
        $this->assertSame(0, $this->search('x', '&type=products')['pagination']['total']);
        $this->api($this->token)->getJson('/api/v1/customer/search?q=pizza&type=stores')->assertStatus(422);
    }

    public function test_city_and_availability_rules_are_unchanged(): void
    {
        $branch = $this->store('متجر القواعد', 'Rulesxq store');
        $row = $this->product($branch, 'صنف', 'Rulesxq item');
        $this->assertSame(['products' => 1, 'branches' => 1], $this->search('rulesxq')['totals']);
        $row->forceFill(['is_available' => false])->save();
        $this->assertSame(['products' => 0, 'branches' => 1], $this->search('rulesxq')['totals']);
        $row->forceFill(['is_available' => true])->save();
        $branch->store->update(['is_active' => false]);
        $this->assertSame(['products' => 0, 'branches' => 0], $this->search('rulesxq')['totals'], 'Mistakes never reach hidden stores either.');
    }

    public function test_the_text_follows_the_name_and_is_never_shown(): void
    {
        $store = $this->store('الاسم القديم', 'Old')->store;
        $this->assertSame('|الاسم القديم|old|', $store->fresh()->search_text);
        $store->setTranslations('name', ['ar' => 'أسمٌ جديد', 'en' => 'New'])->save();
        $this->assertSame('|اسم جديد|new|', $store->fresh()->search_text);
        $this->assertArrayNotHasKey('search_text', $store->fresh()->toArray());
        $this->assertSame(0, DB::table('products')->whereNull('search_text')->count());
    }

    public function test_the_migration_fills_existing_rows_without_touching_them(): void
    {
        $id = DB::table('stores')->value('id');
        $before = DB::table('stores')->where('id', $id)->first();
        $migration = require database_path('migrations/2027_01_03_100000_add_search_text_to_catalog.php');
        DB::table('stores')->update(['search_text' => null]);
        $migration->up();
        $this->assertEquals($before, DB::table('stores')->where('id', $id)->first());
    }

    public function test_search_does_not_query_per_row(): void
    {
        $branch = $this->store('متجر العدد', 'Counting store');
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->search('countxq');

            return count(DB::getQueryLog());
        };
        $this->product($branch, 'صنف', 'Countxq 1');
        $count();
        $one = $count();
        foreach (range(2, 15) as $n) {
            $this->product($branch, 'صنف', 'Countxq '.$n);
        }
        $this->assertSame($one, $count());
    }

    public function test_an_order_carries_the_stores_picture(): void
    {
        $order = $this->user->orders()->with('branch.store')->latest('id')->firstOrFail();
        DB::table('stores')->where('id', $order->branch->store_id)->update(['logo' => 'stores/a.webp', 'logo_thumb' => 'stores/thumbs/a.webp']);
        $store = $this->api($this->token)->getJson('/api/v1/customer/orders/'.$order->id)->assertOk()->json('data.order.branch.store');
        $this->assertStringEndsWith('stores/a.webp', $store['logo_url']);
        $this->assertStringEndsWith('stores/thumbs/a.webp', $store['logo_thumb_url']);
        $row = collect($this->api($this->token)->getJson('/api/v1/customer/orders?per_page=50')->assertOk()->json('data.orders'))->firstWhere('id', $order->id);
        $this->assertSame($store, $row['branch']['store']);

        DB::table('stores')->where('id', $order->branch->store_id)->update(['logo' => null, 'logo_thumb' => null]);
        $this->api($this->token)->getJson('/api/v1/customer/orders/'.$order->id)->assertOk()
            ->assertJsonPath('data.order.branch.store.logo_url', null)->assertJsonPath('data.order.branch.store.logo_thumb_url', null);
    }
}
