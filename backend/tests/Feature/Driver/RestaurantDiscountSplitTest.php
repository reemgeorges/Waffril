<?php

namespace Tests\Feature\Driver;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\PlusPlans\Pages\EditPlusPlan;
use App\Filament\Resources\PlusPlans\RelationManagers\StoreDiscountsRelationManager;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Currency;
use App\Models\DriverCashSettlement;
use App\Models\Order;
use App\Models\OrderRestaurantPayment;
use App\Models\PlusPlan;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\Store;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Order\OrderAdminService;
use App\Services\Order\OrderPricingService;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use App\Support\Orders\RestaurantTerms;
use Brick\Math\BigDecimal;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\Demo\DemoPeopleSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * 2026-12-23 — restaurant discount split: the restaurant gives the platform
 * restaurant_discount_percent on every order's merchandise; customers pay
 * the same prices; the PLUS benefit is funded from it; the driver pays the
 * restaurant the snapshotted payable at pickup (confirmed once); settlements
 * keep restaurant payments apart from customer cash.
 */
class RestaurantDiscountSplitTest extends CustomerTestCase
{
    protected Branch $branch;

    protected Product $wrap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $this->wrap = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $syp = Currency::query()->where('code', 'SYP')->value('id');
        foreach ([6, 7] as $n) {
            $this->demoCustomer($n)->forceFill(['display_currency_id' => $syp])->save();
        }
    }

    protected function admin(): Admin
    {
        (new AdminAccessSeeder)->run();
        $admin = Admin::query()->where('email', 'split-admin@example.test')->first()
            ?? tap(Admin::factory()->create(['is_active' => true, 'email' => 'split-admin@example.test']), fn ($a) => $a->assignRole(Admin::SUPER_ADMIN_ROLE));

        return $admin;
    }

    protected function placeOrder(int $customer = 6): Order
    {
        $token = $this->loginCustomer($this->demoCustomer($customer));
        $option = fn (string $en) => ProductOption::where('product_id', $this->wrap->id)->where('name->en', $en)->valueOrFail('id');
        $cart = $this->api($token)->postJson('/api/v1/customer/cart/items', [
            'branch_id' => $this->branch->id, 'product_id' => $this->wrap->id, 'quantity' => 2,
            'options' => [['id' => $option('Saj bread')], ['id' => $option('Garlic sauce')]],
        ])->assertOk()->json('data.cart');
        $placed = $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/customer/carts/{$cart['id']}/checkout")->assertOk();
        $this->assertNoInternalTerms($placed->json(), 'checkout response');
        $this->assertNoInternalTerms($cart, 'cart preview');

        return Order::query()->findOrFail($placed->json('data.order.id'));
    }

    /** No customer-facing payload may carry the restaurant split. */
    protected function assertNoInternalTerms(array $payload, string $where): void
    {
        $json = json_encode($payload);
        foreach (['restaurant_discount', 'restaurant_payable', 'platform_retained', 'restaurant_terms', 'restaurant_payment'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, "{$where} exposes {$needle}");
        }
    }

    protected function assigned(Order $order, int $driver = 1): Order
    {
        $admin = $this->admin();
        $orders = app(OrderAdminService::class);
        $orders->accept($order->fresh(), $admin);
        $orders->assignDriver($order->fresh(), DemoPeopleSeeder::driver($driver), $admin);

        return $order->fresh();
    }

    protected function driverToken(int $n = 1): string
    {
        $token = DemoPeopleSeeder::driver($n)->createToken('split-test', ['driver', '*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $token;
    }

    protected function present(string $stored): string
    {
        return Denomination::presentString($stored, Currency::query()->where('code', 'SYP')->firstOrFail());
    }

    public function test_the_specification_example_for_regular_and_plus_customers(): void
    {
        $store = new Store(['restaurant_discount_percent' => 20]);
        $subtotal = BigDecimal::of('100000');
        $delivery = BigDecimal::of('5000');

        $regular = RestaurantTerms::compute($store, $subtotal, BigDecimal::zero(), BigDecimal::zero(), 0);
        $this->assertSame('105000', (string) $subtotal->plus($delivery), 'The regular customer pays the full price.');
        $this->assertSame(['80000', '20000', '20000'], [(string) $regular['payable'], (string) $regular['discount'], (string) $regular['platform_retained']]);

        $plusDiscount = BigDecimal::of('10000');   // PLUS 10 %
        $plus = RestaurantTerms::compute($store, $subtotal, BigDecimal::zero(), $plusDiscount, 0);
        $this->assertSame('95000', (string) $subtotal->minus($plusDiscount)->plus($delivery));
        $this->assertSame(['80000', '10000'], [(string) $plus['payable'], (string) $plus['platform_retained']], 'Restaurant payable is the same for both.');

        // Not configured: 0 %, the platform funds any PLUS discount.
        $none = RestaurantTerms::compute(new Store, $subtotal, BigDecimal::zero(), $plusDiscount, 0);
        $this->assertSame(['100000', '-10000', RestaurantTerms::BASIS_NOT_CONFIGURED], [(string) $none['payable'], (string) $none['platform_retained'], $none['basis']]);

        // A PLUS override above the restaurant discount: negative retained (platform subsidy), payable unchanged.
        $override = RestaurantTerms::compute($store, $subtotal, BigDecimal::zero(), BigDecimal::of('30000'), 0);
        $this->assertSame(['80000', '-10000'], [(string) $override['payable'], (string) $override['platform_retained']]);
    }

    public function test_public_offers_are_restaurant_funded_by_default_and_configurable(): void
    {
        $store = new Store(['restaurant_discount_percent' => 20]);
        $restaurantFunded = RestaurantTerms::compute($store, BigDecimal::of('100000'), BigDecimal::of('10000'), BigDecimal::zero(), 0);
        $this->assertSame(['90000', '72000', '18000'], [(string) $restaurantFunded['base'], (string) $restaurantFunded['payable'], (string) $restaurantFunded['platform_retained']]);

        config(['waffrli.restaurant_terms.offers_funded_by' => 'platform']);
        $platformFunded = RestaurantTerms::compute($store, BigDecimal::of('100000'), BigDecimal::of('10000'), BigDecimal::zero(), 0);
        $this->assertSame(['100000', '80000', '10000'], [(string) $platformFunded['base'], (string) $platformFunded['payable'], (string) $platformFunded['platform_retained']]);
    }

    public function test_checkout_snapshots_the_split_and_customer_totals_are_unchanged(): void
    {
        $order = $this->placeOrder();
        $subtotal = Money::of((string) $order->subtotal);
        $base = $subtotal->minus((string) $order->offer_discount_total);
        $this->assertSame('20.0000', (string) $order->restaurant_discount_percent);
        $this->assertSame(RestaurantTerms::BASIS_CONFIGURED, $order->restaurant_terms_basis);
        $this->assertTrue(Money::of((string) $order->restaurant_payable_amount)->isEqualTo($base->minus((string) $order->restaurant_discount_amount)));
        $this->assertTrue(Money::of((string) $order->restaurant_discount_amount)->isEqualTo(Money::roundTo($base->multipliedBy('0.2'), 0)));
        $merchandisePaid = $subtotal->minus((string) $order->offer_discount_total)->minus((string) $order->plus_discount_amount);
        $this->assertTrue(Money::of((string) $order->platform_retained_discount_amount)->isEqualTo($merchandisePaid->minus((string) $order->restaurant_payable_amount)));
        $this->assertTrue(Money::of((string) $order->total)->isEqualTo($merchandisePaid->plus((string) $order->delivery_fee)), 'Customer total ignores the split.');

        // A later change of the store's terms never rewrites the order.
        $this->branch->store->forceFill(['restaurant_discount_percent' => 5])->save();
        $this->assertSame((string) $order->restaurant_payable_amount, (string) $order->fresh()->restaurant_payable_amount);

        // Customer order endpoints never expose it.
        $this->clearOtpLimits();
        $token = $this->loginCustomer($this->demoCustomer(6), 'device-2');
        $this->assertNoInternalTerms($this->api($token)->getJson("/api/v1/customer/orders/{$order->id}")->assertOk()->json(), 'order detail');
        $this->assertNoInternalTerms($this->api($token)->getJson('/api/v1/customer/orders')->assertOk()->json(), 'order list');
    }

    public function test_a_plus_member_gets_the_benefit_and_the_restaurant_payable_stays_the_same(): void
    {
        $bakery = Store::query()->where('slug', 'demo-golden-bakery')->firstOrFail();
        $bakery->forceFill(['restaurant_discount_percent' => 20, 'plus_discount_percent' => 10])->save();
        $branch = Branch::query()->where('store_id', $bakery->id)->firstOrFail();
        $line = [['branch_product_id' => BranchProduct::query()->where('branch_id', $branch->id)->where('is_available', true)->firstOrFail()->id, 'quantity' => 3]];
        $syp = Currency::query()->where('code', 'SYP')->firstOrFail();
        $pricing = app(OrderPricingService::class);

        $member = $pricing->price($this->demoCustomer(1), $branch, $line, $syp, null, false);   // active gold member
        $regular = $pricing->price($this->demoCustomer(6), $branch, $line, $syp, null, false);
        $this->assertSame('10', $member['plus_discount_percent']);
        $this->assertTrue($member['subtotal']->isEqualTo($regular['subtotal']));
        $this->assertTrue($member['restaurant']['payable']->isEqualTo($regular['restaurant']['payable']), 'PLUS never changes what the restaurant is paid.');
        $this->assertTrue($regular['restaurant']['platform_retained']->isEqualTo($regular['restaurant']['discount']));
        $this->assertTrue($member['restaurant']['platform_retained']->isEqualTo($member['restaurant']['discount']->minus($member['plus_discount_amount'])));
        $this->assertTrue($member['total']->isEqualTo($regular['total']->minus($member['plus_discount_amount'])));
    }

    public function test_the_driver_sees_the_payable_and_confirms_the_restaurant_payment_once(): void
    {
        $order = $this->assigned($this->placeOrder());
        $token = $this->driverToken();
        $payable = $this->present((string) $order->restaurant_payable_amount);

        $data = $this->withToken($token)->getJson("/api/v1/driver/orders/{$order->id}")->assertOk()->json('data.order.payment');
        $this->assertSame($payable, $data['restaurant_payable']);
        $this->assertSame(['required' => true, 'status' => 'pending', 'amount' => null, 'confirmed_at' => null, 'can_confirm' => true], $data['restaurant_payment']);
        $this->assertArrayHasKey('cash_to_collect', $data);
        $this->assertArrayHasKey('prepaid_amount', $data);

        $url = "/api/v1/driver/orders/{$order->id}/restaurant-payment";
        $this->withToken($token)->postJson($url, ['amount' => '1.00'])->assertStatus(422);
        $this->withToken($token)->postJson($url, ['amount' => $payable, 'currency' => 'USD'])->assertStatus(422);
        $first = $this->withToken($token)->postJson($url, ['amount' => $payable, 'currency' => 'SYP', 'operation_id' => (string) Str::uuid()])->assertOk();
        $this->assertFalse($first->json('data.replayed'));
        $this->assertSame('confirmed', $first->json('data.order.payment.restaurant_payment.status'));
        $this->assertFalse($first->json('data.order.payment.restaurant_payment.can_confirm'));
        $this->withToken($token)->postJson($url, ['amount' => $payable])->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame(1, OrderRestaurantPayment::query()->where('order_id', $order->id)->count());
        $payment = OrderRestaurantPayment::query()->where('order_id', $order->id)->sole();
        $this->assertSame([DemoPeopleSeeder::driver(1)->id, (string) $order->restaurant_payable_amount, $order->currency_id],
            [$payment->driver_id, (string) $payment->amount, $payment->currency_id]);
        $this->assertNotNull($payment->confirmed_at);

        // Another driver: 404. An order without a snapshot (placed before the split): 409.
        $this->withToken($this->driverToken(2))->postJson($url, ['amount' => $payable])->assertNotFound();
        $legacy = Order::query()->where('order_number', 'DEMO-0033')->firstOrFail();
        $legacy->forceFill(['restaurant_payable_amount' => null])->save();
        $this->withToken($this->driverToken(3))->postJson("/api/v1/driver/orders/{$legacy->id}/restaurant-payment", ['amount' => '1.00'])->assertStatus(409);
        $this->assertNull($this->withToken($this->driverToken(3))->getJson("/api/v1/driver/orders/{$legacy->id}")->json('data.order.payment.restaurant_payable'));
    }

    public function test_settlements_offset_restaurant_payments_against_customer_cash_without_double_counting(): void
    {
        $admin = $this->admin();
        $order = $this->assigned($this->placeOrder());
        $token = $this->driverToken();
        $payable = $this->present((string) $order->restaurant_payable_amount);
        $this->withToken($token)->postJson("/api/v1/driver/orders/{$order->id}/restaurant-payment", ['amount' => $payable])->assertOk();
        $this->withToken($token)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        $this->withToken($token)->postJson("/api/v1/driver/orders/{$order->id}/deliver", ['cash_collected' => $this->present((string) $order->total)])->assertOk();

        $service = app(DriverCashSettlementService::class);
        $driver = DemoPeopleSeeder::driver(1);
        $settlement = $service->prepare($driver, $order->currency, now()->toDateString(), $admin);
        $settlement = $service->prepare($driver, $order->currency, now()->toDateString(), $admin);   // idempotent
        $this->assertTrue(Money::of((string) $settlement->expected_amount)->isEqualTo((string) $order->total), 'Customer cash counted once.');
        $this->assertTrue(Money::of((string) $settlement->restaurant_paid_amount)->isEqualTo((string) $order->restaurant_payable_amount), 'Restaurant payment counted once.');
        $net = Money::of((string) $order->total)->minus((string) $order->restaurant_payable_amount);
        $this->assertTrue(Money::of($settlement->remaining_amount)->isEqualTo($net));
        $this->assertSame('0.0000', $settlement->reimbursement_due_amount);

        $settlement = $service->recordPayment($settlement, Money::toStorage($net), null, $admin, (string) Str::uuid());
        $this->assertSame(DriverCashSettlement::STATUS_SETTLED, $settlement->status);
    }

    public function test_a_prepaid_order_leaves_a_reimbursement_due_to_the_driver(): void
    {
        $admin = $this->admin();
        $order = $this->assigned($this->placeOrder());
        $driver = DemoPeopleSeeder::driver(1);
        // The restaurant payment happened; no customer cash that day (e.g. a wallet order).
        OrderRestaurantPayment::query()->create([
            'order_id' => $order->id, 'driver_id' => $driver->id, 'store_id' => $this->branch->store_id, 'branch_id' => $this->branch->id,
            'currency_id' => $order->currency_id, 'amount' => (string) $order->restaurant_payable_amount, 'confirmed_at' => now(),
        ]);
        $service = app(DriverCashSettlementService::class);
        $settlement = $service->prepare($driver, $order->currency, now()->toDateString(), $admin);
        $this->assertSame('0.0000', $settlement->remaining_amount);
        $this->assertTrue(Money::of($settlement->reimbursement_due_amount)->isEqualTo((string) $order->restaurant_payable_amount));
        $this->assertSame(DriverCashSettlement::STATUS_OPEN, $settlement->status);

        $tooMuch = Money::toStorage(Money::of((string) $order->restaurant_payable_amount)->plus(1));
        try {
            $service->recordReimbursement($settlement, $tooMuch, null, $admin, (string) Str::uuid());
            $this->fail('A reimbursement above the amount owed is refused.');
        } catch (BusinessRuleException) {
            $this->addToAssertionCount(1);
        }
        $operation = (string) Str::uuid();
        $settlement = $service->recordReimbursement($settlement, (string) $order->restaurant_payable_amount, 'paid in cash', $admin, $operation);
        $settlement = $service->recordReimbursement($settlement, (string) $order->restaurant_payable_amount, 'paid in cash', $admin, $operation);   // retry
        $this->assertSame(DriverCashSettlement::STATUS_SETTLED, $settlement->status);
        $this->assertTrue(Money::of((string) $settlement->reimbursed_amount)->isEqualTo((string) $order->restaurant_payable_amount), 'Reimbursed once.');
        $this->assertSame('reimbursement', $settlement->receipts()->sole()->kind);
    }

    public function test_plus_percentages_cannot_exceed_the_restaurant_discount_in_the_dashboard(): void
    {
        $admin = $this->admin();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin_web');
        $store = $this->branch->store;

        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->fillForm(['restaurant_discount_percent' => 20, 'plus_discount_percent' => 25])->call('save')
            ->assertHasFormErrors(['plus_discount_percent']);
        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->fillForm(['restaurant_discount_percent' => 25, 'plus_discount_percent' => 25])->call('save')->assertHasNoFormErrors();
        $this->assertSame('25.00', (string) $store->fresh()->restaurant_discount_percent);
        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->fillForm(['restaurant_discount_percent' => null, 'plus_discount_percent' => 5])->call('save')
            ->assertHasFormErrors(['plus_discount_percent']);

        $plan = PlusPlan::query()->where('code', 'demo-plus-basic')->firstOrFail();
        $other = Store::query()->where('slug', 'demo-golden-bakery')->firstOrFail();
        $other->forceFill(['restaurant_discount_percent' => 8])->save();
        Livewire::test(StoreDiscountsRelationManager::class, ['ownerRecord' => $plan, 'pageClass' => EditPlusPlan::class])
            ->callAction(TestAction::make('create')->table(), ['store_id' => $other->id, 'discount_type' => 'percent', 'discount_value' => '9', 'is_active' => true])
            ->assertHasFormErrors(['store_id']);
        Livewire::test(StoreDiscountsRelationManager::class, ['ownerRecord' => $plan, 'pageClass' => EditPlusPlan::class])
            ->callAction(TestAction::make('create')->table(), ['store_id' => $other->id, 'discount_type' => 'percent', 'discount_value' => '8', 'is_active' => true])
            ->assertHasNoFormErrors();
    }

    public function test_the_admin_order_view_shows_the_internal_split(): void
    {
        $order = $this->placeOrder();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin(), 'admin_web');
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertOk()->assertSee(__('admin.restaurant_terms.order_section'))->assertSee(__('admin.restaurant_terms.payable'));
    }
}
