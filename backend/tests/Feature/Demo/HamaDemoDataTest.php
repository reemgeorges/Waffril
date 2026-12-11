<?php

namespace Tests\Feature\Demo;

use App\Enums\OrderStatus;
use App\Filament\Widgets\OrdersByStatusChart;
use App\Models\Branch;
use App\Models\BranchOpeningHour;
use App\Models\BranchProduct;
use App\Models\City;
use App\Models\ContentPage;
use App\Models\Currency;
use App\Models\DeliveryFeeRule;
use App\Models\DemoRecord;
use App\Models\Driver;
use App\Models\DriverCashSettlement;
use App\Models\Faq;
use App\Models\HomeSlider;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderCancellation;
use App\Models\OrderItem;
use App\Models\OrderRating;
use App\Models\PlusCycle;
use App\Models\PlusMembership;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Models\PlusStoreDiscount;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\Wallet;
use App\Services\Customer\Auth\DemoAccountOtp;
use App\Services\Driver\DriverRecommendationService;
use App\Support\Demo\DemoData;
use Database\Seeders\HamaDemo\HamaDemoSeeder;
use Database\Seeders\HamaRealCatalogSeeder;
use Database\Seeders\WaffrliEssentialSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * WAFFRLI (2026-12-06) — the Hama demo data on the real Hama catalogue:
 * marked, complete, idempotent, isolated, and removable without touching
 * real data (waffrli:demo-data).
 */
class HamaDemoDataTest extends CustomerTestCase
{
    protected bool $seedDemo = false;

    /** Stores per category in tests (all 411 in production). */
    protected const PER_CATEGORY = 9;

    /** The command never creates customers; tests that exercise orders and PLUS opt in (test database only). */
    protected bool $withCustomers = true;

    protected function setUp(): void
    {
        parent::setUp();
        // As in production: USD is the accounting base, customers pay in SYP
        // (stored rate 13000 old SYP per USD = the approved 130 new SYP).
        Currency::query()->create(['code' => 'USD', 'name' => ['ar' => 'دولار', 'en' => 'US Dollar'], 'symbol' => '$', 'decimals' => 2, 'exchange_rate' => '1', 'is_active' => true])
            ->forceFill(['is_default' => true])->save();
        Currency::query()->create(['code' => 'SYP', 'name' => ['ar' => 'ليرة سورية', 'en' => 'Syrian Pound'], 'symbol' => 'ل.س', 'decimals' => 0, 'exchange_rate' => '13000', 'is_active' => true]);
        config(['waffrli.currency.customer_currencies' => ['SYP'], 'waffrli.currency.operational_default' => 'SYP', 'waffrli.currency.approved_operational_rate' => '130']);
        $this->seed(WaffrliEssentialSeeder::class);
        $this->seed(HamaRealCatalogSeeder::class);
        $this->app->bind(HamaDemoSeeder::class, function () {
            $seeder = new HamaDemoSeeder;
            $seeder->storesPerCategory = self::PER_CATEGORY;
            $seeder->withCustomers = $this->withCustomers;

            return $seeder;
        });
    }

    /** The licensed library, as waffrli:catalog-media leaves it on the media disk. */
    protected function library(): void
    {
        foreach ((new HamaDemoSeeder)->imagePaths() as $path) {
            Storage::disk('public')->put($path, 'webp');
        }
    }

    protected function seedDemoData(): void
    {
        $this->library();
        $this->artisan('waffrli:demo-data', ['action' => 'seed'])->assertSuccessful();
    }

    public function test_seed_refuses_without_the_photo_library_and_in_production_without_confirmation(): void
    {
        $this->artisan('waffrli:demo-data', ['action' => 'seed'])
            ->expectsOutputToContain('photo library is incomplete')->assertFailed();
        $this->assertSame(0, Product::count());

        $this->app['env'] = 'production';
        $this->library();
        $this->artisan('waffrli:demo-data', ['action' => 'seed'])
            ->expectsOutputToContain('--confirm-production')->assertFailed();
        $this->assertSame(0, Product::count());
        $this->assertSame(0, DemoRecord::count());
    }

