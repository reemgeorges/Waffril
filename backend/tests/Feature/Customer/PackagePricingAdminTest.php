<?php

namespace Tests\Feature\Customer;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\Branches\Pages\EditBranch;
use App\Filament\Resources\Branches\RelationManagers\BranchProductsRelationManager;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\BranchOptionPricesRelationManager;
use App\Filament\Resources\Products\RelationManagers\BranchPricesRelationManager;
use App\Filament\Resources\StorePackages\Pages\CreateStorePackage;
use App\Filament\Resources\StorePackages\Pages\EditStorePackage;
use App\Filament\Resources\StorePackages\Pages\ListStorePackages;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Product;
use App\Models\StorePackage;
use App\Support\Catalog\CatalogPrice;
use Brick\Math\BigDecimal;
use Database\Seeders\AdminAccessSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * 2026-12-29 — prices in the currency they were entered in, SYP package
 * prices from the form to the order, and the "free item" label.
 */
class PackagePricingAdminTest extends CustomerTestCase
{
    protected Branch $branch;

    protected Product $side;

    protected function setUp(): void
    {
        parent::setUp();
        config(['waffrli.currency.customer_currencies' => ['SYP'], 'waffrli.currency.operational_default' => 'SYP']);
        (new AdminAccessSeeder)->run();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $this->actingAs($admin, 'admin_web');
        $this->branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $this->branch->store->forceFill(['usd_to_syp_rate' => '12000'])->save();
        $this->side = Product::query()->where('store_id', $this->branch->store_id)
            ->whereDoesntHave('optionGroups', fn ($q) => $q->where('is_active', true)->where('min_select', '>', 0))
            ->whereHas('branchProducts', fn ($q) => $q->where('branch_id', $this->branch->id)->where('is_available', true))->firstOrFail();
    }

    /** The create form with everything but the price, filled the way a person does. */
    protected function form(string $name): Testable
    {
        return Livewire::test(CreateStorePackage::class)->fillForm([
            'store_id' => $this->branch->store_id, 'is_active' => true, 'name' => ['ar' => $name, 'en' => $name],
            'items' => [['product_id' => $this->side->id, 'quantity' => 1]],
            'branches' => [['branch_id' => $this->branch->id, 'is_available' => true]],
        ]);
    }

    protected function text(string $html): string
    {
        return preg_replace('/[\s\x{2066}-\x{2069}]+/u', ' ', strip_tags($html));
    }

