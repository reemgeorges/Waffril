<?php

namespace Tests\Feature\StoreApp;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\Driver;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\StoreAccount;
use App\Models\StorePackage;
use App\Models\User;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\DriverMovementService;
use App\Services\Driver\DriverTripService;
use App\Services\Driver\RestaurantPaymentService;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Order\OrderAdminService;
use App\Services\Order\RefundService;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Settings\PlatformSettings;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * WAFFRLI (2026-12-26, phase 6) — the money did not change. One long day
 * (offers, PLUS, packages, wallet, cash, two orders in one trip, locked
 * return, restaurant payments, settlement, refund, cancellations) is played
 * through the real services and every monetary and stock column it leaves
 * behind is compared with the file recorded by THE SAME scenario on the
 * release before this feature (main f49d9e3, tests/Fixtures/financial).
 *
 * To record a baseline on another checkout: copy this file there and run it
 * with WAFFRLI_WRITE_FINANCIAL_BASELINE=1. Never record it here to make a
 * difference disappear.
 */
class FinancialInvariantsTest extends CustomerTestCase
{
    private const BASELINE = 'tests/Fixtures/financial/before-store-application.json';

    private Admin $admin;

    private Branch $branch;

    private Product $wrap;

    private StorePackage $package;

    private ?StoreAccount $account = null;

