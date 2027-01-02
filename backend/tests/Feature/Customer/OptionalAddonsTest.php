<?php

namespace Tests\Feature\Customer;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Services\Order\OrderPricingService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * 2027-01-06 — add-ons are simple optional extras: none, some or all of them,
 * each once per sandwich, at the server's price. Sizes and choices keep
 * their rules, and carts and orders saved before keep what they show.
 */
class OptionalAddonsTest extends CustomerTestCase
{
    private Branch $branch;

    private Product $sandwich;

    private ProductOptionGroup $group;

    /** @var array<string, ProductOption> */
    private array $extra = [];

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['waffrli.currency.customer_currencies' => ['SYP'], 'waffrli.currency.operational_default' => 'SYP']);   // as in production
        $this->branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $this->branch->store->forceFill(['usd_to_syp_rate' => '13000'])->save();
        // 20,000 new SYP is stored as 2,000,000 old SYP.
        $this->sandwich = Product::query()->create(['store_id' => $this->branch->store_id, 'name' => ['ar' => 'سندويش شاورما', 'en' => 'Shawarma sandwich'], 'is_active' => true]);
        BranchProduct::query()->create(['branch_id' => $this->branch->id, 'product_id' => $this->sandwich->id, 'price_currency' => 'SYP', 'price_amount' => '2000000', 'is_available' => true]);
        // As an older dashboard may have saved it: a minimum and a maximum that no longer mean anything.
        $this->group = $this->group('addon', 1, 1);
        foreach (['garlic' => '100000', 'molasses' => '200000', 'pickles' => '0'] as $name => $price) {
            $this->extra[$name] = $this->option($this->group, $name, $price);
        }
        $this->token = $this->loginCustomer($this->demoCustomer(6));
    }

    private function group(string $kind, int $min, int $max): ProductOptionGroup
    {
        return ProductOptionGroup::query()->create(['product_id' => $this->sandwich->id, 'name' => ['ar' => $kind, 'en' => $kind], 'kind' => $kind, 'min_select' => $min, 'max_select' => $max, 'is_active' => true]);
    }

    private function option(ProductOptionGroup $group, string $name, string $amount, string $currency = 'SYP', int $max = 1): ProductOption
    {
        $option = ProductOption::query()->create(['option_group_id' => $group->id, 'name' => ['ar' => $name, 'en' => $name], 'max_quantity' => $max, 'is_active' => true]);
        BranchProductOption::query()->create(['branch_product_id' => $this->sandwich->branchProducts()->value('id'), 'product_option_id' => $option->id, 'price_delta_currency' => $currency, 'price_delta_amount' => $amount, 'is_available' => true]);

        return $option;
    }

    private function add(array $options, int $quantity = 1): TestResponse
    {
        return $this->api($this->token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $this->branch->id, 'product_id' => $this->sandwich->id, 'quantity' => $quantity, 'options' => $options]);
    }

    /** The line just added (a cart lists its lines in no fixed order). */
    private function newest(TestResponse $response): array
    {
        return collect($response->assertOk()->json('data.cart.items'))->sortBy('id')->last();
    }

    /** @return list<array{id: int}> */
    private function pick(string ...$names): array
    {
        return array_map(fn ($name) => ['id' => $this->extra[$name]->id], $names);
    }

    private function detail(): array
    {
        return $this->api($this->token)->getJson("/api/v1/customer/branches/{$this->branch->id}/products/{$this->sandwich->id}")->assertOk()->json('data.product');
    }

    public function test_none_one_several_or_all_addons_cost_exactly_their_prices(): void
    {
        foreach ([
            [[], '20000'], [['garlic'], '21000'], [['molasses'], '22000'], [['garlic', 'molasses'], '23000'], [['garlic', 'molasses', 'pickles'], '23000'],
        ] as [$names, $price]) {
            $item = $this->newest($this->add($this->pick(...$names)));
            $this->assertEquals($price, (float) $item['unit_price'], implode('+', $names));
            $this->assertCount(count($names), $item['options']);
        }
        // No `options` key at all is the same as an empty list, and the same cart line.
        $cart = $this->api($this->token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $this->branch->id, 'product_id' => $this->sandwich->id, 'quantity' => 1])->assertOk()->json('data.cart');
        $this->assertCount(5, $cart['items']);
        $this->assertSame([2], array_column(array_filter($cart['items'], fn ($item) => $item['options'] === []), 'quantity'));
    }

    public function test_two_sandwiches_pay_their_addons_once_each_through_checkout(): void
    {
        $cart = $this->add($this->pick('garlic', 'molasses'), 2)->assertOk()->json('data.cart');
        $this->assertSame([2, 46000.0], [$cart['items'][0]['quantity'], (float) $cart['items'][0]['line_subtotal']]);
        $this->assertSame([1, 1], array_column($cart['items'][0]['options'], 'quantity'));

        $placed = $this->api($this->token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout")->assertOk()->json('data.order');
        $line = Order::query()->findOrFail($placed['id'])->items()->sole();
        $this->assertSame([1, 1], $line->options()->orderBy('id')->pluck('quantity')->all());
        $this->assertSame([46000.0, 4600000.0], [(float) $cart['preview']['subtotal'], (float) Order::query()->findOrFail($placed['id'])->subtotal], 'Stored in old SYP.');
        $this->assertMatchesRegularExpression('/^WF[1-9]\d{5,}$/', $placed['order_number']);
    }

    public function test_an_addon_counts_once_however_an_app_sends_it(): void
    {
        $garlic = $this->extra['garlic']->id;
        foreach ([[['id' => $garlic]], [['id' => $garlic, 'quantity' => 1]], [['id' => $garlic, 'quantity' => 5]], [['id' => $garlic], ['id' => $garlic]], [['id' => $garlic, 'quantity' => 2], ['id' => $garlic, 'quantity' => 3]]] as $i => $options) {
            $cart = $this->add($options)->assertOk()->json('data.cart');
            $this->assertCount(1, $cart['items'], 'Always the same line.');
            $this->assertSame([$i + 1, 21000.0, 1], [$cart['items'][0]['quantity'], (float) $cart['items'][0]['unit_price'], $cart['items'][0]['options'][0]['quantity']]);
        }
        // Client-side prices are not read.
        $cart = $this->add([['id' => $garlic, 'price_delta' => '0', 'price' => '0']])->assertOk()->json('data.cart');
        $this->assertSame(21000.0, (float) $cart['items'][0]['unit_price']);
        $this->add([['id' => $garlic, 'quantity' => 0]])->assertStatus(422);
    }

    public function test_the_product_tells_every_app_the_simple_rule(): void
    {
        $this->extra['garlic']->forceFill(['max_quantity' => 5])->save();
        $product = $this->detail();
        $group = $product['option_groups'][0];
        $this->assertSame(['addon', 0, 3], [$group['kind'], $group['min_select'], $group['max_select']]);
        $this->assertSame([1, 1, 1], array_column($group['options'], 'max_quantity'));
        $this->assertFalse($product['requires_options'], 'It can be added to the cart directly.');

        // Nothing offered in this branch: no empty add-on group.
        BranchProductOption::query()->whereIn('product_option_id', array_map(fn ($o) => $o->id, $this->extra))->delete();
        $this->assertSame([], $this->detail()['option_groups']);
    }

    public function test_any_number_of_different_addons_can_be_chosen(): void
    {
        $ids = [];
        foreach (range(1, 45) as $n) {
            $ids[] = ['id' => $this->option($this->group, "extra {$n}", '1000')->id];
        }
        $item = $this->add($ids)->assertOk()->json('data.cart.items.0');
        $this->assertCount(45, $item['options']);
        $this->assertSame(20000.0 + 45 * 10, (float) $item['unit_price']);
    }

    public function test_addons_of_another_product_switched_off_or_not_sold_in_the_branch_are_refused(): void
    {
        $foreign = ProductOption::query()->where('product_id', '!=', $this->sandwich->id)->firstOrFail();
        $this->add([['id' => $foreign->id]])->assertStatus(422)->assertJsonPath('error_code', 'option_invalid');

        $price = BranchProductOption::query()->where('product_option_id', $this->extra['garlic']->id)->sole();
        $price->update(['is_available' => false]);
        $this->add($this->pick('garlic'))->assertStatus(422)->assertJsonPath('error_code', 'option_invalid');
        $price->update(['is_available' => true]);
        $this->extra['garlic']->update(['is_active' => false]);
        $this->add($this->pick('garlic'))->assertStatus(422);
        $this->add($this->pick('molasses'))->assertOk();
    }

    public function test_dollar_addons_follow_the_store_rate_and_each_branch_has_its_own_price(): void
    {
        $cheese = $this->option($this->group, 'cheese', '0.5', 'USD');
        $this->assertSame(20000.0 + 65, (float) $this->add([['id' => $cheese->id]])->assertOk()->json('data.cart.items.0.unit_price'), '0.5 USD at 13,000 old SYP.');

        BranchProductOption::query()->where('product_option_id', $cheese->id)->sole()->update(['price_delta_currency' => 'SYP', 'price_delta_amount' => '300000']);
        $this->assertSame(23000.0, (float) $this->newest($this->add([['id' => $cheese->id]]))['unit_price']);
    }

    public function test_sizes_and_choices_keep_their_rules_beside_addons(): void
    {
        $size = $this->group('size', 1, 1);
        [$small, $large] = [$this->option($size, 'small', '0'), $this->option($size, 'large', '500000')];
        $sides = $this->group('choice', 0, 2);
        $fries = $this->option($sides, 'fries', '100000', 'SYP', 3);

        $this->add($this->pick('garlic'))->assertStatus(422)->assertJsonPath('error_code', 'option_selection_rule');
        $this->add([['id' => $small->id], ['id' => $large->id]])->assertStatus(422);
        $this->assertSame(25000.0, (float) $this->add([['id' => $large->id]])->assertOk()->json('data.cart.items.0.unit_price'), 'A size without any add-on.');
        $item = $this->newest($this->add([['id' => $large->id], ['id' => $fries->id, 'quantity' => 3], ...$this->pick('garlic')]));
        $this->assertSame(29000.0, (float) $item['unit_price'], 'A countable choice still counts.');
        $this->add([['id' => $large->id], ['id' => $fries->id, 'quantity' => 4]])->assertStatus(422);
        $this->assertTrue($this->detail()['requires_options']);
        $this->assertSame([0, 2], [$this->detail()['option_groups'][2]['min_select'], $this->detail()['option_groups'][2]['max_select']]);
    }

    public function test_a_cart_saved_before_keeps_what_the_customer_saw(): void
    {
        $garlic = $this->extra['garlic'];
        $garlic->forceFill(['max_quantity' => 3])->save();
        $cart = $this->add($this->pick('garlic'))->assertOk()->json('data.cart');
        $item = CartItem::query()->findOrFail($cart['items'][0]['id']);
        $item->options()->sync([$garlic->id => ['quantity' => 3]]);
        $item->update(['configuration_hash' => OrderPricingService::configurationHash($item->branch_product_id, [$garlic->id => 3])]);

        $shown = $this->api($this->token)->getJson("/api/v1/customer/carts/{$cart['id']}")->assertOk()->json('data.cart');
        $this->assertNull($shown['issue']);
        $this->assertSame([23000.0, 3], [(float) $shown['items'][0]['unit_price'], $shown['items'][0]['options'][0]['quantity']]);
        // The same sandwich chosen now is a line of its own.
        $this->assertCount(2, $this->add($this->pick('garlic'))->assertOk()->json('data.cart.items'));

        $order = $this->api($this->token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout")->assertOk()->json('data.order.id');
        $this->assertEqualsCanonicalizing([3, 1], Order::query()->findOrFail($order)->items()->with('options')->get()->map(fn ($line) => $line->options->sole()->quantity)->all());
    }
}