    public function test_a_syp_package_is_right_from_the_form_to_the_order(): void
    {
        // Choosing SYP before typing the amount used to answer 500.
        $this->form('SYP box')->set('data.price_currency', 'SYP')->assertOk()->assertSee(__('admin.pricing.syp_unit.new'))
            ->set('data.price_amount', '325.50')->assertSee(__('admin.pricing.preview_syp', ['price' => '325.50 '.__('admin.pricing.syp_unit.new')]))
            ->call('create')->assertHasNoFormErrors();
        $package = StorePackage::query()->where('name->en', 'SYP box')->sole();
        $this->assertSame(['SYP', '32550.0000'], [$package->price_currency, (string) $package->price_amount]);

        // Saving again and again, on one open page and on new ones, never changes it.
        $page = Livewire::test(EditStorePackage::class, ['record' => $package->id]);
        foreach (range(1, 3) as $i) {
            $page->call('save')->assertHasNoFormErrors();
            Livewire::test(EditStorePackage::class, ['record' => $package->id])->call('save')->assertHasNoFormErrors();
            $this->assertSame('32550.0000', (string) $package->fresh()->price_amount);
        }

        // Dashboard, both customer endpoints, cart and order.
        $this->assertStringContainsString('325.50', $this->text(Livewire::test(ListStorePackages::class)->html()));
        $token = $this->loginCustomer($this->demoCustomer(6));
        $listed = collect($this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages")->assertOk()->json('data.packages'))->firstWhere('id', $package->id);
        $this->assertSame('325.50', $listed['price']['amount']);
        $this->assertFalse($listed['contents'][0]['is_free']);
        $cart = $this->api($token)->postJson('/api/v1/customer/cart/packages', ['branch_id' => $this->branch->id, 'package_id' => $package->id, 'quantity' => 2])->assertOk()->json('data.cart');
        $address = $this->demoCustomer(6)->addresses()->where('is_default', true)->value('id') ?? $this->demoCustomer(6)->addresses()->value('id');
        $orderId = $this->api($token)->postJson("/api/v1/customer/carts/{$cart['id']}/checkout", ['address_id' => $address], ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->json('data.order.id');
        $this->assertSame('65100.0000', (string) Order::query()->findOrFail($orderId)->subtotal);
    }

    public function test_changing_the_currency_asks_for_the_amount_again(): void
    {
        $this->form('Switch')->set('data.price_currency', 'USD')->set('data.price_amount', '2.5')
            ->set('data.price_currency', 'SYP')->assertSet('data.price_amount', null)
            ->call('create')->assertHasFormErrors(['price_amount']);
        $this->assertFalse(StorePackage::query()->where('name->en', 'Switch')->exists(), 'A missing price is not a price of zero.');
    }

    public function test_a_usd_package_shows_usd_to_staff_and_syp_to_customers(): void
    {
        $this->form('USD box')->set('data.price_currency', 'USD')->set('data.price_amount', '2.375')
            ->assertSee('285.00 '.__('admin.pricing.syp_unit.new'))->call('create')->assertHasNoFormErrors();
        $package = StorePackage::query()->where('name->en', 'USD box')->sole();
        Livewire::test(EditStorePackage::class, ['record' => $package->id])->call('save')->call('save')->assertHasNoFormErrors();
        $this->assertSame('2.3750', (string) $package->fresh()->price_amount);
        $this->assertMatchesRegularExpression('/USD 2\.375(?!\d)/', $this->text(Livewire::test(ListStorePackages::class)->html()), 'All decimals, not rounded.');

        $token = $this->loginCustomer($this->demoCustomer(6));
        $listed = collect($this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/packages")->assertOk()->json('data.packages'))->firstWhere('id', $package->id);
        $this->assertSame('285.00', $listed['price']['amount']);
    }

    public function test_the_free_label_is_only_on_products_marked_free(): void
    {
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            [$free, $included] = [__('admin.packages.is_free'), __('admin.packages.is_included')];
            $page = $this->form('Gift '.$locale)->set('data.price_currency', 'SYP')->set('data.price_amount', '100')->assertSee($included)->assertDontSee($free);
            $key = array_key_first($page->get('data.items'));
            $page->set("data.items.{$key}.is_free", true)->assertSee($free)->assertDontSee($included)->call('create')->assertHasNoFormErrors();
            $package = StorePackage::query()->where('name->en', 'Gift '.$locale)->sole();
            $this->assertTrue($package->items->sole()->is_free);
            // The paid package itself is never shown as free.
            $list = $this->text(Livewire::test(ListStorePackages::class)->html());
            $this->assertStringNotContainsString($free, $list);
            $this->assertStringContainsString('100', $list);
        }
    }

    public function test_branch_tables_show_the_original_currency_and_customers_still_pay_syp(): void
    {
        $rows = BranchProduct::query()->where('branch_id', $this->branch->id)->orderBy('id')->take(3)->get();
        $this->assertCount(3, $rows);
        $rows[0]->update(['price_currency' => 'USD', 'price_amount' => '2.75']);
        $rows[1]->update(['price_currency' => 'SYP', 'price_amount' => '32550']);
        $before = BranchProduct::query()->orderBy('id')->get()->map->getAttributes()->all();

        $column = fn (string $manager, $owner, string $pageClass, string $name, $record) => $this->text((string) Livewire::test($manager, ['ownerRecord' => $owner, 'pageClass' => $pageClass])
            ->assertOk()->instance()->getTable()->getColumn($name)->record($record)->toHtml());
        foreach ([$rows[0], $rows[1]] as $i => $row) {
            $row->refresh();
            foreach ([
                $column(BranchProductsRelationManager::class, $this->branch, EditBranch::class, 'price', $row),
                $column(BranchPricesRelationManager::class, $row->product, EditProduct::class, 'price', $row),
            ] as $shown) {
                $this->assertStringContainsString($i === 0 ? 'USD 2.75' : '325.50', $shown);
                $this->assertStringNotContainsString($i === 0 ? '330' : 'USD', $shown);
            }
        }
        // An older base-currency price: what staff typed (USD here, no approved SYP rate).
        $legacy = $rows[2]->fresh();
        $this->assertNull($legacy->price_currency);
        $this->assertStringContainsString('USD', $column(BranchProductsRelationManager::class, $this->branch, EditBranch::class, 'price', $legacy));

        $option = BranchProductOption::query()->whereHas('branchProduct', fn ($q) => $q->where('branch_id', $this->branch->id))->firstOrFail();
        $option->update(['price_delta_currency' => 'USD', 'price_delta_amount' => '0.50']);
        $this->assertStringContainsString('+ USD 0.50', $column(BranchOptionPricesRelationManager::class, $option->branchProduct->product, EditProduct::class, 'price_delta', $option->fresh()));

        // Display only: nothing stored changed, and customers still see SYP at the store's rate.
        $this->assertEquals($before, BranchProduct::query()->orderBy('id')->get()->map->getAttributes()->all());
        $token = $this->loginCustomer($this->demoCustomer(6));
        $this->assertSame('330.00', $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/products/{$rows[0]->product_id}")->assertOk()->json('data.product.price.amount'));
    }

    public function test_a_missing_price_is_refused_not_free(): void
    {
        $syp = Currency::query()->where('code', 'SYP')->firstOrFail();
        foreach ([['SYP', null], [null, null]] as [$currency, $amount]) {
            try {
                CatalogPrice::inTarget($currency, $amount, $this->branch->store, $syp, null, fn ($v) => BigDecimal::of($v));
                $this->fail('A missing price must not become 0.');
            } catch (BusinessRuleException $e) {
                $this->assertSame('item_unavailable', $e->errorCode);
            }
        }
    }

    public function test_the_price_check_reports_and_never_writes(): void
    {
        $unit = BranchProduct::query()->where('branch_id', $this->branch->id)->where('product_id', $this->side->id)->firstOrFail();
        $unit->update(['price_currency' => 'SYP', 'price_amount' => '30000']);
        foreach (['Right' => '25000', 'Old pounds' => '2500000', 'Dollars as SYP' => '250', 'Zero' => '0'] as $name => $amount) {
            $package = StorePackage::query()->create(['store_id' => $this->branch->store_id, 'name' => ['ar' => $name, 'en' => $name], 'price_currency' => 'SYP', 'price_amount' => $amount, 'is_active' => true]);
            $package->items()->create(['product_id' => $this->side->id, 'quantity' => 1]);
            $package->branches()->create(['branch_id' => $this->branch->id, 'is_available' => true]);
        }
        $before = StorePackage::query()->orderBy('id')->get()->map->getAttributes()->all();
        $this->artisan('waffrli:package-price-check')->expectsOutputToContain('too_high')->expectsOutputToContain('too_low')->expectsOutputToContain('zero_price')
            ->expectsOutputToContain('Packages checked: 4. To review: 3. Nothing was changed.')->assertSuccessful();
        $this->assertEquals($before, StorePackage::query()->orderBy('id')->get()->map->getAttributes()->all());
    }
}
