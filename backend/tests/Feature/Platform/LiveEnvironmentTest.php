<?php

namespace Tests\Feature\Platform;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * WAFFRLI (2026-12-12) — ONE LIVE ENVIRONMENT. Former test customers follow
 * every production rule, the stage-1 migration only switches the old
 * classification off (no business row lost or changed), and no demo/testing
 * command, route, page or label remains.
 */
class LiveEnvironmentTest extends CustomerTestCase
{
    /** Puts a customer and the platform back into the retired "testing" state, as it may still exist in production data. */
    protected function markAsFormerTestCustomer(User $user): void
    {
        // Stage 2 dropped the columns; bring the pre-contract schema back as production had it.
        $this->contractMigration()->down();
        DB::table('users')->where('id', $user->id)->update(['is_test_account' => true, 'test_authorized_at' => now()]);
        foreach (['testing.mode_enabled', 'testing.bypass_branch_availability'] as $key) {
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => json_encode(true), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function shami(): Branch
    {
        return Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
    }

    protected function cart(string $token): array
    {
        $p = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $option = fn (string $en) => ProductOption::where('product_id', $p->id)->where('name->en', $en)->valueOrFail('id');

        return $this->api($token)->postJson('/api/v1/customer/cart/items', [
            'branch_id' => $this->shami()->id, 'product_id' => $p->id, 'quantity' => 1,
            'options' => [['id' => $option('Saj bread')], ['id' => $option('Garlic sauce')]],
        ])->assertOk()->json('data.cart');
    }

    protected function checkout(string $token, int $cartId)
    {
        return $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cartId}/checkout");
    }

    public function test_a_former_test_customer_obeys_branch_rules_and_gets_an_ordinary_order(): void
    {
        $user = $this->demoCustomer(6);
        $this->markAsFormerTestCustomer($user);
        $token = $this->loginCustomer($user);
        $cart = $this->cart($token);

        $this->shami()->update(['is_accepting_orders' => false]);
        $this->checkout($token, $cart['id'])->assertStatus(422)->assertJsonPath('error', __('messages.customer.branch_not_accepting'));

        $this->shami()->update(['is_accepting_orders' => true]);
        $order = Order::findOrFail($this->checkout($token, $cart['id'])->assertOk()->json('data.order.id'));
        $this->assertStringStartsNotWith('DEMO-', $order->order_number, 'An ordinary order number, like every customer.');
    }

    protected function contractMigration(): object
    {
        return require database_path('migrations/2026_12_13_100000_drop_test_account_and_demo_registry.php');
    }

    public function test_stage_one_migration_only_switches_the_classification_off(): void
    {
        $former = $this->demoCustomer(3);
        $this->markAsFormerTestCustomer($former);
        $before = $this->snapshot();

        (require database_path('migrations/2026_12_12_100000_convert_test_accounts_to_live_customers.php'))->up();

        $this->assertSame(0, DB::table('users')->where('is_test_account', true)->count());
        $this->assertSame(0, DB::table('users')->whereNotNull('test_authorized_at')->count());
        $this->assertSame(0, DB::table('settings')->where('key', 'like', 'testing.%')->count());
        $after = $this->snapshot();
        unset($before['settings'], $after['settings']);
        $this->assertSame($before, $after, 'Every business row, id, relationship and balance is unchanged.');
        $this->assertSame($former->account_status, $former->fresh()->account_status);
    }

    public function test_stage_two_drops_only_the_retired_structures(): void
    {
        $former = $this->demoCustomer(3);
        $this->markAsFormerTestCustomer($former);
        DB::table('demo_records')->insert(['demo_key' => 'store:x', 'model_type' => 'store', 'model_id' => 1, 'action' => 'created', 'created_at' => now(), 'updated_at' => now()]);
        $permission = Permission::findOrCreate('testing.manage', 'admin');
        $role = Role::findOrCreate('former-testers', 'admin');
        $role->givePermissionTo($permission);
        (require database_path('migrations/2026_12_12_100000_convert_test_accounts_to_live_customers.php'))->up();
        $before = $this->snapshot();

        $this->contractMigration()->up();
        $this->contractMigration()->up(); // idempotent

        $this->assertFalse(Schema::hasColumn('users', 'is_test_account'));
        $this->assertFalse(Schema::hasColumn('users', 'test_authorized_at'));
        $this->assertFalse(Schema::hasColumn('users', 'test_authorized_by_admin_id'));
        $this->assertFalse(Schema::hasTable('demo_records'));
        $this->assertSame(0, DB::table('permissions')->where('name', 'testing.manage')->count());
        $this->assertTrue($role->fresh()->exists, 'The role itself is kept, only the retired grant goes.');
        $this->assertSame($before, $this->snapshot(), 'Every business row, id, relationship and balance is unchanged.');
        $this->assertSame($former->account_status, $former->fresh()->account_status);
    }

    /** @return array<string, mixed> */
    protected function snapshot(): array
    {
        $ids = fn (string $table) => DB::table($table)->orderBy('id')->pluck('id')->all();

        return [
            'users' => $ids('users'), 'orders' => $ids('orders'), 'order_items' => $ids('order_items'),
            'order_payments' => DB::table('order_payments')->orderBy('id')->get(['id', 'order_id', 'amount', 'collected_amount', 'status'])->map(fn ($r) => (array) $r)->all(),
            'wallets' => DB::table('wallets')->orderBy('id')->get(['id', 'user_id', 'currency_id', 'balance'])->map(fn ($r) => (array) $r)->all(),
            'wallet_transactions' => $ids('wallet_transactions'),
            'plus_memberships' => $ids('plus_memberships'), 'plus_cycles' => $ids('plus_cycles'),
            'stores' => $ids('stores'), 'branches' => $ids('branches'), 'products' => $ids('products'), 'drivers' => $ids('drivers'),
            'cities' => $ids('cities'), 'offers' => $ids('offers'),
            'order_numbers' => DB::table('orders')->orderBy('id')->pluck('order_number')->all(),
            'statuses' => DB::table('users')->orderBy('id')->pluck('account_status')->all(),
            'settings' => $ids('settings'),
        ];
    }

    public function test_no_demo_or_testing_command_route_or_page_remains(): void
    {
        $commands = array_keys(Artisan::all());
        foreach (['waffrli:demo-data', 'waffrli:testing-mode', 'waffrli:demo-driver-password'] as $gone) {
            $this->assertNotContains($gone, $commands);
        }
        $uris = collect(Route::getRoutes()->getRoutes())->map->uri()->all();
        $this->assertNotContains('api/v1/dev/otp', $uris);
        $this->assertEmpty(array_filter($uris, fn ($u) => str_contains($u, 'testing-mode')));
        foreach (['App\Support\Testing\TestingMode', 'App\Support\Demo\DemoData', 'App\Models\DemoRecord', 'App\Services\Demo\DemoDataPurger',
            'App\Services\Demo\DemoRegistry', 'App\Services\Customer\Auth\FixedTestOtp'] as $class) {
            $this->assertFalse(class_exists($class), "{$class} is gone.");
        }
    }

    public function test_the_dashboard_has_no_demo_switch_and_counts_every_customer(): void
    {
        (new AdminAccessSeeder)->run();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $html = $this->actingAs($admin, 'admin_web')->get('/admin')->assertOk()->getContent();
        foreach (['setDashboardScope', 'بيانات تجريبية', 'التجريبية', 'Demo data', 'وضع الاختبار'] as $label) {
            $this->assertStringNotContainsString($label, $html);
        }
    }
}
