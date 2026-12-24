<?php

namespace Tests\Feature\Customer;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\StorePackages\Pages\CreateStorePackage;
use App\Filament\Resources\StorePackages\Pages\EditStorePackage;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Currency;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\Store;
use App\Models\StorePackage;
use App\Models\StorePackageBranch;
use App\Services\Catalog\StorePackageService;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Order\OrderAdminService;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use App\Support\Settings\PlatformSettings;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\Demo\DemoPeopleSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * 2026-12-23 — store packages (bundles): same-store products with
 * quantities, free items and fixed options, sold as one item at the package
 * price, per-branch availability (never limited by a stock quantity),
 * contents snapshotted on the order.
 */
class StorePackageTest extends CustomerTestCase
{
    protected Branch $branch;

    protected Product $wrap;

    protected Product $side;

    protected StorePackage $package;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $this->wrap = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $this->side = Product::query()->where('store_id', $this->branch->store_id)->where('id', '!=', $this->wrap->id)
            ->whereDoesntHave('optionGroups', fn ($q) => $q->where('is_active', true)->where('min_select', '>', 0))
            ->whereHas('branchProducts', fn ($q) => $q->where('branch_id', $this->branch->id)->where('is_available', true))->firstOrFail();
        $this->demoCustomer(6)->forceFill(['display_currency_id' => Currency::query()->where('code', 'SYP')->value('id')])->save();
        $this->branch->store->forceFill(['usd_to_syp_rate' => '12000'])->save();

