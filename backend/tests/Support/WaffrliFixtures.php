<?php

namespace Tests\Support;

use App\Enums\OrderStatus;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchOpeningHour;
use App\Models\BranchProduct;
use App\Models\Category;
use App\Models\City;
use App\Models\Currency;
use App\Models\Driver;
use App\Models\HomeSlider;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\PaymentMethod;
use App\Models\PlusCycle;
use App\Models\PlusMembership;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Models\PlusStoreDiscount;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\StartupAdvertisement;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\StorePackage;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Order\OrderAdminService;
use App\Services\Order\RefundService;
use App\Services\Plus\PlusService;
use App\Services\Ratings\OrderDriverRatingService;
use App\Services\Wallet\WalletLedger;
use App\Support\Money\Money;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WAFFRLI (2026-10-31) — realistic fixtures for service and panel tests.
 * Orders are built the way checkout will build them (snapshots, payments,
 * wallet debit through the ledger); wallets are funded only through the
 * legitimate refund path. seedFullDataset() puts one valid row in every
 * constrained table (MySQL constraint and panel integrity tests).
 */
trait WaffrliFixtures
{
    protected ?Currency $usd = null;

    protected function usd(): Currency
    {
        if ($this->usd) {
            return $this->usd;
        }

        $currency = Currency::create(['code' => 'USD', 'name' => ['en' => 'US Dollar', 'ar' => 'دولار'], 'symbol' => '$', 'decimals' => 2, 'exchange_rate' => '1']);
        $currency->forceFill(['is_default' => true])->save();
        (new PaymentMethodSeeder)->run();

        return $this->usd = $currency->fresh();
    }

    protected function city(array $attributes = []): City
    {
        return City::create(array_merge(['name' => ['en' => 'Damascus', 'ar' => 'دمشق'], 'center_lat' => 33.5, 'center_lng' => 36.3, 'radius_km' => 25], $attributes))->fresh();
    }

    protected function store(): Store
    {
        return Store::create(['name' => ['en' => 'Store', 'ar' => 'متجر'], 'slug' => 'store-'.Str::random(6)])->fresh();
    }

    protected function branch(Store $store, City $city, bool $alwaysOpen = true): Branch
    {
        $branch = Branch::create([
            'store_id' => $store->id, 'city_id' => $city->id,
            'name' => ['en' => 'Main', 'ar' => 'الرئيسي'], 'address' => ['en' => 'Street', 'ar' => 'شارع'],
            'lat' => 33.5, 'lng' => 36.3,
        ]);

        if ($alwaysOpen) {
            foreach (range(0, 6) as $day) {
                BranchOpeningHour::create(['branch_id' => $branch->id, 'day_of_week' => $day, 'opens_at' => '00:00:00', 'closes_at' => '23:59:59']);
            }
        }

        return $branch->fresh();
    }

    protected function product(Store $store): Product
    {
        return Product::create(['store_id' => $store->id, 'name' => ['en' => 'Burger', 'ar' => 'برغر']])->fresh();
    }

    protected function customer(): User
    {
        return User::factory()->create(['is_active' => true, 'phone' => '+9639'.random_int(10000000, 99999999)]);
    }

    protected function driver(City $city, array $attributes = []): Driver
    {
        return Driver::create(array_merge([
            'name' => 'Driver '.Str::random(4), 'phone' => '+9639'.random_int(10000000, 99999999), 'password' => 'secret-password',
            'city_id' => $city->id, 'availability' => Driver::AVAILABILITY_AVAILABLE,
        ], $attributes))->fresh();
    }

