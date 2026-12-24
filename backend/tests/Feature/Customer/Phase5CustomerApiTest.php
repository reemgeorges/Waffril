<?php

namespace Tests\Feature\Customer;

use App\Enums\OrderStatus;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\StorePackage;
use App\Models\UserAddress;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * 2026-12-24 (phase 5) — customer API reliability: package stock checked on
 * add/update (cart unchanged on refusal), one option-quantity rule, offer
 * metadata on product cards, machine-readable error codes, the address PUT
 * alias and order-history filters.
 */
class Phase5CustomerApiTest extends CustomerTestCase
{
    protected Branch $branch;

    protected Product $wrap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $this->wrap = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $this->demoCustomer(6)->forceFill(['display_currency_id' => Currency::query()->where('code', 'SYP')->value('id')])->save();
    }

    protected function option(string $en): ProductOption
    {
        return ProductOption::where('product_id', $this->wrap->id)->where('name->en', $en)->firstOrFail();
    }

    protected function package(int $stock): StorePackage
    {
        $side = Product::query()->where('store_id', $this->branch->store_id)->where('id', '!=', $this->wrap->id)
            ->whereDoesntHave('optionGroups', fn ($q) => $q->where('is_active', true)->where('min_select', '>', 0))
            ->whereHas('branchProducts', fn ($q) => $q->where('branch_id', $this->branch->id)->where('is_available', true))->firstOrFail();
        $package = StorePackage::query()->create(['store_id' => $this->branch->store_id, 'name' => ['en' => 'Duo', 'ar' => 'ثنائي'], 'price_currency' => 'SYP', 'price_amount' => '20000', 'is_active' => true]);
        $package->items()->create(['product_id' => $side->id, 'quantity' => 2]);
        $package->branches()->create(['branch_id' => $this->branch->id, 'is_available' => true, 'stock_quantity' => $stock]);

        return $package;
    }

    public function test_package_quantities_beyond_stock_are_refused_and_the_cart_is_kept(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $package = $this->package(3);
        $cart = $this->api($token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $package->id, 'quantity' => 2])->assertOk()->json('data.cart');
        $line = $cart['packages'][0];

        // Adding 2 more would make 4 > 3 left.
        $this->api($token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $package->id, 'quantity' => 2])
            ->assertStatus(422)->assertJsonPath('error_code', 'insufficient_stock')->assertJsonPath('status', false)
            ->assertJsonPath('error', fn ($e) => str_contains($e, '3'));
        $this->api($token)->patchJson("/api/v1/customer/cart/packages/{$line['id']}", ['quantity' => 4])
            ->assertStatus(422)->assertJsonPath('error_code', 'insufficient_stock');
        $kept = $this->api($token)->getJson("/api/v1/customer/carts/{$cart['id']}")->assertOk()->json('data.cart.packages.0');
        $this->assertSame(2, $kept['quantity'], 'The previous valid cart is kept.');
        $this->assertTrue($kept['is_available']);

        $this->api($token)->patchJson("/api/v1/customer/cart/packages/{$line['id']}", ['quantity' => 3])->assertOk()->assertJsonPath('data.cart.packages.0.quantity', 3);

        // Arabic message.
        $this->api($token)->withHeaders(['Accept-Language' => 'ar'])->patchJson("/api/v1/customer/cart/packages/{$line['id']}", ['quantity' => 9])
            ->assertStatus(422)->assertJsonPath('error', fn ($e) => str_contains($e, 'تبقّى'));

        // Stock depleted after the cart was built: checkout refuses, nothing reserved.
        $package->branches()->update(['stock_quantity' => 1]);
        $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout")
            ->assertStatus(422)->assertJsonPath('error_code', 'package_unavailable');
        $this->assertSame(1, (int) $package->branches()->value('stock_quantity'));
    }

    /** The response of the first checkout was lost: the same key must return the same order, whatever changed since. */
    public function test_a_replayed_package_checkout_returns_the_order_even_when_the_first_attempt_took_the_last_stock(): void
    {
        $user = $this->demoCustomer(6);
        $token = $this->loginCustomer($user);
        $package = $this->package(2);
        $stock = fn () => $package->branches()->where('branch_id', $this->branch->id)->value('stock_quantity');
        $cart = $this->api($token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $package->id, 'quantity' => 2])
            ->assertOk()->json('data.cart');
        $this->assertSame([], $cart['items'], 'A package-only cart.');
        $before = Order::query()->where('user_id', $user->id)->count();
        $key = (string) Str::uuid();
        $body = ['expected_total' => $cart['preview']['total']];
        $send = fn () => $this->api($token)->withHeaders(['Idempotency-Key' => $key])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout", $body);

        $first = $send()->assertOk()->assertJsonPath('data.replayed', false)->json('data.order');
        $this->assertSame(0, (int) $stock());

        // Sold out, repriced and withdrawn before the retry.
        $package->forceFill(['price_amount' => '99999', 'is_active' => false])->save();
        foreach ([1, 2] as $retry) {
            $again = $send()->assertOk()->assertJsonPath('data.replayed', true)->json('data.order');
            $this->assertSame([$first['id'], $first['total']], [$again['id'], $again['total']]);
        }
        $this->assertSame(0, (int) $stock(), 'Reserved once.');
        $this->assertSame($before + 1, Order::query()->where('user_id', $user->id)->count());
        $order = Order::query()->with('payments')->findOrFail($first['id']);
        $this->assertTrue(BigDecimal::of((string) $order->total)->isEqualTo($order->payments->reduce(fn ($sum, $p) => $sum->plus((string) $p->amount), BigDecimal::zero())), 'Charged once.');
    }

    public function test_the_99_line_limit_is_explicit(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $package = $this->package(500);
        $this->api($token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $package->id, 'quantity' => 98])->assertOk();
        $this->api($token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $package->id, 'quantity' => 2])
            ->assertStatus(422)->assertJsonPath('error_code', 'quantity_limit');
    }

    public function test_option_quantities_follow_one_rule_dashboard_api_and_checkout(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $garlic = $this->option('Garlic sauce');
        $garlic->forceFill(['max_quantity' => 30])->save();   // allowed by the dashboard (≤ 50)
        $saj = $this->option('Saj bread')->id;
        $add = fn (int $qty) => $this->api($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $this->branch->id, 'product_id' => $this->wrap->id, 'quantity' => 1,
            'options' => [['id' => $saj], ['id' => $garlic->id, 'quantity' => $qty]]]);

        $add(25)->assertOk();                                              // was refused above 20 before phase 5
        $add(31)->assertStatus(422)->assertJsonPath('error_code', 'option_invalid');   // the option's own max_quantity
        $add(51)->assertStatus(422)->assertJsonStructure(['errors' => ['options.1.quantity']]);   // platform ceiling
        $this->assertSame(50, ProductOption::MAX_QUANTITY);

        $cart = $this->api($token)->getJson('/api/v1/customer/carts')->json('data.carts.0');
        $placed = $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout")->assertOk();
        $option = Order::query()->findOrFail($placed->json('data.order.id'))->items()->first()->options()->where('product_option_id', $garlic->id)->first();
        $this->assertSame(25, (int) $option->quantity, 'Snapshotted as ordered.');
    }

    public function test_product_cards_carry_the_offer_type_and_value(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $admin = Admin::query()->value('id') ?? Admin::factory()->create()->id;
        Offer::query()->create(['store_id' => $this->branch->store_id, 'product_id' => $this->wrap->id, 'name' => ['en' => 'Ten', 'ar' => 'عشرة'], 'discount_type' => 'percent', 'discount_value' => '10.00',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'created_by_admin_id' => $admin]);
        $card = $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/products/{$this->wrap->id}")->assertOk()->json('data.product.offer');
        $this->assertSame(['percent', '10'], [$card['discount_type'], $card['discount_value']]);
        $this->assertArrayHasKey('price_after_offer', $card);

        Offer::query()->update(['discount_type' => 'fixed', 'discount_value' => '5000']);
        $fixed = $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/products?per_page=50")->assertOk()
            ->json('data.products');
        $offer = collect($fixed)->firstWhere('id', $this->wrap->id)['offer'];
        $this->assertSame('fixed', $offer['discount_type']);
        $this->assertSame('SYP', $offer['discount_value']['currency']);
        $this->assertArrayNotHasKey('funded_by', $offer, 'Internal offer funding is never exposed.');
    }

    public function test_conflicts_carry_stable_error_codes_and_the_envelope_is_unchanged(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $cart = $this->api($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $this->branch->id, 'product_id' => $this->wrap->id, 'quantity' => 1,
            'options' => [['id' => $this->option('Saj bread')->id]]])->assertOk()->json('data.cart');
        $response = $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout", ['expected_total' => '1.00'])
            ->assertStatus(409);
        $this->assertSame(['data', 'status', 'error', 'statusCode', 'error_code'], array_keys($response->json()));
        $this->assertSame(['price_changed', 409, false], [$response->json('error_code'), $response->json('statusCode'), $response->json('status')]);

        // Account deletion is refused while an order is in progress (existing rule, now with a code).
        $this->api($token)->deleteJson('/api/v1/customer/me')->assertStatus(409)->assertJsonPath('error_code', 'orders_in_progress');

        // Errors without a code keep the exact previous envelope.
        $this->api($token)->getJson('/api/v1/customer/orders/999999')->assertNotFound()->assertJsonMissingPath('error_code');
    }

    public function test_addresses_update_with_put_or_patch(): void
    {
        $user = $this->demoCustomer(6);
        $token = $this->loginCustomer($user);
        $address = UserAddress::query()->where('user_id', $user->id)->firstOrFail();
        $this->api($token)->putJson("/api/v1/customer/addresses/{$address->id}", ['label' => 'Via PUT'])->assertOk()->assertJsonPath('data.address.label', 'Via PUT');
        $this->api($token)->patchJson("/api/v1/customer/addresses/{$address->id}", ['label' => 'Via PATCH'])->assertOk()->assertJsonPath('data.address.label', 'Via PATCH');
    }

    public function test_order_history_filters_apply_before_pagination_in_the_platform_timezone(): void
    {
        $user = $this->demoCustomer(6);
        $token = $this->loginCustomer($user);
        $template = Order::query()->firstOrFail();
        $existing = Order::query()->where('user_id', $user->id)->count();
        $make = function (string $status, string $utc) use ($template, $user) {
            $order = $template->replicate(['order_number', 'client_request_id']);
            $order->forceFill(['user_id' => $user->id, 'order_number' => 'P5'.strtoupper(Str::random(10)), 'client_request_id' => (string) Str::uuid(), 'status' => $status,
                'driver_id' => null, 'type' => Order::TYPE_IMMEDIATE, 'scheduled_for' => null, 'created_at' => Carbon::parse($utc, 'UTC'), 'updated_at' => Carbon::parse($utc, 'UTC')])->saveQuietly();

            return $order;
        };
        // A large isolated history: 240 orders spread over December.
        foreach (range(1, 240) as $i) {
            $make($i % 3 === 0 ? 'cancelled' : 'delivered', sprintf('2026-11-%02d 09:00:00', 1 + ($i % 28)));
        }
        // Boundaries: 2026-12-01 21:30 UTC is 2026-12-02 00:30 in Damascus (UTC+3).
        $late = $make('delivered', '2026-12-01 21:30:00');
        $edge = $make('delivered', '2026-12-02 20:59:59');   // 23:59:59 Damascus, still 2 December
        $make('delivered', '2026-12-02 21:00:00');            // 00:00 on 3 December

        $page = fn (array $q) => $this->api($token)->getJson('/api/v1/customer/orders?'.http_build_query($q))->assertOk()->json();
        $this->assertSame($existing + 243, $page([])['data']['pagination']['total'], 'No filter: as before.');
        $day = $page(['from' => '2026-12-02', 'to' => '2026-12-02', 'per_page' => 50])['data'];
        $this->assertSame(2, $day['pagination']['total']);
        $this->assertEqualsCanonicalizing([$late->id, $edge->id], array_column($day['orders'], 'id'));

        $cancelled = $page(['status' => 'cancelled', 'from' => '2026-11-01', 'to' => '2026-11-30', 'per_page' => 10])['data'];
        $this->assertSame(80, $cancelled['pagination']['total'], 'Filtered before pagination.');
        $this->assertSame(8, $cancelled['pagination']['last_page']);
        $this->assertSame(['cancelled'], array_values(array_unique(array_column($cancelled['orders'], 'status'))));
        $both = $page(['status' => 'delivered,cancelled', 'from' => '2026-11-01', 'to' => '2026-11-30'])['data'];
        $this->assertSame(240, $both['pagination']['total']);

        $this->api($token)->getJson('/api/v1/customer/orders?status=lost')->assertStatus(422);
        $this->api($token)->getJson('/api/v1/customer/orders?from=2026-12-05&to=2026-12-01')->assertStatus(422);
        $this->api($token)->getJson('/api/v1/customer/orders?from=05/12/2026')->assertStatus(422);

        // Another customer's orders are never included.
        $this->clearOtpLimits();
        $other = $this->loginCustomer($this->demoCustomer(7), 'other-device');
        $this->assertSame(0, $this->api($other)->getJson('/api/v1/customer/orders?from=2026-12-02&to=2026-12-02')->json('data.pagination.total'));
        $this->assertSame(OrderStatus::Delivered, $edge->fresh()->status);
    }
}
