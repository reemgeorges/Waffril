<?php

namespace Tests\Feature\Customer;

use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchProductOption;
use App\Models\Order;
use App\Models\OrderItemOption;
use App\Models\Product;
use App\Models\ProductOption;
use App\Services\Catalog\ProductAddonService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Support\Str;

/** 2027-01-05 — a library add-on is an ordinary option for the customer: seen, priced, ordered and kept in the order as it was. */
class ProductAddonCheckoutTest extends CustomerTestCase
{
    public function test_an_addon_is_sold_through_cart_and_checkout_and_the_order_keeps_its_snapshot(): void
    {
        (new AdminAccessSeeder)->run();
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $library = app(ProductAddonService::class);
        $branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $branch->store->forceFill(['usd_to_syp_rate' => '13000'])->save();
        $product = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $bread = (int) ProductOption::where('product_id', $product->id)->where('name->en', 'Saj bread')->valueOrFail('id');

        $addon = $library->create($branch->store_id, ['name' => ['ar' => 'جبنة المكتبة', 'en' => 'Library cheese'], 'price_currency' => 'USD', 'price_amount' => '0.5', 'max_quantity' => 2], $admin);
        $library->sync($product, [$addon->id], $admin);
        $option = ProductOption::where('product_id', $product->id)->where('addon_id', $addon->id)->firstOrFail();
        // The branch sells it at its own price.
        $price = BranchProductOption::where('product_option_id', $option->id)->whereHas('branchProduct', fn ($q) => $q->where('branch_id', $branch->id))->firstOrFail();
        $price->update(['price_delta_currency' => 'USD', 'price_delta_amount' => '0.75']);

        $token = $this->loginCustomer($this->demoCustomer(6));
        $shown = $this->api($token)->getJson("/api/v1/customer/branches/{$branch->id}/products/{$product->id}")->assertOk();
        $this->assertStringContainsString('"id":'.$option->id.',', $shown->getContent());
        $this->assertStringNotContainsString('addon_id', $shown->getContent(), 'The customer API did not change.');

        $add = fn (array $options) => $this->api($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 1, 'options' => $options]);
        $add([['id' => $bread], ['id' => $option->id, 'quantity' => 3]])->assertStatus(422);
        $cart = $add([['id' => $bread], ['id' => $option->id, 'quantity' => 2]])->assertOk()->json('data.cart');
        $id = $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout")->assertOk()->json('data.order.id');

        $line = OrderItemOption::where('product_option_id', $option->id)->whereIn('order_item_id', Order::findOrFail($id)->items()->select('id'))->firstOrFail();
        $before = [$line->getAttributes(), (string) Order::findOrFail($id)->total];
        $this->assertSame(['0.7500', '1.5000'], [(string) $line->unit_price_delta, (string) $line->total_price_delta], 'The price of this branch.');

        // Renamed, repriced, switched off and removed from the product: the order stays as it was.
        $library->update($addon->fresh(), ['name' => ['ar' => 'اسم جديد', 'en' => 'New name'], 'price_currency' => 'USD', 'price_amount' => '9', 'max_quantity' => 1], $admin);
        $price->update(['price_delta_amount' => '9']);
        $library->setActive($addon->fresh(), false, true, $admin);
        $add([['id' => $bread], ['id' => $option->id]])->assertStatus(422);
        $library->sync($product->fresh(), [], $admin);
        $this->assertSame($before, [$line->fresh()->getAttributes(), (string) Order::findOrFail($id)->total]);
        $this->assertStringContainsString('Library cheese', $this->api($token)->withHeaders(['Accept-Language' => 'en'])->getJson("/api/v1/customer/orders/{$id}")->assertOk()->getContent());
    }
}
