<?php

namespace Tests\Feature\Customer;

use App\Models\Branch;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\UserAddress;
use Illuminate\Support\Str;

/**
 * 2026-12-23 — area and street («المنطقة والشارع», address_line) are optional
 * when creating and editing an address; the map pin stays required and still
 * decides the city and delivery zone; checkout works without them.
 */
class OptionalAddressLineTest extends CustomerTestCase
{
    public function test_an_address_can_be_created_without_area_and_street_in_every_spelling(): void
    {
        $user = $this->demoCustomer(6);
        $token = $this->loginCustomer($user);
        $before = UserAddress::query()->whereNotNull('address_line')->pluck('address_line', 'id')->all();

        foreach ([[], ['address_line' => null], ['address_line' => ''], ['address_line' => '   ']] as $variant) {
            $this->api($token)->postJson('/api/v1/customer/addresses', ['label' => 'Pin only', 'lat' => 33.5138, 'lng' => 36.2765] + $variant)
                ->assertOk()->assertJsonPath('data.address.address_line', null)->assertJsonPath('data.address.city.name', 'Damascus');
        }
        $this->assertSame(4, UserAddress::query()->where('user_id', $user->id)->whereNull('address_line')->count());
        $this->assertSame($before, UserAddress::query()->whereNotNull('address_line')->pluck('address_line', 'id')->all(), 'Existing addresses are unchanged.');

        // The pin is still required and still decides the city / zone.
        $this->api($token)->postJson('/api/v1/customer/addresses', ['label' => 'No pin'])->assertStatus(400);
        $this->api($token)->postJson('/api/v1/customer/addresses', ['lat' => 35.0, 'lng' => 30.0])->assertStatus(422);
    }

    public function test_editing_can_clear_or_keep_the_line(): void
    {
        $user = $this->demoCustomer(6);
        $token = $this->loginCustomer($user);
        $address = $user->addresses()->firstOrFail();
        $this->assertNotNull($address->address_line);

        $this->api($token)->patchJson("/api/v1/customer/addresses/{$address->id}", ['label' => 'Renamed'])->assertOk()
            ->assertJsonPath('data.address.address_line', $address->address_line);
        $this->api($token)->patchJson("/api/v1/customer/addresses/{$address->id}", ['address_line' => ''])->assertOk()
            ->assertJsonPath('data.address.address_line', null);
        $this->api($token)->patchJson("/api/v1/customer/addresses/{$address->id}", ['address_line' => 'Mazzeh, Al-Jalaa street'])->assertOk()
            ->assertJsonPath('data.address.address_line', 'Mazzeh, Al-Jalaa street');
    }

    public function test_checkout_works_with_an_address_without_area_and_street(): void
    {
        $user = $this->demoCustomer(6);
        $token = $this->loginCustomer($user);
        $address = $user->addresses()->where('is_default', true)->firstOrFail();
        $this->api($token)->patchJson("/api/v1/customer/addresses/{$address->id}", ['address_line' => null])->assertOk();

        $branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $product = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $option = fn (string $en) => ProductOption::where('product_id', $product->id)->where('name->en', $en)->valueOrFail('id');
        $cart = $this->api($token)->postJson('/api/v1/customer/cart/items', [
            'branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 1,
            'options' => [['id' => $option('Saj bread')], ['id' => $option('Garlic sauce')]],
        ])->assertOk()->json('data.cart');
        $placed = $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/customer/carts/{$cart['id']}/checkout", ['address_id' => $address->id])->assertOk();

        $order = Order::query()->findOrFail($placed->json('data.order.id'));
        $this->assertNull($order->delivery_address['line']);
        $this->assertNotNull($order->delivery_lat);
        $this->api($token)->getJson("/api/v1/customer/orders/{$order->id}")->assertOk()->assertJsonPath('data.order.delivery.address.line', null);
    }
}