    private float $lat = 33.5;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 27)->setTime(9, 0));
        (new AdminAccessSeeder)->run();
        $this->admin = Admin::factory()->create(['is_active' => true]);
        $this->admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $this->branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $this->branch->store->forceFill(['usd_to_syp_rate' => '12000'])->save();
        $this->branch->openingHours()->delete();
        foreach (range(0, 6) as $day) {
            $this->branch->openingHours()->create(['day_of_week' => $day, 'opens_at' => '00:00', 'closes_at' => '23:59']);
        }
        $this->wrap = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $side = Product::query()->where('store_id', $this->branch->store_id)->where('id', '!=', $this->wrap->id)
            ->whereDoesntHave('optionGroups', fn ($q) => $q->where('is_active', true)->where('min_select', '>', 0))
            ->whereHas('branchProducts', fn ($q) => $q->where('branch_id', $this->branch->id)->where('is_available', true))->orderBy('id')->firstOrFail();
        $syp = Currency::query()->where('code', 'SYP')->value('id');
        foreach ([1, 6] as $n) {
            $this->demoCustomer($n)->forceFill(['display_currency_id' => $syp])->save();
        }
        $this->package = StorePackage::query()->create(['store_id' => $this->branch->store_id, 'name' => ['en' => 'Family box', 'ar' => 'صندوق العائلة'], 'price_currency' => 'USD', 'price_amount' => '4', 'is_active' => true]);
        $this->package->items()->create(['product_id' => $this->wrap->id, 'quantity' => 2, 'options' => [['id' => $this->option('Saj bread'), 'quantity' => 1], ['id' => $this->option('Garlic sauce'), 'quantity' => 1]]]);
        $this->package->items()->create(['product_id' => $side->id, 'quantity' => 1, 'is_free' => true]);
        $this->package->branches()->create(['branch_id' => $this->branch->id, 'is_available' => true, 'stock_quantity' => 3]);
        Offer::query()->create(['store_id' => $this->branch->store_id, 'product_id' => $this->wrap->id, 'name' => ['en' => 'Fifteen', 'ar' => 'خمسة عشر'],
            'discount_type' => 'percent', 'discount_value' => 15, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(2), 'created_by_admin_id' => $this->admin->id]);
        app(PlatformSettingsService::class)->save([
            'office.lat' => 33.5, 'office.lng' => 36.3, 'office.arrival_radius_m' => 300,
            'driver_pay.enabled' => true, 'office.driver_rate_per_km' => '1000', 'driver_pay.base_per_trip' => '500',
            'driver_pay.per_delivery' => '100', 'driver_pay.pay_return_distance' => true,
        ], $this->admin);
        PlatformSettings::forgetMemo();
        config(['waffrli.routing.driver' => 'osrm', 'waffrli.routing.osrm_url' => 'http://waffrli-osrm:5000']);
        Http::preventStrayRequests();
        // 2 km for every road question; dispatch advice (`table`) must not reach any amount.
        Http::fake(['waffrli-osrm:5000/table/*' => Http::response(['code' => 'Ok', 'durations' => [[999.0]]]),
            'waffrli-osrm:5000/*' => Http::response(['code' => 'Ok', 'routes' => [['distance' => 2000.0, 'duration' => 300.0, 'geometry' => ['type' => 'LineString', 'coordinates' => [[36.3, 33.5], [36.3, 33.51]]]]]])]);
    }

    private function option(string $en): int
    {
        return ProductOption::where('product_id', $this->wrap->id)->where('name->en', $en)->valueOrFail('id');
    }

    private function place(User $user, int $wraps, int $packages, ?string $wallet = null): Order
    {
        $token = $user->createToken('financial', ['customer', '*'])->plainTextToken;
        $cart = null;
        if ($wraps > 0) {
            $cart = $this->api($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $this->branch->id, 'product_id' => $this->wrap->id, 'quantity' => $wraps,
                'options' => [['id' => $this->option('Saj bread')], ['id' => $this->option('Garlic sauce')]]])->assertOk()->json('data.cart');
        }
        if ($packages > 0) {
            $cart = $this->api($token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $this->package->id, 'quantity' => $packages])->assertOk()->json('data.cart');
        }
        $placed = $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout", array_filter(['wallet_amount' => $wallet]))->assertOk();

        return Order::query()->findOrFail($placed->json('data.order.id'));
    }

    /** From "placed" to "accepted", by an administrator alone or through the Store Application. */
    private function accept(Order $order): void
    {
        app(OrderAdminService::class)->accept($order->fresh(), $this->admin, $this->account === null ? 20 : null);
        if ($this->account !== null) {
            $service = app(FulfilmentService::class);
            $service->confirmByStore($this->account, $order->id, 20, null);
            $service->confirmByStore($this->account, $order->id, 20, null);
            $service->changeEstimateByStore($this->account, $order->id, 'add', 5, null, null, null);
        }
    }

    private function collect(Driver $driver, Order $order): void
    {
        if ($this->account !== null) {
            $service = app(FulfilmentService::class);
            $service->arriveAtStore($driver, $order->fresh());
            $service->markReadyByStore($this->account, $order->id, null);
            $service->markReadyByStore($this->account, $order->id, null);
        }
        $due = $order->fresh()->restaurant_payable_amount;
        if ($due !== null) {
            foreach ([1, 2] as $attempt) { // a repeated tap never pays twice
                app(RestaurantPaymentService::class)->confirm($driver, $order->id, (string) $due, $order->fresh()->currency->code, 'pay-'.$order->id);
            }
        }
        app(DriverDeliveryService::class)->pickUp($driver, $order->id);
    }

    private function drive(Driver $driver, int $steps): void
    {
        for ($i = 0; $i < $steps; $i++) {
            $this->travel(12)->seconds();
            $this->lat += 100 / 111194.92664;
            app(DriverMovementService::class)->record($driver->fresh(), ['lat' => $this->lat, 'lng' => 36.3, 'accuracy_m' => 8, 'sample_id' => (string) Str::uuid(), 'recorded_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')]);
        }
    }

    private function deliver(Driver $driver, Order $order): void
    {
        $order->refresh();
        app(DriverDeliveryService::class)->deliver($driver, $order->id, (string) DriverDeliveryService::cashDue($order), $order->currency->code, null);
    }

    /** @return array<string, list<array<string, mixed>>> every monetary and stock column the day produced */
    private function playTheDay(): array
    {
        $before = ['orders' => (int) DB::table('orders')->max('id'), 'wallet_transactions' => (int) DB::table('wallet_transactions')->max('id'), 'driver_trips' => (int) DB::table('driver_trips')->max('id'), 'driver_cash_settlements' => (int) DB::table('driver_cash_settlements')->max('id')];
        [$plus, $regular] = [$this->demoCustomer(1), $this->demoCustomer(6)];
        $orders = app(OrderAdminService::class);
        [$driver, $other] = array_map(fn (int $n) => Driver::create(['name' => 'Financial '.$n, 'phone' => '+96394400000'.$n, 'password' => 'financial-driver-1',
            'city_id' => $this->branch->city_id, 'availability' => Driver::AVAILABILITY_AVAILABLE])->fresh(), [1, 2]);
        $driver->forceFill(['last_lat' => 33.5, 'last_lng' => 36.3, 'last_location_at' => now()])->save();

        // Two orders on one trip: products with options and an offer plus packages, and a PLUS customer.
        $first = $this->place($regular, 2, 2);
        $second = $this->place($plus, 3, 0);
        foreach ([$first, $second] as $order) {
            $this->accept($order);
            $orders->assignDriver($order->fresh(), $driver, $this->admin);
        }
        $this->drive($driver, 4);
        $this->collect($driver, $first);
        $this->collect($driver, $second);
        $this->drive($driver, 6);
        $this->deliver($driver, $first);
        $this->drive($driver, 3);
        $this->deliver($driver, $second);
        $trips = app(DriverTripService::class);
        $trips->startReturn($driver->fresh());
        $this->drive($driver, 5);
        $trips->finishWithoutReturn($driver->fresh());

        // Refund to the wallet, then wallet orders: cancelled by the customer, by an administrator, and delivered.
        app(RefundService::class)->refund($first->payments()->firstOrFail(), '10000', 'quality', null, $this->admin, 'refund-1');
        $orders->cancelByCustomer($this->place($regular, 1, 0, 'max'), null, 'cancel-1');
        $approved = $this->place($regular, 1, 1, 'max');
        $this->accept($approved);
        $orders->cancelByAdmin($approved->fresh(), $this->admin, ['reason_code' => 'other']);
        $last = $this->place($regular, 1, 0, 'max');
        $this->accept($last);
        $orders->assignDriver($last->fresh(), $other, $this->admin);
        $this->collect($other, $last);
        $this->deliver($other, $last);
        $settlements = app(DriverCashSettlementService::class);
        foreach ([$driver, $other] as $who) {
            $settlement = $settlements->prepare($who, $first->currency, now(PlatformSettings::timezone())->toDateString(), $this->admin);
            $settlements->settle($settlement, (string) $settlement->remaining_amount, null, $this->admin, (string) Str::uuid());
        }

        $ids = DB::table('orders')->where('id', '>', $before['orders'])->orderBy('id')->pluck('id')->all();
        $rows = fn (string $table, string $column, array $values) => DB::table($table)->whereIn($column, $values)->orderBy('id')->get()->map(fn ($r) => $this->money($table, (array) $r))->all();
        $after = fn (string $table) => DB::table($table)->where('id', '>', $before[$table])->orderBy('id')->get()->map(fn ($r) => $this->money($table, (array) $r))->all();

        return [
            'orders' => $rows('orders', 'id', $ids),
            'order_items' => $rows('order_items', 'order_id', $ids),
            'order_payments' => $rows('order_payments', 'order_id', $ids),
            'order_refunds' => $rows('order_refunds', 'order_id', $ids),
            'order_cancellations' => $rows('order_cancellations', 'order_id', $ids),
            'order_restaurant_payments' => $rows('order_restaurant_payments', 'order_id', $ids),
            'wallet_transactions' => $after('wallet_transactions'),
            'driver_trips' => $after('driver_trips'),
            'driver_cash_settlements' => $after('driver_cash_settlements'),
            'wallets' => $rows('wallets', 'user_id', [$plus->id, $regular->id]),
            'plus_cycles' => $rows('plus_cycles', 'user_id', [$plus->id]),
            'store_package_branches' => $rows('store_package_branches', 'store_package_id', [$this->package->id]),
            'branch_products' => $rows('branch_products', 'branch_id', [$this->branch->id]),
        ];
    }

    /** Amounts, rates, distances paid, quantities, stock and their states; no identifiers, times or texts. */
    private function money(string $table, array $row): array
    {
        $out = [];
        foreach (Schema::getColumnListing($table) as $column) {
            if (preg_match('/(_id|_at|_date|_key|_policy|_history|_reason)$/', $column) || in_array($column, ['id', 'fulfillment_method'], true)) { // how the order is handed over is not money
                continue;
            }
            if (preg_match('/amount|total|fee|price|rate|percent|discount|payable|distance|earnings|balance|quantity|stock|direction|status|funded|method|basis|applied|used|source|segments|deducted|available|restored|handling|cancelled_by/', $column) && ! preg_match('/^(price_snapshot|segments|dispatch_)/', $column)) {
                $value = $row[$column];
                if (is_string($value) && str_starts_with($value, '{')) { // the breakdown of a driver's pay
                    $value = json_decode($value, true);
                    ksort($value);
                }
                $out[$column] = is_numeric($value) ? rtrim(rtrim(sprintf('%.4F', $value), '0'), '.') : $value;
            }
        }
        ksort($out); // SQLite and MySQL list the columns in a different order

        return $out;
    }

    public function test_the_day_costs_exactly_what_it_cost_before(): void
    {
        $day = $this->playTheDay();
        $json = json_encode($day, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        if (getenv('WAFFRLI_WRITE_FINANCIAL_BASELINE')) {
            file_put_contents(base_path(self::BASELINE), $json);
            $this->markTestSkipped('Baseline recorded.');
        }
        $this->assertStringEqualsFile(base_path(self::BASELINE), $json);
        // The recording is worth comparing: it contains every kind of movement.
        $this->assertSame([5, 1, 2, 3, 2, 2], [count($day['orders']), count($day['order_refunds']), count($day['order_cancellations']), count($day['order_restaurant_payments']), count($day['driver_trips']), count($day['driver_cash_settlements'])]);
        $this->assertGreaterThanOrEqual(5, count($day['wallet_transactions']));
    }

    public function test_the_same_day_through_the_store_application_costs_the_same(): void
    {
        $this->branch->store->forceFill(['store_app_enabled' => true])->save();
        $this->branch->forceFill(['store_app_enabled' => true])->save();
        $this->account = new StoreAccount;
        $this->account->forceFill(['store_id' => $this->branch->store_id, 'username' => 'financial', 'name' => 'Counter', 'role' => 'manager', 'language' => 'en',
            'password' => 'financial-password-1', 'must_change_password' => false, 'all_branches' => true, 'is_active' => true])->save();

        $this->assertStringEqualsFile(base_path(self::BASELINE), json_encode($this->playTheDay(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        $this->assertSame(4, DB::table('order_fulfilments')->where('processing_mode', 'app')->where('order_id', '>', 0)->count(), 'these orders really used the application');
        // Asking for confirmation, changing the time and marking ready wrote no money anywhere.
        $this->artisan('waffrli:fulfilment-sweep')->assertSuccessful();
        $this->artisan('waffrli:fulfilment-reconcile')->assertSuccessful();
    }
}