    /**
     * @param  array{wallet?: string, cash?: string, status?: OrderStatus, type?: string, scheduled_for?: mixed, driver?: ?Driver, free_delivery?: ?PlusCycle}  $options
     */
    protected function order(User $user, Branch $branch, string $total, array $options = []): Order
    {
        $currency = $this->usd();
        $product = Product::where('store_id', $branch->store_id)->first() ?? $this->product($branch->store);
        $branchProduct = BranchProduct::firstOrCreate(['branch_id' => $branch->id, 'product_id' => $product->id], ['price' => $total]);
        $status = $options['status'] ?? OrderStatus::Pending;
        $cycle = $options['free_delivery'] ?? null;

        $order = Order::create([
            'order_number' => 'T'.strtoupper(Str::random(10)),
            'user_id' => $user->id,
            'client_request_id' => (string) Str::uuid(),
            'branch_id' => $branch->id,
            'city_id' => $branch->city_id,
            'delivery_address' => ['line' => 'Test street'],
            'delivery_lat' => 33.51, 'delivery_lng' => 36.31,
            'delivery_distance_km' => 1.2, 'distance_method' => 'haversine',
            'type' => $options['type'] ?? Order::TYPE_IMMEDIATE,
            'scheduled_for' => $options['scheduled_for'] ?? null,
            'status' => OrderStatus::Pending->value,
            'base_currency_id' => $currency->id, 'currency_id' => $currency->id, 'exchange_rate' => '1',
            'subtotal' => $total, 'delivery_fee_original' => $cycle ? '2' : '0', 'delivery_fee' => '0', 'total' => $total,
            'plus_cycle_id' => $cycle?->id, 'free_delivery_applied' => (bool) $cycle,
        ]);

        OrderItem::create([
            'order_id' => $order->id, 'product_id' => $product->id, 'branch_product_id' => $branchProduct->id,
            'product_name' => $product->getTranslations('name'), 'base_unit_price' => $total, 'unit_price' => $total,
            'quantity' => 1, 'line_subtotal' => $total, 'line_total' => $total,
        ]);

        $wallet = Money::of($options['wallet'] ?? '0');
        $cash = Money::of($options['cash'] ?? $total)->minus($wallet);
        if (isset($options['cash'])) {
            $cash = Money::of($options['cash']);
        }

        if ($wallet->isGreaterThan(0)) {
            $payment = $this->payment($order, PaymentMethod::CODE_WALLET, (string) $wallet);
            app(WalletLedger::class)->debitForPayment($payment);
            OrderPayment::whereKey($payment->id)->update(['status' => 'paid', 'collected_amount' => (string) $wallet, 'paid_at' => now()]);
        }
        if ($cash->isGreaterThan(0)) {
            $this->payment($order, PaymentMethod::CODE_CASH, (string) $cash);
        }

        $attributes = ['status' => $status->value];
        if (in_array($status, [OrderStatus::Assigned, OrderStatus::PickedUp, OrderStatus::Delivered], true)) {
            $attributes['driver_id'] = ($options['driver'] ?? $this->driver($branch->city))->id;
        }
        if ($status === OrderStatus::Delivered) {
            OrderPayment::where('order_id', $order->id)->where('status', 'pending')->get()->each(fn ($p) => OrderPayment::whereKey($p->id)->update([
                'status' => 'paid', 'collected_amount' => (string) $p->amount, 'collected_by_driver_id' => $attributes['driver_id'], 'paid_at' => now(),
            ]));
            $attributes['delivered_at'] = now();
        }
        Order::whereKey($order->id)->update($attributes);

        return $order->fresh();
    }

    protected function payment(Order $order, string $code, string $amount): OrderPayment
    {
        return OrderPayment::create([
            'order_id' => $order->id,
            'payment_method_id' => PaymentMethod::where('code', $code)->value('id'),
            'currency_id' => $order->currency_id,
            'amount' => $amount,
            'status' => 'pending',
        ]);
    }

    /** Funds a wallet through the only legitimate path: a refund of a delivered cash order. */
    protected function fundWallet(User $user, Branch $branch, string $amount, Admin $admin): void
    {
        $order = $this->order($user, $branch, $amount, ['status' => OrderStatus::Delivered]);
        app(RefundService::class)->refund($order->payments()->first(), $amount, 'test_funding', null, $admin, 'fund:'.Str::uuid());
    }