    public function test_seed_rerun_and_purge(): void
    {
        $realStores = Store::query()->orderBy('id')->get(['id', 'slug', 'logo', 'name'])->toArray();
        $realBranches = Branch::query()->orderBy('id')->get(['id', 'store_id', 'name', 'lat', 'lng', 'is_active'])->toArray();
        $realHours = BranchOpeningHour::query()->orderBy('id')->get(['id', 'branch_id', 'day_of_week', 'opens_at', 'closes_at'])->toArray();
        $this->assertNotEmpty($realHours, 'The real catalogue has some OSM opening hours.');

        $this->seedDemoData();

        // --- Catalogue: 15–30 demo products per seeded store, all with a library image and a price.
        $seeded = Store::query()->whereHas('products')->get();
        $this->assertGreaterThanOrEqual(50, $seeded->count(), 'Every seeded store of every category has a menu.');
        foreach ($seeded as $store) {
            $count = Product::query()->where('store_id', $store->id)->count();
            $this->assertGreaterThanOrEqual(15, $count, $store->slug);
            $this->assertLessThanOrEqual(30, $count, $store->slug);
        }
        $products = Product::query()->get();
        $this->assertTrue($products->every(fn ($p) => str_starts_with($p->image, 'hama/illustrative/') && Storage::disk('public')->exists($p->image)));
        $this->assertTrue($products->every(fn ($p) => str_contains($p->getTranslation('description', 'ar'), 'منتج تجريبي') && str_contains($p->getTranslation('description', 'en'), 'Demo product')));
        $this->assertSame($products->count(), DemoRecord::query()->where('demo_key', 'like', 'product:%')->count(), 'Every demo product is registered.');
        $this->assertSame(0, BranchProduct::query()->whereNull('price')->count());
        $this->assertGreaterThan(0, BranchProduct::query()->where('is_available', false)->count(), 'Some products are unavailable.');
        $this->assertTrue(Store::query()->whereIn('id', $seeded->pluck('id'))->get()->every(fn ($s) => filled($s->logo)), 'Every seeded store has a logo.');

        // --- People
        $this->assertSame(HamaDemoSeeder::CUSTOMERS, User::query()->where('email', 'like', 'hama-demo-customer-%')->count());
        $this->assertSame(HamaDemoSeeder::DRIVERS, Driver::query()->where('phone', 'like', DemoData::PHONE_PREFIX.'%')->count());
        $this->assertSame(2, User::query()->where('account_status', User::ACCOUNT_SUSPENDED)->count());

        // --- Orders: 200, every status, cancellations with reasons, all DEMO- numbered.
        $orders = Order::query()->get();
        $this->assertSame(200, $orders->count());
        $this->assertTrue($orders->every(fn ($o) => str_starts_with($o->order_number, HamaDemoSeeder::ORDER_PREFIX)));
        foreach (OrderStatus::cases() as $status) {
            $this->assertGreaterThan(0, $orders->where('status', $status)->count(), "Orders in status {$status->value}");
        }
        $this->assertGreaterThanOrEqual(5, OrderCancellation::query()->distinct()->count('reason_code'));
        $this->assertTrue($orders->whereIn('status', [OrderStatus::Assigned, OrderStatus::PickedUp])->every(fn ($o) => DemoData::isDemoDriver(Driver::find($o->driver_id))));
        $this->assertGreaterThanOrEqual(4, (int) PlusCycle::query()->sum('free_deliveries_used'), 'PLUS free deliveries were used.');

        // --- Finance, engagement, offers, PLUS, content
        $this->assertGreaterThan(0, DriverCashSettlement::query()->where('status', DriverCashSettlement::STATUS_SETTLED)->count());
        $this->assertGreaterThan(0, DriverCashSettlement::query()->where('status', DriverCashSettlement::STATUS_OPEN)->where('received_amount', '>', 0)->whereColumn('received_amount', '<', 'expected_amount')->count());
        $this->assertGreaterThan(0, DriverCashSettlement::query()->where('status', DriverCashSettlement::STATUS_OPEN)->count());
        $this->assertGreaterThan(40, OrderRating::count());
        $this->assertGreaterThan(0, Offer::query()->where('ends_at', '<', now())->count());
        $this->assertGreaterThan(0, Offer::query()->where('ends_at', '>', now())->count());
        $this->assertTrue(Offer::query()->get()->every(fn ($o) => $o->product_id !== null), 'Offers target demo products only.');
        $this->assertSame(4, HomeSlider::query()->where('code', 'like', 'demo-hama-%')->count());
        $this->assertSame(3, PlusPlan::query()->where('code', 'like', 'demo-hama-plus-%')->count());
        $this->assertSame(20, PlusMembership::count());
        foreach ([PlusMembership::STATUS_ACTIVE, PlusMembership::STATUS_ENDED] as $status) {
            $this->assertGreaterThan(0, PlusMembership::query()->where('status', $status)->count(), "Memberships {$status}");
        }
        $this->assertGreaterThan(0, PlusCycle::query()->where('status', PlusCycle::STATUS_EXPIRED)->count());
        foreach ([PlusRequest::STATUS_PENDING, PlusRequest::STATUS_APPROVED, PlusRequest::STATUS_REJECTED] as $status) {
            $this->assertGreaterThan(0, PlusRequest::query()->where('status', $status)->count(), "Requests {$status}");
        }
        $exhausted = PlusCycle::query()->where('status', PlusCycle::STATUS_ACTIVE)->whereColumn('free_deliveries_used', '>=', 'free_deliveries_total')->count();
        $this->assertGreaterThan(0, $exhausted, 'One member used up the free deliveries.');
        $this->assertGreaterThanOrEqual(30, Faq::count());
        $terms = ContentPage::query()->where('key', ContentPage::TERMS)->firstOrFail();
        $this->assertFalse((bool) $terms->is_published, 'The legal text is a draft.');
        $this->assertStringContainsString('مسودة', $terms->getTranslation('title', 'ar'));

        // --- Re-run: nothing is added twice.
        $before = $this->counts();
        $this->artisan('waffrli:demo-data', ['action' => 'seed'])->assertSuccessful();
        $this->assertSame($before, $this->counts());

        // --- Purge: every demo row goes, real stores and branches are as before.
        $this->artisan('waffrli:demo-data', ['action' => 'purge'])->assertSuccessful();
        $this->assertSame(0, DemoRecord::count());
        foreach ([Product::class, Order::class, PlusMembership::class, Offer::class, HomeSlider::class, Faq::class, ContentPage::class, DriverCashSettlement::class] as $model) {
            $this->assertSame(0, $model::query()->count(), class_basename($model).' left after purge');
        }
        $this->assertSame(0, User::query()->where('email', 'like', '%@'.DemoData::EMAIL_DOMAIN)->where('email', 'not like', 'demo-data-generator%')->count());
        $this->assertSame(0, Driver::count());
        $this->assertSame($realStores, Store::query()->orderBy('id')->get(['id', 'slug', 'logo', 'name'])->toArray(), 'Store logos are back to their real values.');
        $this->assertSame($realBranches, Branch::query()->orderBy('id')->get(['id', 'store_id', 'name', 'lat', 'lng', 'is_active'])->toArray());
        $this->assertSame(0, Branch::query()->where('is_accepting_orders', true)->count(), 'Branches are closed again, as imported.');
        $this->assertSame($realHours, BranchOpeningHour::query()->orderBy('id')->get(['id', 'branch_id', 'day_of_week', 'opens_at', 'closes_at'])->toArray(), 'Only the real (OSM) opening hours remain, unchanged.');
    }