        $this->package = StorePackage::query()->create([
            'store_id' => $this->branch->store_id, 'name' => ['en' => 'Family box', 'ar' => 'صندوق العائلة'],
            'description' => ['en' => 'Two wraps and a side', 'ar' => 'لفّتان وطبق جانبي'],
            'price_currency' => 'SYP', 'price_amount' => '50000', 'is_active' => true,
        ]);
        $this->package->items()->create(['product_id' => $this->wrap->id, 'quantity' => 2, 'options' => [['id' => $this->option('Saj bread'), 'quantity' => 1], ['id' => $this->option('Garlic sauce'), 'quantity' => 1]]]);
        $this->package->items()->create(['product_id' => $this->side->id, 'quantity' => 1, 'is_free' => true]);
        $this->package->branches()->create(['branch_id' => $this->branch->id, 'is_available' => true]);
    }

    protected function option(string $en): int
    {
        return ProductOption::where('product_id', $this->wrap->id)->where('name->en', $en)->valueOrFail('id');
    }

    protected function token(): string
    {
        return $this->loginCustomer($this->demoCustomer(6));
    }

    protected function stock(): ?int
    {
        return StorePackageBranch::query()->where('store_package_id', $this->package->id)->where('branch_id', $this->branch->id)->value('stock_quantity');
    }

    protected function addToCart(string $token, int $quantity = 1)
    {
        return $this->api($token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $this->package->id, 'quantity' => $quantity]);
    }

    protected function checkout(string $token, int $cartId)
    {
        return $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cartId}/checkout");
    }

    public function test_the_catalog_lists_the_package_with_its_price_and_contents(): void
    {
        $token = $this->token();
        $list = $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages")->assertOk()->json('data.packages');
        $this->assertCount(1, $list);
        $this->assertSame(['id' => $this->package->id, 'kind' => 'package', 'price' => ['amount' => '500.00', 'currency' => 'SYP', 'display' => null], 'is_available' => true, 'stock_left' => null],
            array_intersect_key($list[0], array_flip(['id', 'kind', 'price', 'is_available', 'stock_left'])));
        $this->assertSame([2, 1], array_column($list[0]['contents'], 'quantity'));
        $this->assertSame([false, true], array_column($list[0]['contents'], 'is_free'));
        $this->assertCount(2, $list[0]['contents'][0]['options']);

        $detail = $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages/{$this->package->id}")->assertOk()->json('data.package');
        $this->assertSame('Two wraps and a side', $detail['description']);
        $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages/999999")->assertNotFound();

        // USD price × the store's own rate.
        $this->package->forceFill(['price_currency' => 'USD', 'price_amount' => '4'])->save();
        $this->assertSame('480.00', $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages")->json('data.packages.0.price.amount'));
    }

    public function test_cart_and_checkout_sell_the_package_as_one_item_and_snapshot_its_contents(): void
    {
        $token = $this->token();
        // A public offer on a component never discounts the package (no double discount).
        Offer::query()->create(['store_id' => $this->branch->store_id, 'product_id' => $this->wrap->id, 'name' => ['en' => 'Half', 'ar' => 'نصف'],
            'discount_type' => 'percent', 'discount_value' => 50, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(),
            'created_by_admin_id' => Admin::query()->value('id') ?? Admin::factory()->create()->id]);

        $cart = $this->addToCart($token, 2)->assertOk()->json('data.cart');
        $this->assertSame([], $cart['items']);
        $this->assertSame(2, $cart['packages'][0]['quantity']);
        $this->assertSame('500.00', $cart['packages'][0]['unit_price']);
        $this->assertSame('1000.00', $cart['packages'][0]['line_total']);
        $this->assertSame('1000.00', $cart['preview']['subtotal']);
        $this->assertSame('0.00', $cart['preview']['offer_discount']);

        $placed = $this->checkout($token, $cart['id'])->assertOk();
        $order = Order::query()->with('items')->findOrFail($placed->json('data.order.id'));
        $item = $order->items->sole();
        $this->assertNull($item->product_id);
        $this->assertSame($this->package->id, $item->store_package_id);
        $this->assertSame(['100000.0000', '0.0000'], [(string) $item->line_subtotal, (string) $item->offer_discount_amount]);
        $this->assertSame('Family box', $item->product_name['en']);
        $this->assertSame([$this->wrap->id, $this->side->id], array_column($item->package_snapshot['contents'], 'product_id'));
        $this->assertSame(2, $item->package_snapshot['contents'][0]['quantity']);
        $this->assertTrue($item->package_snapshot['contents'][1]['is_free']);
        // The restaurant split includes the package price (merchandise).
        $this->assertTrue(Money::of((string) $order->restaurant_discount_base)->isEqualTo('100000'));

        // Customer order detail: one package item with its contents.
        $detail = $this->api($token)->getJson("/api/v1/customer/orders/{$order->id}")->assertOk()->json('data.order.items.0');
        $this->assertSame('package', $detail['kind']);
        $this->assertSame(2, $detail['package']['contents'][0]['quantity']);

        // Later edits of the package never change the order.
        $this->package->items()->delete();
        $this->package->forceFill(['price_amount' => '99999'])->save();
        $this->assertSame([$this->wrap->id, $this->side->id], array_column($item->fresh()->package_snapshot['contents'], 'product_id'));
    }

    /** Owner decision (phase 6): packages are unlimited, whatever number an older form left in the database. */
    public function test_packages_are_unlimited_and_never_deplete(): void
    {
        $token = $this->token();
        foreach ([null, 0, 1] as $stored) {
            $this->package->branches()->update(['stock_quantity' => $stored]);
            foreach ([1, 2, 3] as $attempt) {
                $cart = $this->addToCart($token, 40)->assertOk()->json('data.cart');
                $order = Order::query()->findOrFail($this->checkout($token, $cart['id'])->assertOk()->json('data.order.id'));
                $this->assertSame(40, $order->items()->sole()->quantity);
                $this->assertSame(0, (int) $order->items()->sole()->package_stock_deducted);
                $listed = $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages")->json('data.packages.0');
                $this->assertSame([true, null, null], [$listed['is_available'], $listed['unavailable_reason'], $listed['stock_left']]);
                $this->api($token)->postJson("/api/v1/customer/orders/{$order->id}/cancel")->assertOk();
                $this->assertSame($stored, $this->stock(), 'The stored number is neither read nor changed.');
            }
        }
        $this->package->branches()->update(['is_available' => false]);
        $this->addToCart($token)->assertStatus(422)->assertJsonPath('error_code', 'package_unavailable');
        $this->package->branches()->update(['is_available' => true]);
        $this->package->update(['is_active' => false]);
        $this->addToCart($token)->assertStatus(422)->assertJsonPath('error_code', 'package_unavailable');
    }

    public function test_an_unavailable_component_blocks_the_package(): void
    {
        $token = $this->token();
        $cart = $this->addToCart($token, 1)->assertOk()->json('data.cart');

        BranchProduct::query()->where('branch_id', $this->branch->id)->where('product_id', $this->side->id)->update(['is_available' => false]);
        $listed = $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages")->json('data.packages.0');
        $this->assertFalse($listed['is_available']);
        $this->assertSame('component_unavailable', $listed['unavailable_reason']);
        $this->assertFalse($this->api($token)->getJson("/api/v1/customer/carts/{$cart['id']}")->json('data.cart.packages.0.is_available'));
        $this->checkout($token, $cart['id'])->assertStatus(422);

        BranchProduct::query()->where('branch_id', $this->branch->id)->where('product_id', $this->side->id)->update(['is_available' => true]);
        $this->package->branches()->update(['is_available' => false]);
        $this->assertSame([], $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages")->json('data.packages'));
    }

    public function test_definitions_are_same_store_only_and_respect_option_rules(): void
    {
        $service = app(StorePackageService::class);
        $other = Product::query()->where('store_id', '!=', $this->branch->store_id)->firstOrFail();
        try {
            $service->validateDefinition($this->branch->store_id, [['product_id' => $other->id, 'quantity' => 1]], 'SYP', '1000');
            $this->fail('Another store\'s product is refused.');
        } catch (BusinessRuleException) {
            $this->addToAssertionCount(1);
        }
        try {
            // The wrap requires a bread choice.
            $service->validateDefinition($this->branch->store_id, [['product_id' => $this->wrap->id, 'quantity' => 1]], 'SYP', '1000');
            $this->fail('A component missing a required option is refused.');
        } catch (BusinessRuleException) {
            $this->addToAssertionCount(1);
        }
        Store::query()->whereKey($this->branch->store_id)->update(['usd_to_syp_rate' => null]);
        $this->expectException(BusinessRuleException::class);
        $service->validateDefinition($this->branch->store_id, [['product_id' => $this->side->id, 'quantity' => 1]], 'USD', '3');
    }

    public function test_the_dashboard_creates_a_package_with_contents_and_branches(): void
    {
        (new AdminAccessSeeder)->run();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $this->actingAs($admin, 'admin_web');

        Livewire::test(CreateStorePackage::class)
            ->fillForm([
                'store_id' => $this->branch->store_id, 'is_active' => true,
                'name' => ['ar' => 'باقة', 'en' => 'Combo'], 'price_currency' => 'SYP', 'price_amount' => '350.50',
                'items' => [['product_id' => $this->side->id, 'quantity' => 2, 'is_free' => false, 'options' => []]],
                'branches' => [['branch_id' => $this->branch->id, 'is_available' => true]],
            ])
            ->call('create')->assertHasNoFormErrors();
        $created = StorePackage::query()->where('name->en', 'Combo')->sole();
        $this->assertSame(['SYP', '35050.0000'], [$created->price_currency, (string) $created->price_amount]);
        $this->assertSame([[$this->side->id, 2]], $created->items->map(fn ($i) => [$i->product_id, $i->quantity])->all());
        $this->assertNull($created->branches->sole()->stock_quantity, 'Unlimited, never 0.');

        // Editing keeps it unlimited, and leaves a number stored by the older form alone.
        foreach ([null, 7] as $stored) {
            $created->branches()->update(['stock_quantity' => $stored]);
            Livewire::test(EditStorePackage::class, ['record' => $created->getKey()])->assertFormFieldDoesNotExist('branches.0.stock_quantity')
                ->fillForm(['price_amount' => '400'])->call('save')->assertHasNoFormErrors();
            $this->assertSame($stored, $created->branches()->sole()->stock_quantity);
        }
        $this->assertSame('40000.0000', (string) $created->fresh()->price_amount);

        $other = Product::query()->where('store_id', '!=', $this->branch->store_id)->firstOrFail();
        Livewire::test(CreateStorePackage::class)
            ->fillForm([
                'store_id' => $this->branch->store_id, 'name' => ['ar' => 'خطأ', 'en' => 'Wrong'], 'price_currency' => 'SYP', 'price_amount' => '10',
                'items' => [['product_id' => $other->id, 'quantity' => 1, 'options' => []]],
            ])
            ->call('create')->assertHasErrors();
        $this->assertFalse(StorePackage::query()->where('name->en', 'Wrong')->exists());
    }

    public function test_package_and_offer_lines_settle_consistently_with_the_restaurant(): void
    {
        $this->branch->store->forceFill(['restaurant_discount_percent' => 20])->save();
        Offer::query()->create(['store_id' => $this->branch->store_id, 'product_id' => $this->wrap->id, 'name' => ['en' => 'Ten', 'ar' => 'عشرة'],
            'discount_type' => 'percent', 'discount_value' => 10, 'funded_by' => 'restaurant', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(),
            'created_by_admin_id' => Admin::query()->value('id') ?? Admin::factory()->create()->id]);
        $token = $this->token();
        $option = fn (string $en) => ProductOption::where('product_id', $this->wrap->id)->where('name->en', $en)->valueOrFail('id');
        $this->api($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $this->branch->id, 'product_id' => $this->wrap->id, 'quantity' => 1,
            'options' => [['id' => $option('Saj bread')]]])->assertOk();
        $cart = $this->addToCart($token, 1)->assertOk()->json('data.cart');
        $order = Order::query()->with('items')->findOrFail($this->checkout($token, $cart['id'])->assertOk()->json('data.order.id'));

        $package = $order->items->firstWhere('store_package_id', $this->package->id);
        $wrap = $order->items->firstWhere('product_id', $this->wrap->id);
        $this->assertSame(['0.0000', null], [(string) $package->offer_discount_amount, $package->offer_funded_by], 'No offer on the package.');
        $this->assertSame('restaurant', $wrap->offer_funded_by);
        $subtotal = Money::of((string) $package->line_subtotal)->plus((string) $wrap->line_subtotal);
        $this->assertTrue($subtotal->isEqualTo((string) $order->subtotal));
        $base = $subtotal->minus((string) $wrap->offer_discount_amount);
        $this->assertTrue($base->isEqualTo((string) $order->restaurant_discount_base), 'Package at its price + wrap at its offer price.');
        $payable = $base->minus(Money::roundTo($base->multipliedBy('0.2'), 0));
        $this->assertTrue($payable->isEqualTo((string) $order->restaurant_payable_amount));

        // Driver pays exactly the payable; the settlement nets it against the customer's cash once.
        $admin = Admin::query()->where('is_active', true)->first() ?? Admin::factory()->create(['is_active' => true]);
        (new AdminAccessSeeder)->run();
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $driver = DemoPeopleSeeder::driver(1);
        $orders = app(OrderAdminService::class);
        $orders->accept($order->fresh(), $admin, 20);
        $orders->assignDriver($order->fresh(), $driver, $admin);
        $driverToken = $driver->createToken('pkg', ['driver', '*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $syp = Currency::query()->where('code', 'SYP')->firstOrFail();
        $present = fn ($v) => Denomination::presentString((string) $v, $syp);
        $this->withToken($driverToken)->getJson("/api/v1/driver/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.order.payment.restaurant_payable', $present($order->restaurant_payable_amount))
            ->assertJsonPath('data.order.items.1.package_contents.0.quantity', 2);
        $this->withToken($driverToken)->postJson("/api/v1/driver/orders/{$order->id}/restaurant-payment", ['amount' => $present($order->restaurant_payable_amount)])->assertOk();
        $this->withToken($driverToken)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        $this->withToken($driverToken)->postJson("/api/v1/driver/orders/{$order->id}/deliver", ['cash_collected' => $present($order->total)])->assertOk();
        $settlement = app(DriverCashSettlementService::class)->prepare($driver, $syp, now(PlatformSettings::timezone())->toDateString(), $admin);
        $this->assertTrue(Money::of($settlement->remaining_amount)->isEqualTo(Money::of((string) $order->total)->minus((string) $order->restaurant_payable_amount)));
        $this->assertSame('0.0000', $settlement->reimbursement_due_amount);
    }
}