    /** One valid row in every table that carries a CHECK constraint, built through the real services. */
    protected function seedFullDataset(): array
    {
        $admin = $this->superAdmin();
        $usd = $this->usd();
        $syp = Currency::create(['code' => 'SYP', 'name' => ['en' => 'Pound'], 'symbol' => 'S', 'decimals' => 0, 'exchange_rate' => '13000']);
        $city = $this->city();
        $store = $this->store();
        $branch = $this->branch($store, $city);
        $product = $this->product($store);
        $user = $this->customer();
        $driver = $this->driver($city);

        $group = ProductOptionGroup::create(['product_id' => $product->id, 'name' => ['en' => 'Extras'], 'kind' => 'choice', 'min_select' => 0, 'max_select' => 1]);
        $option = ProductOption::create(['option_group_id' => $group->id, 'product_id' => $product->id, 'name' => ['en' => 'Cheese']]);
        ProductAddon::create(['store_id' => $store->id, 'name' => ['en' => 'Cheese'], 'price_currency' => 'SYP', 'price_amount' => '100']);
        DB::table('order_numbers')->insert(['created_at' => now()]);

        // Wallet, wallet transaction, delivered order, items, payment and refund.
        $this->fundWallet($user, $branch, '10', $admin);
        $branchProduct = BranchProduct::where('branch_id', $branch->id)->where('product_id', $product->id)->firstOrFail();
        DB::table('branch_product_options')->insert(['branch_product_id' => $branchProduct->id, 'product_id' => $product->id, 'product_option_id' => $option->id, 'price_delta' => 1]);
        DB::table('order_item_options')->insert([
            'order_item_id' => DB::table('order_items')->min('id'), 'product_option_id' => $option->id,
            'group_name' => '{"en":"Extras"}', 'option_name' => '{"en":"Cheese"}', 'unit_price_delta' => 1, 'quantity' => 2, 'total_price_delta' => 2,
        ]);

        // Admin cancellation of a pending order (customer-pending rules) and a pending request on another order.
        $pending = $this->order($user, $branch, '5');
        app(OrderAdminService::class)->cancelByAdmin($pending, $admin, ['reason_code' => 'other']);
        DB::table('order_cancellation_requests')->insert(['order_id' => $this->order($user, $branch, '6')->id, 'status' => 'pending']);

        // Delivered cash order for a settlement; rating on the delivered order.
        $this->order($user, $branch, '7', ['status' => OrderStatus::Delivered, 'driver' => $driver]);
        app(DriverCashSettlementService::class)->prepare($driver, $usd, now()->toDateString(), $admin);
        $ratedOrder = Order::where('status', 'delivered')->firstOrFail();
        app(OrderDriverRatingService::class)->saveOrderRating($user, $ratedOrder->id, 4, 'good');
        app(OrderDriverRatingService::class)->saveDriverRating($user, $ratedOrder->id, 5, 'good driver');
        // Historical product rating used only to verify archive constraints.
        DB::table('legacy_product_ratings')->insert([
            'user_id' => $user->id, 'product_id' => $product->id, 'order_id' => $ratedOrder->id,
            'rating' => 4, 'is_hidden' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Dispatch (B1): an accepted order with one pending admin delivery offer
        // (inserted directly: delivery offers are switched off by default).
        $offered = app(OrderAdminService::class)->accept($this->order($user, $branch, '8'), $admin, 20);
        DB::table('delivery_offers')->insert([
            'order_id' => $offered->id, 'driver_id' => $this->driver($city)->id, 'round' => 1, 'attempt' => 1,
            'status' => 'pending', 'source' => 'admin', 'offered_by_admin_id' => $admin->id,
            'offered_at' => now(), 'expires_at' => now()->addSeconds(90), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->where('id', $offered->id)->update(['dispatch_state' => 'offering', 'dispatch_round' => 1, 'dispatch_attempts' => 1]);

        // PLUS: plan discount, new request approved into membership/cycle/snapshot.
        $plan = PlusPlan::create(['code' => PlusPlan::DEFAULT_CODE, 'name' => ['en' => 'Gold'], 'free_deliveries_per_cycle' => 2, 'display_price' => 5]);
        PlusStoreDiscount::create(['plus_plan_id' => $plan->id, 'store_id' => $store->id, 'discount_type' => 'percent', 'discount_value' => 10, 'max_discount_amount' => 5]);
        app(PlusService::class)->approveNew(PlusRequest::create(['user_id' => $user->id, 'type' => 'new', 'requested_plan_id' => $plan->id]), $admin, PlusMembership::POLICY_MONTHLY);

        // Home slider (2026-11-19 resource): one linked slide.
        HomeSlider::create(['code' => 'full-dataset', 'title' => ['en' => 'Welcome', 'ar' => 'أهلاً'], 'image' => 'home-sliders/full-dataset.jpg', 'store_id' => $store->id, 'is_active' => true]);
        // 2026-12-20: an ordering block and a completed driver trip with one order.
        DB::table('customer_order_blocks')->insert(['phone' => '+963944000999', 'user_id' => null, 'reason' => 'Full dataset', 'blocked_by_admin_id' => $admin->id, 'blocked_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $tripId = DB::table('driver_trips')->insertGetId([
            'driver_id' => $this->driver($city)->id, 'status' => 'completed', 'start_source' => 'office', 'start_lat' => 33.5, 'start_lng' => 36.3,
            'started_at' => now()->subHour(), 'office_name' => 'Office', 'office_lat' => 33.5, 'office_lng' => 36.3, 'completion' => 'returned_to_office',
            'completed_at' => now(), 'returned_at' => now(), 'actual_distance_m' => 2400, 'return_actual_distance_m' => 1200, 'estimated_distance_m' => 2600,
            'estimate_source' => 'straight_line', 'payable_distance_m' => 2400, 'distance_basis' => 'actual', 'gps_segments' => 20,
            'stops' => json_encode([['type' => 'office', 'lat' => 33.5, 'lng' => 36.3], ['type' => 'store', 'order_id' => $offered->id, 'lat' => 33.51, 'lng' => 36.31], ['type' => 'office', 'lat' => 33.5, 'lng' => 36.3]]),
            'currency_id' => $usd->id, 'earnings_amount' => '5.0000', 'total_amount' => '5.0000', 'settlement_status' => 'pending_review',
            'earnings_breakdown' => json_encode(['payable_km' => '2.400', 'base' => '1.0000', 'distance' => '2.4000', 'deliveries' => '1.0000', 'delivered_orders' => 1, 'subtotal' => '4.4000', 'minimum_applied' => true]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('driver_trip_orders')->insert(['driver_trip_id' => $tripId, 'order_id' => $offered->id, 'sequence' => 1, 'attached_at' => now()->subHour(), 'outcome' => 'reassigned', 'detached_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        // 2026-12-23: a store package (bundle) with one product and one branch.
        $package = StorePackage::create(['store_id' => $store->id, 'name' => ['en' => 'Combo', 'ar' => 'باقة'], 'price_currency' => 'SYP', 'price_amount' => '5000', 'is_active' => true]);
        $package->items()->create(['product_id' => $product->id, 'quantity' => 2]);
        $package->branches()->create(['branch_id' => $branch->id, 'is_available' => true]);
        StartupAdvertisement::create(['image' => 'advertisements/full-dataset.webp', 'destination_type' => StartupAdvertisement::TYPE_STORE, 'destination_id' => $store->id, 'is_active' => true, 'priority' => 0]);

        // 2026-12-26: a store application account (the accepted order above already has its fulfilment row).
        DB::table('store_accounts')->insert([
            'store_id' => $store->id, 'username' => 'full-dataset', 'name' => 'Full dataset', 'role' => 'manager', 'password' => bcrypt(Str::random(16)),
            'created_by_admin_id' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // 2027-01-04: a packing mark on a line of that order.
        DB::table('order_packed_lines')->insert(['order_id' => $offered->id, 'order_item_id' => DB::table('order_items')->where('order_id', $offered->id)->value('id'), 'packed_at' => now()]);

        // Catalog taxonomies and a stored (never sent) admin notification.
        $storeCategory = StoreCategory::create(['name' => ['en' => 'Restaurants', 'ar' => 'مطاعم'], 'slug' => 'restaurants']);
        $store->categories()->attach($storeCategory->id);
        $category = Category::create(['name' => ['en' => 'Burgers', 'ar' => 'برغر'], 'slug' => 'burgers']);
        $product->categories()->attach($category->id);
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => 'App\\Notifications\\OrderPlaced',
            'notifiable_type' => Admin::class, 'notifiable_id' => $admin->id,
            'data' => json_encode(['message' => 'New order']), 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Remaining tables, inserted directly with valid values.
        $cartId = DB::table('carts')->insertGetId(['user_id' => $user->id, 'branch_id' => $branch->id, 'created_at' => now(), 'updated_at' => now()]);
        $cartItemId = DB::table('cart_items')->insertGetId(['cart_id' => $cartId, 'branch_product_id' => $branchProduct->id, 'configuration_hash' => 'h1', 'quantity' => 1]);
        DB::table('cart_item_options')->insert(['cart_item_id' => $cartItemId, 'product_option_id' => $option->id, 'quantity' => 1]);
        // 2026-12-23: a package line in the cart and a driver's restaurant payment confirmation.
        DB::table('cart_packages')->insert(['cart_id' => $cartId, 'store_package_id' => $package->id, 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_restaurant_payments')->insert([
            'order_id' => $offered->id, 'driver_id' => $driver->id, 'store_id' => $store->id, 'branch_id' => $branch->id,
            'currency_id' => $usd->id, 'amount' => '5.0000', 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        // 2027-01-02: self-pickup — a code and a settled restaurant account entry.
        DB::table('order_pickups')->insert(['order_id' => $offered->id, 'code' => encrypt('123456', false), 'created_at' => now(), 'updated_at' => now()]);
        $storeSettlementId = DB::table('store_settlements')->insertGetId([
            'store_id' => $store->id, 'currency_id' => $usd->id, 'entries_count' => 1, 'amount' => '2.0000', 'idempotency_key' => 'full-dataset',
            'settled_by_admin_id' => $admin->id, 'settled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('store_settlement_entries')->insert([
            'store_id' => $store->id, 'branch_id' => $branch->id, 'currency_id' => $usd->id, 'type' => 'adjustment', 'amount' => '2.0000', 'note' => 'Full dataset',
            'idempotency_key' => 'full-dataset', 'created_by_admin_id' => $admin->id, 'store_settlement_id' => $storeSettlementId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Driver phase 7: a restaurant payment made offline, waiting for a decision.
        DB::table('restaurant_payment_checks')->insert(['order_id' => $offered->id, 'driver_id' => $driver->id, 'status' => 'open', 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('restaurant_payment_claims')->insert([
            'order_id' => $offered->id, 'driver_id' => $driver->id, 'currency_id' => $usd->id, 'amount' => '5.0000', 'operation_id' => (string) Str::uuid(),
            'order_status' => 'cancelled', 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('branch_hour_exceptions')->insert(['branch_id' => $branch->id, 'kind' => 'closed', 'starts_at' => now(), 'ends_at' => now()->addHour(), 'created_by_admin_id' => $admin->id]);
        DB::table('offers')->insert(['store_id' => $store->id, 'product_id' => $product->id, 'discount_type' => 'percent', 'discount_value' => 10, 'starts_at' => now(), 'ends_at' => now()->addDay(), 'created_by_admin_id' => $admin->id]);
        UserAddress::create(['user_id' => $user->id, 'city_id' => $city->id, 'address_line' => 'Street 1', 'lat' => 33.5, 'lng' => 36.3, 'is_default' => true]);
        $areaId = DB::table('delivery_areas')->insertGetId(['city_id' => $city->id, 'name' => '{"en":"Area"}', 'boundary' => '{}', 'min_lat' => 33, 'max_lat' => 34, 'min_lng' => 36, 'max_lng' => 37]);
        DB::table('delivery_fee_rules')->insert(['city_id' => $city->id, 'delivery_area_id' => $areaId, 'distance_from_km' => 0, 'distance_to_km' => 5, 'base_fee' => 1, 'per_km_fee' => 0.5]);
        DB::table('currency_redenominations')->insert(['from_currency_id' => $usd->id, 'to_currency_id' => $syp->id, 'conversion_rate' => 13000, 'idempotency_key' => 'r1', 'requested_by_admin_id' => $admin->id]);
        DB::table('settings')->insert(['key' => 'general.platform_name', 'value' => '"Waffrli"']);
        DB::table('otps')->insert(['verifiable_type' => User::class, 'verifiable_id' => $user->id, 'purpose' => 'login', 'channel' => 'sms', 'code_hash' => 'x', 'max_attempts' => 5, 'expires_at' => now()->addMinutes(5)]);
        DB::table('marketing_broadcasts')->insert(['admin_id' => $admin->id, 'title' => '{"ar":"مرحبا","en":"Hi"}', 'body' => '{"ar":"أخبار","en":"News"}', 'status' => 'sent', 'recipients_count' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('error_events')->insert(['fingerprint' => str_repeat('a', 64), 'exception_class' => 'RuntimeException', 'message' => 'x', 'status' => 'open', 'first_seen_at' => now(), 'last_seen_at' => now(), 'environment' => 'testing', 'created_at' => now(), 'updated_at' => now()]);
        // App content (2026-11-12).
        DB::table('content_pages')->insert(['key' => 'terms', 'title' => '{"ar":"الشروط","en":"Terms"}', 'body' => '{"ar":"نص","en":"Text"}', 'is_published' => true, 'published_at' => now(), 'version' => 1, 'updated_by_admin_id' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('faqs')->insert(['question' => '{"ar":"سؤال","en":"Question"}', 'answer' => '{"ar":"جواب","en":"Answer"}', 'sort_order' => 1, 'is_published' => true, 'created_at' => now(), 'updated_at' => now()]);

        return compact('admin', 'usd', 'syp', 'city', 'store', 'branch', 'product', 'user', 'group', 'option', 'plan', 'areaId');
    }
}