    public function test_the_command_creates_no_customer_order_membership_or_rating(): void
    {
        $this->withCustomers = false;
        $realBranches = Branch::query()->where('is_accepting_orders', true)->count();
        $this->seedDemoData();

        $this->assertSame(0, User::count(), 'No demo customer (and no real one) is created.');
        $this->assertSame(0, UserAddress::count());
        foreach ([Order::class, PlusMembership::class, PlusRequest::class, OrderRating::class, DriverCashSettlement::class, Wallet::class] as $model) {
            $this->assertSame(0, $model::query()->count(), class_basename($model));
        }
        $this->assertSame(0, DB::table('favorites')->count());
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertSame($realBranches, Branch::query()->where('is_accepting_orders', true)->count(), 'No branch is opened for orders.');
        // What stays: catalogue, drivers, PLUS plans and benefits, offers, banners, content.
        $this->assertGreaterThan(0, Product::count());
        $this->assertSame(HamaDemoSeeder::DRIVERS, Driver::count());
        $this->assertSame(4, PlusPlan::count());
        $this->assertGreaterThan(0, PlusStoreDiscount::count());
        $this->assertGreaterThan(0, Offer::count());
        $this->assertSame(4, HomeSlider::count());
        $this->assertGreaterThanOrEqual(30, Faq::count());
        $this->assertSame(1, ContentPage::count());
        $this->assertFalse(class_exists(DemoAccountOtp::class));
        $this->assertNull(config('waffrli.demo.login'));

        $before = DemoRecord::count();
        $this->artisan('waffrli:demo-data', ['action' => 'seed'])->assertSuccessful();
        $this->assertSame($before, DemoRecord::count(), 'Idempotent.');
        $this->artisan('waffrli:demo-data', ['action' => 'purge'])->assertSuccessful();
        $this->assertSame(0, Product::count() + Driver::count() + PlusPlan::query()->where("code", "!=", PlusPlan::DEFAULT_CODE)->count() + Offer::count() + Faq::count());
    }

