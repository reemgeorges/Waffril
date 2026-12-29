<?php

namespace Tests\Feature\Customer;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\OrderPickup;
use App\Models\Product;
use App\Models\StoreAccount;
use App\Models\User;
use App\Services\Order\OrderAdminService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * WAFFRLI (2027-01-02) — self-pickup tests: SYP as in production, one demo
 * branch with pickup turned on, its restaurant giving the platform 10 %, and
 * a store account. Amounts in requests are new SYP, in the database old SYP.
 */
abstract class PickupTestCase extends CustomerTestCase
{
    protected Branch $branch;

    protected Admin $admin;

    protected User $customer;

    protected string $token;

    protected StoreAccount $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-23 12:00:00', 'Asia/Damascus'));
        config(['waffrli.currency.customer_currencies' => ['SYP'], 'waffrli.currency.operational_default' => 'SYP']);
        (new AdminAccessSeeder)->run();
        $this->admin = tap(Admin::factory()->create(['is_active' => true]), fn (Admin $a) => $a->assignRole(Admin::SUPER_ADMIN_ROLE));
        $this->branch = Branch::query()->whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->with('store')->firstOrFail();
        $this->branch->forceFill(['pickup_enabled' => true, 'min_order_amount' => null, 'store_app_enabled' => true])->save();
        $this->branch->store->forceFill(['store_app_enabled' => true, 'restaurant_discount_percent' => 10])->save();
        $this->manager = $this->account();
        $this->customer = $this->demoCustomer(6);
        $this->token = $this->loginCustomer($this->customer);
    }

    protected function account(array $branches = [], ?int $storeId = null): StoreAccount
    {
        $account = new StoreAccount;
        $account->forceFill(['store_id' => $storeId ?? $this->branch->store_id, 'username' => 'user-'.Str::lower(Str::random(8)), 'name' => 'Counter', 'role' => $branches === [] ? 'manager' : 'employee',
            'language' => 'en', 'password' => 'store-test-password-1', 'must_change_password' => false, 'all_branches' => $branches === [], 'is_active' => true])->save();
        $account->branches()->sync(collect($branches)->pluck('id')->all());

        return $account->fresh();
    }

    protected function product(string $price = '10000', array $attributes = []): Product
    {
        $product = Product::query()->create($attributes + ['store_id' => $this->branch->store_id, 'name' => ['en' => 'Meal', 'ar' => 'وجبة'], 'is_active' => true]);
        BranchProduct::query()->create(['branch_id' => $this->branch->id, 'product_id' => $product->id, 'price' => '1', 'price_currency' => 'SYP', 'price_amount' => $price, 'is_available' => true]);

        return $product;
    }

    protected function cart(?Product $product = null, int $quantity = 1): array
    {
        return $this->api($this->token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $this->branch->id, 'product_id' => ($product ?? $this->product())->id, 'quantity' => $quantity])
            ->assertOk()->json('data.cart');
    }

    protected function checkout(int $cartId, array $data = [], ?string $key = null): TestResponse
    {
        return $this->api($this->token)->withHeaders(['Idempotency-Key' => $key ?? (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cartId}/checkout", $data);
    }

    /** A pickup order of 100 new SYP (10 000 stored) unless another cart is given. */
    protected function placed(array $data = [], ?array $cart = null): Order
    {
        return Order::query()->findOrFail($this->checkout(($cart ?? $this->cart())['id'], ['fulfillment_method' => 'pickup'] + $data)->assertOk()->json('data.order.id'));
    }

    protected function store(?StoreAccount $account = null): static
    {
        return $this->api(($account ?? $this->manager)->createToken('test', ['store'])->plainTextToken);
    }

    protected function preparing(?Order $order = null, int $minutes = 20): Order
    {
        $order ??= $this->placed();
        app(OrderAdminService::class)->accept($order->fresh(), $this->admin);
        $this->store()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => $minutes])->assertOk();

        return $order->fresh();
    }

    protected function ready(?Order $order = null): Order
    {
        $order = $this->preparing($order);
        $this->store()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();

        return $order->fresh();
    }

    protected function code(Order $order): string
    {
        return OrderPickup::query()->where('order_id', $order->id)->firstOrFail()->code;
    }

    protected function wrong(Order $order): string
    {
        return $this->code($order) === '111111' ? '222222' : '111111';
    }

    protected function handover(Order $order, array $data = [], ?StoreAccount $account = null): TestResponse
    {
        return $this->store($account)->postJson("/api/v1/store/orders/{$order->id}/handover", $data + ['code' => $this->code($order), 'cash_received' => true]);
    }

    protected function shown(Order $order): array
    {
        return $this->api($this->token)->getJson("/api/v1/customer/orders/{$order->id}")->assertOk()->json('data.order');
    }

    protected function f(Order $order): OrderFulfilment
    {
        return OrderFulfilment::query()->where('order_id', $order->id)->firstOrFail();
    }
}
