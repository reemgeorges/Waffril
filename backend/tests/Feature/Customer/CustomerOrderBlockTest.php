<?php

namespace Tests\Feature\Customer;

use App\Filament\Resources\CustomerOrderBlocks\Pages\ManageCustomerOrderBlocks;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Branch;
use App\Models\CustomerOrderBlock;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\User;
use App\Services\Customer\CustomerOrderBlockService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * 2026-12-20 — blocking customers from ordering, by account or phone: new
 * orders are refused on the single order-creation path, existing orders
 * stay, login and history keep working, unblocking is immediate, and
 * every change is audited.
 */
class CustomerOrderBlockTest extends CustomerTestCase
{
    protected function admin(): Admin
    {
        $this->seed(AdminAccessSeeder::class);
        $admin = Admin::query()->create(['name' => 'Ops', 'email' => 'ops@example.test', 'password' => 'secret-password-1', 'is_active' => true]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);

        return $admin;
    }

    /** Adds one shawarma wrap at the demo grill and checks the cart out. */
    protected function checkout(string $token)
    {
        $branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $product = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $option = fn (string $en) => ProductOption::where('product_id', $product->id)->where('name->en', $en)->valueOrFail('id');
        $cart = $this->api($token)->postJson('/api/v1/customer/cart/items', [
            'branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 1,
            'options' => [['id' => $option('Saj bread')], ['id' => $option('Garlic sauce')]],
        ])->assertOk()->json('data.cart');

        return $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout");
    }

    public function test_a_blocked_customer_cannot_place_an_order_but_keeps_everything_else(): void
    {
        $user = $this->demoCustomer(6);
        $before = Order::query()->where('user_id', $user->id)->pluck('status', 'id')->all();
        $block = app(CustomerOrderBlockService::class)->blockUser($user, 'Repeated fake orders', null);

        $token = $this->loginCustomer($user);
        $this->api($token)->getJson('/api/v1/customer/me')->assertOk()->assertJsonPath('data.user.can_place_orders', false);
        $this->api($token)->getJson('/api/v1/customer/orders')->assertOk();
        $this->checkout($token)->assertStatus(403)->assertJsonPath('error', __('messages.customer.ordering_blocked'));
        $this->withHeaders(['Accept-Language' => 'ar']);
        $this->checkout($token)->assertStatus(403)->assertJsonPath('error', fn ($e) => str_contains((string) $e, 'خدمة العملاء'));

        // Existing orders untouched, nothing new created.
        $this->assertSame($before, Order::query()->where('user_id', $user->id)->pluck('status', 'id')->all());

        // Unblocking takes effect on the very next request.
        app(CustomerOrderBlockService::class)->unblock($block, null);
        $this->checkout($token)->assertOk();
        $this->assertCount(count($before) + 1, Order::query()->where('user_id', $user->id)->get());
    }

    public function test_a_phone_block_applies_to_any_spelling_and_to_a_recreated_account(): void
    {
        $user = $this->demoCustomer(2);
        $national = '0'.substr((string) $user->phone, 4);
        $block = app(CustomerOrderBlockService::class)->blockPhone($national, 'Abuse', null);
        $this->assertSame($user->phone, $block->phone);
        $this->assertSame($user->id, $block->user_id);
        $this->assertTrue(app(CustomerOrderBlockService::class)->isBlocked($user));

        // Same phone on a different (re-created) account row is still blocked.
        $user->forceFill(['phone' => null])->save();
        $user->delete();
        $new = (new User)->forceFill(['phone' => $block->phone, 'name' => 'New Account', 'first_name' => 'New', 'last_name' => 'Account', 'password' => 'unused-password-1', 'account_status' => User::ACCOUNT_ACTIVE]);
        $new->save();
        $this->assertTrue(app(CustomerOrderBlockService::class)->isBlocked($new));

        // A phone without any account can be blocked too.
        $orphan = app(CustomerOrderBlockService::class)->blockPhone('+963 944 000 111', 'Prank calls', null);
        $this->assertNull($orphan->user_id);
        $this->assertSame('+963944000111', $orphan->phone);
    }

    public function test_unblocking_takes_effect_immediately_and_history_is_kept(): void
    {
        $user = $this->demoCustomer(1);
        $service = app(CustomerOrderBlockService::class);
        $block = $service->blockUser($user, 'Check', null);
        $this->assertSame($block->id, $service->blockUser($user, 'Again', null)->id, 'One active block per phone.');

        $service->unblock($block, null, 'Resolved by phone');
        $this->assertFalse($service->isBlocked($user->fresh()));
        $this->assertSame(1, CustomerOrderBlock::query()->count());
        $this->assertNotNull($block->fresh()->unblocked_at);

        $token = $this->loginCustomer($user);
        $this->api($token)->getJson('/api/v1/customer/me')->assertOk()->assertJsonPath('data.user.can_place_orders', true);
        $this->assertSame(2, AdminAuditLog::query()->whereIn('action', ['customer.ordering_blocked', 'customer.ordering_unblocked'])->count());
    }

    public function test_admin_actions_filters_and_permissions(): void
    {
        $admin = $this->admin();
        $user = $this->demoCustomer(1);
        $this->actingAs($admin, 'admin_web');

        Livewire::test(ViewCustomer::class, ['record' => $user->getRouteKey()])
            ->callAction('blockOrdering', ['reason' => 'Fraud review'])->assertHasNoFormErrors();
        $this->assertTrue(app(CustomerOrderBlockService::class)->isBlocked($user));
        $this->assertSame($admin->id, CustomerOrderBlock::query()->firstOrFail()->blocked_by_admin_id);

        Livewire::test(ListCustomers::class)
            ->filterTable('ordering_blocked', true)->assertCanSeeTableRecords([$user])
            ->assertCanNotSeeTableRecords(User::query()->whereKeyNot($user->id)->limit(3)->get());

        Livewire::test(ManageCustomerOrderBlocks::class)
            ->callAction('blockPhone', ['phone' => '0955123456', 'reason' => 'No account yet'])->assertHasNoFormErrors()
            ->callAction('blockPhone', ['phone' => '+12025550123', 'reason' => 'Foreign'])->assertHasFormErrors(['phone']);
        $this->assertNotNull(app(CustomerOrderBlockService::class)->activeForPhone('+963955123456'));

        Livewire::test(ViewCustomer::class, ['record' => $user->getRouteKey()])
            ->callAction('unblockOrdering', ['note' => 'Cleared'])->assertHasNoFormErrors();
        $this->assertFalse(app(CustomerOrderBlockService::class)->isBlocked($user));

        // An employee without customers.block_ordering sees no block action.
        $employee = Admin::query()->create(['name' => 'Viewer', 'email' => 'viewer@example.test', 'password' => 'secret-password-1', 'is_active' => true]);
        $employee->givePermissionTo('customers.view');
        $this->actingAs($employee, 'admin_web');
        Livewire::test(ViewCustomer::class, ['record' => $user->getRouteKey()])->assertActionHidden('blockOrdering');
        Livewire::test(ManageCustomerOrderBlocks::class)->assertActionHidden('blockPhone');
    }
}