    public function test_demo_data_is_isolated_from_real_customers_drivers_plans_and_reports(): void
    {
        $this->seedDemoData();
        $hama = City::query()->where('name->en', 'Hama')->firstOrFail();
        $order = Order::query()->where('status', OrderStatus::Delivered->value)->firstOrFail();
        $branch = Branch::findOrFail($order->branch_id);
        // A demo product without required options (a plain add to the cart).
        $demoProduct = BranchProduct::query()->where('branch_id', $branch->id)->where('is_available', true)
            ->whereDoesntHave('product.optionGroups', fn ($q) => $q->where('min_select', '>', 0))->firstOrFail();

        // A REAL product in the same (real) store, and a REAL customer in Hama.
        $realProduct = Product::create(['store_id' => $branch->store_id, 'name' => ['ar' => 'منتج حقيقي', 'en' => 'Real product'], 'is_active' => true]);
        BranchProduct::create(['branch_id' => $branch->id, 'product_id' => $realProduct->id, 'store_id' => $branch->store_id, 'price' => '1.0000', 'is_available' => true]);
        $real = User::factory()->create(['phone' => '+963933000111', 'email' => 'real.customer@example.com']);
        $real->forceFill(['phone_verified_at' => now(), 'profile_completed_at' => now()])->save();
        UserAddress::create(['user_id' => $real->id, 'city_id' => $hama->id, 'label' => 'Home', 'address_line' => 'Hama', 'lat' => $branch->lat, 'lng' => $branch->lng, 'is_default' => true]);

        // Real customer: normal OTP by (fake) SMS; cannot add a demo product, can add the real one.
        $realToken = $this->loginCustomer($real);
        $as = function (string $token) {
            $this->app['auth']->forgetGuards(); // a new request, a new user

            return $this->withToken($token);
        };
        $add = fn (string $token, int $productId) => $as($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $branch->id, 'product_id' => $productId, 'quantity' => 1]);
        $add($realToken, $demoProduct->product_id)->assertStatus(422)->assertJsonPath('error', __('messages.customer.demo_product_not_orderable'));
        $add($realToken, $realProduct->id)->assertOk();

        // Demo customer (test database only): normal OTP login, can add demo products only.
        $demo = User::query()->where('email', HamaDemoSeeder::customerEmail(30))->firstOrFail();
        $this->clearOtpLimits();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $demoToken = $this->loginCustomer($demo, 'demo-device');
        $add($demoToken, $realProduct->id)->assertStatus(422)->assertJsonPath('error', __('messages.customer.demo_account_real_product'));
        $response = $add($demoToken, $demoProduct->product_id);
        $this->assertSame(200, $response->status(), (string) $response->getContent());

