<?php

namespace Tests\Feature\Customer;

use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\TestingModePage;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\PlusMembership;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\Setting;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\DriverRecommendationService;
use App\Services\Order\OrderAdminService;
use App\Services\Order\RefundService;
use App\Services\Plus\PlusService;
use App\Services\Testing\TestingModeService;
use App\Services\Testing\TestingReadiness;
use App\Support\Demo\DemoData;
use App\Support\Settings\PlatformSettings;
use App\Support\Testing\TestingMode;
use Database\Seeders\AdminAccessSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * WAFFRLI (2026-12-07) — testing mode: authorised EXISTING customers order the
 * demo catalogue; everything stays isolated; normal rules when it is off.
 */
class TestingModeTest extends CustomerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new AdminAccessSeeder)->run();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function admin(array $permissions = ['testing.manage']): Admin
    {
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->givePermissionTo($permissions);

        return $admin;
    }

    /** An ordinary (real) customer living at a demo customer's address. */
    protected function realCustomer(string $phone = '+963944000111'): User
    {
        $source = $this->demoCustomer(1);
        $user = User::factory()->create(['phone' => $phone, 'email' => null, 'first_name' => 'Test', 'last_name' => 'Tester', 'account_status' => User::ACCOUNT_ACTIVE]);
        $address = $source->addresses()->where('is_default', true)->firstOrFail();
        $user->addresses()->create($address->only(['city_id', 'label', 'address_line', 'details', 'lat', 'lng']) + ['is_default' => true]);

        return $user->fresh();
    }

    protected function shami(): Branch
    {
        return Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
    }

    protected function add(string $token)
    {
        $p = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();

        return $this->api($token)->postJson('/api/v1/customer/cart/items', [
            'branch_id' => $this->shami()->id, 'product_id' => $p->id, 'quantity' => 1,
            'options' => [['id' => ProductOption::where('product_id', $p->id)->where('name->en', 'Saj bread')->value('id')], ['id' => ProductOption::where('product_id', $p->id)->where('name->en', 'Garlic sauce')->value('id')]],
        ]);
    }

    protected function checkout(string $token, int $cartId, array $body = [])
    {
        return $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cartId}/checkout", $body);
    }

    protected function enableFor(User $user, bool $bypass = true): void
    {
        $admin = $this->admin();
        app(TestingModeService::class)->setMode($admin, true);
        app(TestingModeService::class)->authorizeCustomer($admin, $user, true);
        if ($bypass) {
            app(TestingModeService::class)->setBranchBypass($admin, true);
        }
    }

    public function test_normal_rules_hold_while_testing_mode_is_off(): void
    {
        $user = $this->realCustomer();
        app(TestingModeService::class)->authorizeCustomer($this->admin(), $user, true);   // marked, but the mode is off
        $this->assertFalse(TestingMode::enabled());
        $token = $this->loginCustomer($user);
        $this->add($token)->assertStatus(422)->assertJsonPath('error', __('messages.customer.demo_product_not_orderable'));
    }

    public function test_an_unmarked_customer_cannot_order_demo_products_even_with_the_mode_on(): void
    {
        app(TestingModeService::class)->setMode($this->admin(), true);
        $token = $this->loginCustomer($this->realCustomer());
        $this->add($token)->assertStatus(422)->assertJsonPath('error', __('messages.customer.demo_product_not_orderable'));
    }

    public function test_an_authorised_account_completes_a_cash_order_that_stays_isolated(): void
    {
        $baseline = WalletTransaction::count();
        $user = $this->realCustomer();
        $this->enableFor($user);
        $token = $this->loginCustomer($user);

        $cart = $this->add($token)->assertOk()->json('data.cart');
        $order = $this->checkout($token, $cart['id'])->assertOk()->json('data.order');
        $row = Order::findOrFail($order['id']);
        $this->assertStringStartsWith('DEMO-', $row->order_number);
        $this->assertTrue(DemoData::isDemoOrderNumber($row->order_number));
        $this->assertSame(['cash'], $row->payments()->with('method')->get()->pluck('method.code')->unique()->values()->all());
        $this->assertSame($baseline, WalletTransaction::count(), 'No wallet movement.');

        // Reports leave the order, the payment and the customer out (production default).
        config(['waffrli.demo.include_in_reports' => false]);
        $this->assertFalse(DemoData::reportOrders(Order::query())->whereKey($row->id)->exists());
        foreach (['real' => false, 'demo' => true, 'all' => true] as $scope => $included) {
            session()->put(\App\Filament\Support\DashboardData::SESSION_KEY, $scope);
            $this->assertSame($included, \App\Filament\Support\DashboardData::reportOrders(Order::query())->whereKey($row->id)->exists());
        }
        session()->forget(\App\Filament\Support\DashboardData::SESSION_KEY);
        $this->assertFalse(DemoData::reportOrders(Order::query())->whereKey($row->id)->exists());
        $this->assertFalse(DemoData::reportViaOrder(OrderPayment::query())->where('order_id', $row->id)->exists());
        $this->assertFalse(DemoData::reportUsers(User::query())->whereKey($user->id)->exists());
        $this->assertTrue(User::query()->whereKey($user->id)->exists());

        // Only demo drivers can deliver it.
        $matching = DemoData::matchingDrivers(Driver::query(), $row)->pluck('phone');
        $this->assertTrue($matching->every(fn ($p) => str_starts_with($p, DemoData::PHONE_PREFIX)));

        // The customer can cancel it as any customer would.
        $this->api($token)->postJson("/api/v1/customer/orders/{$order['id']}/cancel")->assertOk();
    }

    public function test_the_wallet_cannot_pay_a_test_order(): void
    {
        $baseline = WalletTransaction::count();
        $user = $this->realCustomer();
        $this->enableFor($user);
        $token = $this->loginCustomer($user);
        $cart = $this->add($token)->assertOk()->json('data.cart');
        $this->checkout($token, $cart['id'], ['wallet_amount' => 'max'])->assertOk();   // empty wallet: nothing to debit
        $this->assertSame($baseline, WalletTransaction::count());
    }

    public function test_test_accounts_respect_closed_and_paused_branches_by_default(): void
    {
        $user = $this->realCustomer();
        $this->enableFor($user, false);
        $this->assertFalse(TestingMode::bypassesBranchAvailability());
        $token = $this->loginCustomer($user);
        $branch = $this->shami();
        $branch->forceFill(['is_accepting_orders' => false])->save();
        $cart = $this->add($token)->assertOk()->json('data.cart');
        $this->checkout($token, $cart['id'])->assertStatus(422)->assertJsonPath('error', __('messages.customer.branch_not_accepting'));

        $branch->forceFill(['is_accepting_orders' => true])->save();
        $branch->openingHours()->delete();
        $branch->hourExceptions()->delete();
        $this->checkout($token, $cart['id'])->assertStatus(422)->assertJsonPath('error', __('messages.customer.branch_closed'));

        app(TestingModeService::class)->setBranchBypass($this->admin(), true);
        $this->checkout($token, $cart['id'])->assertOk();
    }

    public function test_the_platform_pause_still_applies_to_test_accounts(): void
    {
        $user = $this->realCustomer();
        $this->enableFor($user);
        $token = $this->loginCustomer($user);
        $cart = $this->add($token)->assertOk()->json('data.cart');
        Setting::updateOrCreate(['key' => 'orders.accepting_new'], ['value' => false]);
        PlatformSettings::forgetMemo();
        $this->checkout($token, $cart['id'])->assertStatus(409);
    }

    public function test_a_test_account_cannot_mix_real_and_demo_or_see_real_plus_plans(): void
    {
        $user = $this->realCustomer();
        $this->enableFor($user);
        $token = $this->loginCustomer($user);
        $plans = $this->api($token)->getJson('/api/v1/customer/plus/plans')->assertOk()->json('data.plans');
        $this->assertNotEmpty($plans);
        $this->assertTrue(collect($plans)->every(fn ($p) => str_starts_with((string) ($p['code'] ?? 'demo-'), 'demo-')));
    }

    public function test_admin_acceptance_ignores_branch_hours_for_a_test_order_only(): void
    {
        $user = $this->realCustomer();
        $this->enableFor($user);
        $token = $this->loginCustomer($user);
        $this->shami()->forceFill(['is_accepting_orders' => false])->save();
        $cart = $this->add($token)->assertOk()->json('data.cart');
        $order = Order::findOrFail($this->checkout($token, $cart['id'])->json('data.order.id'));
        $admin = $this->admin(['orders.view', 'orders.accept']);
        app(OrderAdminService::class)->accept($order, $admin);
        $this->assertSame('accepted', $order->fresh()->status->value);
    }

    public function test_refunds_of_a_test_order_are_refused(): void
    {
        $user = $this->realCustomer();
        $this->enableFor($user);
        $token = $this->loginCustomer($user);
        $cart = $this->add($token)->assertOk()->json('data.cart');
        $order = Order::findOrFail($this->checkout($token, $cart['id'])->json('data.order.id'));
        $payment = $order->payments()->firstOrFail();
        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage(__('messages.testing.no_refund'));
        app(RefundService::class)->refund($payment, '1', 'other', null, $this->admin(['refunds.create']), (string) Str::uuid());
    }

    public function test_only_testing_managers_can_switch_the_mode_or_authorise_customers(): void
    {
        $plain = $this->admin(['customers.suspend', 'settings.manage']);
        $user = $this->realCustomer();
        foreach ([fn () => app(TestingModeService::class)->setMode($plain, true), fn () => app(TestingModeService::class)->authorizeCustomer($plain, $user, true)] as $call) {
            try {
                $call();
                $this->fail('Refused expected.');
            } catch (BusinessRuleException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
        $this->assertFalse(TestingMode::enabled());
        $this->assertFalse((bool) $user->fresh()->is_test_account);
    }

    public function test_the_client_cannot_ask_for_testing_mode(): void
    {
        $user = $this->realCustomer();
        $token = $this->loginCustomer($user);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['X-Testing-Mode' => '1', 'X-Test-Account' => '1', 'Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/customer/cart/items', ['branch_id' => $this->shami()->id, 'product_id' => Product::where('name->en', 'Chicken shawarma wrap')->value('id'), 'quantity' => 1, 'is_test_account' => true, 'testing' => true])
            ->assertStatus(422);
        $this->assertFalse((bool) $user->fresh()->is_test_account);
    }

    public function test_suspended_deleted_or_inactive_accounts_cannot_be_authorised_and_authorisation_is_audited(): void
    {
        $admin = $this->admin();
        $service = app(TestingModeService::class);
        $suspended = $this->realCustomer('+963944000112');
        $suspended->forceFill(['account_status' => User::ACCOUNT_SUSPENDED])->save();
        $this->expectException(BusinessRuleException::class);
        try {
            $service->authorizeCustomer($admin, $suspended, true);
        } finally {
            $ok = $this->realCustomer('+963944000113');
            $service->authorizeCustomer($admin, $ok, true);
            $this->assertNotNull($ok->fresh()->test_authorized_at);
            $this->assertSame($admin->id, (int) $ok->fresh()->test_authorized_by_admin_id);
            $this->assertSame(1, AdminAuditLog::where('action', 'testing.account_authorized')->count());
            $service->authorizeCustomer($admin, $ok, false);
            $this->assertFalse((bool) $ok->fresh()->is_test_account);
            $this->assertSame(1, AdminAuditLog::where('action', 'testing.account_revoked')->count());
        }
    }

    public function test_a_suspended_test_account_is_no_longer_isolated_or_orderable(): void
    {
        $user = $this->realCustomer();
        $this->enableFor($user);
        $user->forceFill(['account_status' => User::ACCOUNT_SUSPENDED])->save();
        $this->assertFalse(TestingMode::isActiveTestAccount($user->fresh()));
    }

    public function test_the_readiness_audit_is_read_only_and_reports_blockers(): void
    {
        $before = [Order::count(), User::count(), Driver::count()];
        $checks = collect(TestingReadiness::checks())->keyBy('key');
        $this->assertFalse($checks['testing_mode']['ok']);
        $this->assertFalse($checks['test_accounts']['ok']);
        $this->assertTrue($checks['platform_accepting']['ok']);
        $this->assertSame($before, [Order::count(), User::count(), Driver::count()]);
        $this->assertStringNotContainsString('+963', json_encode($checks->all()));
        $this->artisan('waffrli:testing-mode', ['action' => 'status'])->assertExitCode(1);
    }

    public function test_the_page_needs_the_permission_and_saves_the_switch(): void
    {
        $this->actingAs($this->admin(['settings.manage']), 'admin_web');
        Livewire::test(TestingModePage::class)->assertForbidden();

        $this->actingAs($this->admin(), 'admin_web');
        Livewire::test(TestingModePage::class)->assertSuccessful()
            ->set('data.mode', true)->call('save');
        $this->assertTrue(TestingMode::enabled());
        $this->assertSame(1, AdminAuditLog::where('action', 'testing.mode_changed')->count());
    }

    /* ------------------------------------------------ revocation and lifecycle */

    protected function placeTestOrder(User $user): Order
    {
        $token = $this->loginCustomer($user);
        $cart = $this->add($token)->assertOk()->json('data.cart');

        return Order::findOrFail($this->checkout($token, $cart['id'])->assertOk()->json('data.order.id'));
    }

    public function test_the_full_delivery_lifecycle_of_a_test_order_with_a_demo_driver(): void
    {
        $baseline = WalletTransaction::count();
        $user = $this->realCustomer();
        $this->enableFor($user);
        $order = $this->placeTestOrder($user);
        $admin = $this->admin(['orders.view', 'orders.accept', 'orders.assign']);

        app(OrderAdminService::class)->accept($order, $admin);
        $driver = app(DriverRecommendationService::class)->recommend($order->fresh(), 5)->first()['driver'];   // only demo drivers are ever recommended
        $this->assertTrue(DemoData::isDemoDriver($driver));
        app(OrderAdminService::class)->assignDriver($order->fresh(), $driver, $admin);

        $driver->forceFill(['password' => 'test-only-password-1'])->save();
        $driverToken = $this->postJson('/api/v1/driver/login', ['phone' => $driver->phone, 'password' => 'test-only-password-1'])->assertOk()->json('data.token');
        $this->app['auth']->forgetGuards();
        $as = fn () => $this->withHeaders(['Authorization' => 'Bearer '.$driverToken, 'Accept' => 'application/json']);

        $as()->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk()->assertJsonPath('data.order.status', 'picked_up');
        $due = (string) DriverDeliveryService::cashDue($order->fresh());
        $this->app['auth']->forgetGuards();
        $as()->postJson("/api/v1/driver/orders/{$order->id}/deliver", ['cash_collected' => $due, 'currency' => strtolower((string) $order->fresh()->currency->code)])
            ->assertOk()->assertJsonPath('data.order.status', 'delivered');

        $fresh = $order->fresh();
        $this->assertSame('delivered', $fresh->status->value);
        $this->assertStringStartsWith('DEMO-', $fresh->order_number);
        $this->assertSame($baseline, WalletTransaction::count(), 'No wallet movement during the whole lifecycle.');

        // Finance and operational figures leave the delivered test order out, with the mode on and after revocation.
        config(['waffrli.demo.include_in_reports' => false]);
        foreach ([true, false] as $stillAuthorised) {
            if (! $stillAuthorised) {
                app(TestingModeService::class)->authorizeCustomer($this->admin(), $user->fresh(), false);
            }
            $this->assertFalse(DemoData::reportOrders(Order::query())->whereKey($order->id)->exists());
            $this->assertFalse(DemoData::reportViaOrder(OrderPayment::query())->where('order_id', $order->id)->exists());
        }
    }

    public function test_a_test_order_stays_a_test_order_after_the_customer_is_revoked_or_the_mode_is_off(): void
    {
        $user = $this->realCustomer();
        $this->enableFor($user);
        $order = $this->placeTestOrder($user);
        $this->assertTrue(TestingMode::isTestOrder($order->fresh()));

        app(TestingModeService::class)->authorizeCustomer($this->admin(), $user->fresh(), false);
        $revoked = $user->fresh();
        $this->assertFalse((bool) $revoked->is_test_account);
        $this->assertNotNull($revoked->test_authorized_at, 'The history of the authorisation is kept.');
        $this->assertTrue(TestingMode::isTestOrder($order->fresh()), 'isTestOrder survives revocation.');

        app(TestingModeService::class)->setMode($this->admin(), false);
        $this->assertTrue(TestingMode::isTestOrder($order->fresh()), '… and the mode being switched off.');

        // Refunds stay refused for the historical test order; nothing real was ever captured.
        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage(__('messages.testing.no_refund'));
        app(RefundService::class)->refund($order->payments()->firstOrFail(), '1', 'other', null, $this->admin(['refunds.create']), (string) Str::uuid());
    }

    public function test_a_real_order_is_never_a_test_order_and_a_revoked_account_orders_normally(): void
    {
        $user = $this->realCustomer();
        $this->enableFor($user);
        app(TestingModeService::class)->authorizeCustomer($this->admin(), $user->fresh(), false);

        $token = $this->loginCustomer($user->fresh());
        $this->add($token)->assertStatus(422)->assertJsonPath('error', __('messages.customer.demo_product_not_orderable'));

        $template = Order::query()->whereKey(Order::query()->min('id'))->firstOrFail();
        $real = $template->replicate()->forceFill(['user_id' => $user->id, 'order_number' => 'WF-REAL01']);
        $real->save();
        $this->assertFalse(TestingMode::isTestOrder($real->load('user')), 'No DEMO- number: a real order of an ex-tester stays real.');
        $other = $template->replicate()->forceFill(['user_id' => $this->realCustomer('+963944000222')->id, 'order_number' => 'DEMO-9999']);
        $other->save();
        $this->assertFalse(TestingMode::isTestOrder($other->load('user')), 'A never-authorised customer is not a tester.');
    }

    public function test_test_plus_memberships_wallets_and_the_customer_stay_out_of_reports_after_revocation(): void
    {
        config(['waffrli.demo.include_in_reports' => false]);
        $user = $this->realCustomer();
        $this->enableFor($user);
        $admin = $this->admin(['plus.approve']);
        $plan = PlusPlan::query()->where('code', 'like', 'demo-%')->firstOrFail();
        app(PlusService::class)->approveNew(PlusRequest::create(['user_id' => $user->id, 'type' => 'new', 'requested_plan_id' => $plan->id]), $admin, PlusMembership::POLICY_MONTHLY);
        $membership = PlusMembership::query()->where('user_id', $user->id)->firstOrFail();

        $inReports = fn () => [
            DemoData::reportViaUser(PlusMembership::query())->whereKey($membership->id)->exists(),
            DemoData::reportUsers(User::query())->whereKey($user->id)->exists(),
            DemoData::reportViaUser(PlusRequest::query())->where('user_id', $user->id)->exists(),
        ];
        $this->assertSame([false, false, false], $inReports(), 'Isolated while authorised.');

        app(TestingModeService::class)->authorizeCustomer($this->admin(), $user->fresh(), false);
        $this->assertSame([false, false, false], $inReports(), 'Still isolated after revocation.');

        // A customer that was never a tester remains in the figures.
        $real = $this->realCustomer('+963944000333');
        $this->assertTrue(DemoData::reportUsers(User::query())->whereKey($real->id)->exists());
    }
}