        // PLUS: demo plans only for demo customers, never for real ones.
        $codes = fn (string $token) => collect($as($token)->getJson('/api/v1/customer/plus/plans')->assertOk()->json('data.plans'))->pluck('code')->all();
        $this->assertSame([], array_filter($codes($realToken), fn ($c) => str_starts_with($c, 'demo-')));
        $this->assertCount(3, $codes($demoToken));

        // Drivers: a demo order is offered to demo drivers only, a real order never to a demo driver.
        $realDriver = Driver::create(['name' => 'Real driver', 'phone' => '+963944000222', 'password' => 'x', 'city_id' => $hama->id,
            'vehicle_type' => 'motorcycle', 'is_active' => true, 'availability' => Driver::AVAILABILITY_AVAILABLE, 'language' => 'ar']);
        $pending = Order::query()->where('status', OrderStatus::Accepted->value)->firstOrFail();
        $candidates = app(DriverRecommendationService::class)->recommend($pending, 100)->pluck('driver.id');
        $this->assertNotEmpty($candidates);
        $this->assertNotContains($realDriver->id, $candidates->all());
        $realOrder = $pending->replicate()->forceFill(['order_number' => 'W-REAL-1']);
        $this->assertSame([$realDriver->id], DemoData::matchingDrivers(Driver::query(), $realOrder)->pluck('id')->all());

        // Reports: demo figures are left out unless explicitly included.
        config(['waffrli.demo.include_in_reports' => false]);
        $this->assertSame(0, array_sum(OrdersByStatusChart::counts()));
        config(['waffrli.demo.include_in_reports' => true]);
        $this->assertSame(200, array_sum(OrdersByStatusChart::counts()));
    }

    public function test_purge_keeps_demo_records_real_data_depends_on(): void
    {
        $this->seedDemoData();
        // A REAL order (not registered, not DEMO- numbered) that used a demo
        // delivery fee rule, e.g. placed before the admins set their own rules.
        $order = Order::query()->whereNotNull('delivery_fee_rule_id')->firstOrFail();
        $rule = DeliveryFeeRule::query()->findOrFail($order->delivery_fee_rule_id);
        DemoRecord::query()->where('demo_key', 'order:'.$order->order_number)->delete();
        DB::table('orders')->where('id', $order->id)->update(['order_number' => 'W-REAL-2']);
        $orders = Order::count();

        $this->artisan('waffrli:demo-data', ['action' => 'purge'])->expectsOutputToContain('fee-rule:hama:')->assertSuccessful();
        $this->assertTrue(DeliveryFeeRule::query()->whereKey($rule->id)->exists(), 'The rule a real order uses is kept.');
        $this->assertSame(1, Order::count(), 'Only the real order is left, untouched.');
        $this->assertSame('W-REAL-2', Order::query()->value('order_number'));
        $this->assertGreaterThan(1, $orders);
        $this->assertSame(Order::query()->firstOrFail()->items()->count(), OrderItem::query()->count(), 'Its items are untouched.');
        // Everything else demo is gone; what the real order depends on is kept and reported.
        $this->assertSame(0, Offer::count());
        $this->assertSame(0, PlusPlan::query()->where("code", "!=", PlusPlan::DEFAULT_CODE)->whereDoesntHave("memberships")->count());
    }

    /** @return array<string, int> */
    protected function counts(): array
    {
        return [
            'products' => Product::count(), 'branch_products' => BranchProduct::count(), 'orders' => Order::count(),
            'users' => User::count(), 'drivers' => Driver::count(), 'offers' => Offer::count(), 'sliders' => HomeSlider::count(),
            'plans' => PlusPlan::count(), 'memberships' => PlusMembership::count(), 'requests' => PlusRequest::count(),
            'faqs' => Faq::count(), 'ratings' => OrderRating::count(), 'settlements' => DriverCashSettlement::count(),
            'records' => DemoRecord::count(),
        ];
    }
}
