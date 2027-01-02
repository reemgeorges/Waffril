<?php

namespace Tests\Feature\Admin;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\ProductAddons\Pages\CreateProductAddon;
use App\Filament\Resources\ProductAddons\Pages\EditProductAddon;
use App\Filament\Resources\ProductAddons\Pages\ListProductAddons;
use App\Filament\Resources\ProductAddons\RelationManagers\ProductsUsingAddonRelationManager;
use App\Filament\Resources\Products\OptionGroupsSection;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\RelationManagers\ProductsRelationManager;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\Store;
use App\Models\StorePackage;
use App\Services\Catalog\ProductAddonService;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\Support\WaffrliFixtures;

/** 2027-01-05 — the store's add-on library: management, the product form, prices per branch, and what never changes. */
class ProductAddonLibraryTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private Store $shop;

    private Branch $branch;

    private Product $burger;

    private Admin $admin;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usd();
        Currency::query()->firstOrCreate(['code' => 'SYP'], ['name' => ['ar' => 'ليرة سورية', 'en' => 'Syrian pound'], 'symbol' => 'SYP', 'decimals' => 0, 'exchange_rate' => '13000', 'is_active' => true]);
        $this->shop = $this->store();
        $this->shop->forceFill(['usd_to_syp_rate' => '13000'])->save();
        $this->branch = $this->branch($this->shop, $this->city());
        $this->burger = $this->product($this->shop);
        $this->category = Category::query()->create(['name' => ['ar' => 'أ', 'en' => 'C'], 'slug' => 'c', 'is_active' => true]);
        $this->burger->categories()->attach($this->category->id);
        $this->admin = $this->superAdmin();
        $this->actingAsAdmin($this->admin);
    }

    private function library(): ProductAddonService
    {
        return app(ProductAddonService::class);
    }

    private function addon(string $name = 'Cheese', string $currency = 'USD', string $amount = '0.5', ?Store $store = null): ProductAddon
    {
        return $this->library()->create(($store ?? $this->shop)->id, ['name' => ['ar' => "ع {$name}", 'en' => $name], 'price_currency' => $currency, 'price_amount' => $amount], $this->admin);
    }

    /** The option groups of the product form with these add-ons in one group. */
    private function rowsWith(ProductAddon ...$addons): array
    {
        return ['g' => ['addons' => array_map(fn (ProductAddon $addon) => $addon->id, $addons)] + OptionGroupsSection::blank()];
    }

    /** The key of the form row that holds record $id ($path: the repeater's state). */
    private function keyOf(mixed $page, string $path, int $id): string
    {
        return (string) collect($page->get($path))->search(fn ($row) => (int) $row['id'] === $id);
    }

    private function sell(Product $product, Branch $branch): BranchProduct
    {
        return BranchProduct::query()->create(['branch_id' => $branch->id, 'product_id' => $product->id, 'price_currency' => 'USD', 'price_amount' => '5', 'is_available' => true]);
    }

    public function test_an_addon_is_created_found_and_edited_in_the_dashboard(): void
    {
        Livewire::test(CreateProductAddon::class)
            ->fillForm(['store_id' => $this->shop->id, 'name' => ['ar' => 'جبنة إضافية', 'en' => 'Extra cheese'], 'price_currency' => 'SYP', 'price_amount' => '50'])
            ->call('create')->assertHasNoFormErrors();
        $addon = ProductAddon::query()->sole();
        $this->assertSame([$this->shop->id, 'SYP', 5000.0, true], [$addon->store_id, $addon->price_currency, (float) $addon->price_amount, $addon->is_active], 'Typed in new SYP, stored in old.');

        $other = $this->addon('Onion');
        Livewire::test(ListProductAddons::class)->assertCanSeeTableRecords([$addon, $other])
            ->searchTable('جبنة')->assertCanSeeTableRecords([$addon])->assertCanNotSeeTableRecords([$other])
            ->searchTable('onion')->assertCanSeeTableRecords([$other])->assertCanNotSeeTableRecords([$addon]);

        Livewire::test(EditProductAddon::class, ['record' => $addon->id])->assertFormSet(['price_amount' => '50', 'name.ar' => 'جبنة إضافية'])
            ->fillForm(['price_amount' => '60'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(6000.0, (float) $addon->fresh()->price_amount);
    }

    public function test_the_product_form_selects_shared_addons_and_creates_the_linked_options(): void
    {
        $this->sell($this->burger, $this->branch);
        [$cheese, $onion] = [$this->addon('Cheese'), $this->addon('Onion', 'SYP', '3000')];
        Livewire::test(EditProduct::class, ['record' => $this->burger->id])
            ->set('data.option_groups', $this->rowsWith($cheese, $onion))->call('save')->assertHasNoFormErrors();

        $group = ProductOptionGroup::query()->where('product_id', $this->burger->id)->sole();
        $this->assertSame(['addon', 0, null, 'الإضافات'], [$group->kind, $group->minimumChoices(), $group->maximumChoices(), $group->getTranslation('name', 'ar')], 'Optional; customers may take them all.');
        $options = $this->burger->options()->orderBy('sort_order')->get();
        $this->assertSame([$cheese->id, $onion->id], $options->pluck('addon_id')->all());
        $this->assertSame(['ar' => 'ع Cheese', 'en' => 'Cheese'], $options[0]->getTranslations('name'));
        $this->assertSame([1, 1], $options->pluck('max_quantity')->all(), 'Taken or not, never several times.');
        $prices = BranchProductOption::query()->orderBy('product_option_id')->get();
        $this->assertSame([['USD', 0.5], ['SYP', 3000.0]], $prices->map(fn ($p) => [$p->price_delta_currency, (float) $p->price_delta_amount])->all());

        // The same add-on in a second product: another option, the same library entry.
        $pizza = $this->product($this->shop);
        $pizza->categories()->attach($this->category->id);
        Livewire::test(EditProduct::class, ['record' => $pizza->id])->set('data.option_groups', $this->rowsWith($cheese))->call('save')->assertHasNoFormErrors();
        $this->assertSame(2, $cheese->options()->count());
        $this->assertSame(2, ProductAddon::query()->count());
        // A branch that starts selling it later gets the starting price too.
        $row = $this->sell($pizza, $this->branch);
        $this->assertSame(0.5, (float) $row->options()->sole()->price_delta_amount);

        // Opening and saving without a change changes nothing.
        $before = ProductOption::query()->get()->toArray();
        $page = Livewire::test(EditProduct::class, ['record' => $this->burger->id]);
        $this->assertEquals([$cheese->id, $onion->id], $page->get('data.option_groups.'.$this->keyOf($page, 'data.option_groups', $group->id).'.addons'));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame($before, ProductOption::query()->get()->toArray());
    }

    public function test_a_new_product_takes_addons_on_the_create_page_and_inside_the_store(): void
    {
        $cheese = $this->addon();
        $form = ['name' => ['ar' => 'بيتزا', 'en' => 'Pizza'], 'categories' => [$this->category->id], 'option_groups' => $this->rowsWith($cheese)];
        Livewire::test(CreateProduct::class)->fillForm(['store_id' => $this->shop->id])->fillForm($form)->call('create')->assertHasNoFormErrors();
        $this->assertSame([$cheese->id], $this->library()->selected(Product::query()->latest('id')->first()));

        Livewire::test(ProductsRelationManager::class, ['ownerRecord' => $this->shop, 'pageClass' => EditStore::class])
            ->callAction(TestAction::make('create')->table(), ['name' => ['ar' => 'شاورما', 'en' => 'Shawarma']] + $form)->assertHasNoFormErrors();
        $shawarma = Product::query()->latest('id')->first();
        $this->assertSame('Shawarma', $shawarma->getTranslation('name', 'en'));
        $this->assertSame([$cheese->id], $this->library()->selected($shawarma));
    }

    public function test_an_addon_created_inside_the_product_form_joins_the_library_and_is_selected(): void
    {
        $page = Livewire::test(EditProduct::class, ['record' => $this->burger->id]);
        $key = array_key_first($page->get('data.option_groups'));
        $page->callAction(TestAction::make('createOption')->schemaComponent("option_groups.{$key}.addons"),
            ['name' => ['ar' => 'صوص', 'en' => 'Sauce'], 'price_currency' => 'USD', 'price_amount' => '0.25'])
            ->assertHasNoFormErrors();
        $sauce = ProductAddon::query()->sole();
        $this->assertSame([$this->shop->id, 'Sauce'], [$sauce->store_id, $sauce->getTranslation('name', 'en')]);
        $page->assertSet("data.option_groups.{$key}.addons", [$sauce->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame([$sauce->id], $this->library()->selected($this->burger));
    }

    public function test_another_stores_addons_are_neither_offered_nor_accepted(): void
    {
        $other = $this->store();
        $other->forceFill(['usd_to_syp_rate' => '13000'])->save();
        $foreign = $this->addon('Foreign', 'USD', '1', $other);
        $mine = $this->addon();
        $page = Livewire::test(EditProduct::class, ['record' => $this->burger->id]);
        $key = array_key_first($page->get('data.option_groups'));
        $this->assertSame([$mine->id], array_keys($page->instance()->getSchema('form')->getFlatFields(withHidden: true)["option_groups.{$key}.addons"]->getOptions()));
        $page->set("data.option_groups.{$key}.addons", [$foreign->id])->call('save')->assertHasFormErrors(["option_groups.{$key}.addons.0"]);
        $this->assertRefused(fn () => $this->library()->sync($this->burger, [$foreign->id], $this->admin), 'addon_not_available');
        $this->assertSame(0, ProductOption::query()->count());
    }

    private function assertRefused(\Closure $call, string $code): void
    {
        try {
            $call();
            $this->fail('Expected '.$code);
        } catch (BusinessRuleException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }

    public function test_prices_are_separate_per_product_and_branch_and_survive_removal(): void
    {
        $cheese = $this->addon();
        $second = $this->branch($this->shop, $this->branch->city);
        $pizza = $this->product($this->shop);
        foreach ([$this->burger, $pizza] as $product) {
            $this->library()->sync($product, [$cheese->id], $this->admin);
            $this->sell($product, $this->branch);
            $this->sell($product, $second);
        }
        $option = $this->burger->options()->sole();
        $price = fn (Branch $branch, Product $product) => BranchProductOption::query()->where('product_id', $product->id)
            ->whereHas('branchProduct', fn ($q) => $q->where('branch_id', $branch->id))->sole();
        $price($this->branch, $this->burger)->update(['price_delta_currency' => 'SYP', 'price_delta_amount' => '9000']);
        $this->library()->update($cheese, ['price_currency' => 'USD', 'price_amount' => '2'], $this->admin);

        $this->assertSame(['SYP', 9000.0], [$price($this->branch, $this->burger)->price_delta_currency, (float) $price($this->branch, $this->burger)->price_delta_amount]);
        foreach ([[$second, $this->burger], [$this->branch, $pizza], [$second, $pizza]] as [$branch, $product]) {
            $this->assertSame(0.5, (float) $price($branch, $product)->price_delta_amount, 'A new default changes no existing price.');
        }

        // Removed from one product: the library and the other product keep it.
        $this->library()->sync($this->burger, [], $this->admin);
        $this->assertSoftDeleted($option);
        $this->assertSame([$cheese->id], $this->library()->selected($pizza));
        $this->assertNotNull($cheese->fresh());
        // Chosen again: the same option id with the branch price it had.
        $this->library()->sync($this->burger, [$cheese->id], $this->admin);
        $this->assertSame($option->id, $this->burger->options()->sole()->id);
        $this->assertSame(9000.0, (float) $price($this->branch, $this->burger)->price_delta_amount);
    }

    public function test_a_new_name_reaches_every_product_and_no_past_order(): void
    {
        $cheese = $this->addon();
        $pizza = $this->product($this->shop);
        $this->library()->sync($this->burger, [$cheese->id], $this->admin);
        $this->library()->sync($pizza, [$cheese->id], $this->admin);
        $order = $this->order($this->customer(), $this->branch, '10');
        $line = $order->items()->first();
        $line->options()->create(['product_option_id' => $this->burger->options()->sole()->id, 'group_name' => 'Add-ons', 'option_name' => 'Cheese', 'quantity' => 1, 'unit_price_delta' => 0]);

        Livewire::test(EditProductAddon::class, ['record' => $cheese->id])->fillForm(['name' => ['ar' => 'قشقوان', 'en' => 'Kashkaval']])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['Kashkaval', 'Kashkaval'], ProductOption::query()->get()->map(fn ($o) => $o->getTranslation('name', 'en'))->all());
        $this->assertSame('Cheese', $line->options()->sole()->option_name);
    }

    public function test_an_addon_in_use_is_deactivated_not_deleted(): void
    {
        [$cheese, $free] = [$this->addon(), $this->addon('Unused')];
        $this->library()->sync($this->burger, [$cheese->id], $this->admin);
        $this->assertRefused(fn () => $this->library()->delete($cheese, $this->admin), 'addon_in_use');

        $list = Livewire::test(ListProductAddons::class)->assertActionDisabled(TestAction::make('delete')->table($cheese));
        $list->mountAction(TestAction::make('deactivate')->table($cheese))->assertMountedActionModalSee($this->burger->name)->callMountedAction()->assertHasNoFormErrors();
        $this->assertFalse($cheese->fresh()->is_active);
        $this->assertFalse($this->burger->options()->sole()->is_active, 'Customers stop seeing it.');
        // Still shown as chosen here, not offered to another product.
        $page = Livewire::test(EditProduct::class, ['record' => $this->burger->id]);
        $this->assertEquals([[$cheese->id]], array_column($page->get('data.option_groups'), 'addons'));
        $page->call('save')->assertHasNoFormErrors();
        $this->assertRefused(fn () => $this->library()->sync($this->product($this->shop), [$cheese->id], $this->admin), 'addon_not_available');

        $this->library()->setActive($cheese, true, true, $this->admin);
        $this->assertTrue($this->burger->options()->sole()->is_active);
        $this->library()->setActive($cheese, false, false, $this->admin);
        $this->assertTrue($this->burger->options()->sole()->is_active, 'Kept in the current products when asked to.');

        $list->callAction(TestAction::make('delete')->table($free));
        $this->assertSoftDeleted($free);
    }

    public function test_usage_lists_the_products_and_removes_it_from_one(): void
    {
        $cheese = $this->addon();
        $pizza = $this->product($this->shop);
        $this->library()->sync($this->burger, [$cheese->id], $this->admin);
        $this->library()->sync($pizza, [$cheese->id], $this->admin);
        $option = $this->burger->options()->sole();
        Livewire::test(ProductsUsingAddonRelationManager::class, ['ownerRecord' => $cheese, 'pageClass' => EditProductAddon::class])
            ->assertCanSeeTableRecords([$option, $pizza->options()->sole()])
            ->callAction(TestAction::make('remove')->table($option));
        $this->assertSame([], $this->library()->selected($this->burger));
        $this->assertSame([$cheese->id], $this->library()->selected($pizza));
    }

    public function test_an_addon_fixed_in_an_active_package_is_not_removed(): void
    {
        $cheese = $this->addon();
        $this->library()->sync($this->burger, [$cheese->id], $this->admin);
        $package = StorePackage::query()->create(['store_id' => $this->shop->id, 'name' => ['ar' => 'ب', 'en' => 'Box'], 'price_currency' => 'USD', 'price_amount' => '9', 'is_active' => true]);
        $package->items()->create(['product_id' => $this->burger->id, 'quantity' => 1, 'options' => [['id' => $this->burger->options()->sole()->id, 'quantity' => 1]]]);
        $this->assertRefused(fn () => $this->library()->sync($this->burger, [], $this->admin), 'addon_in_package');
        $this->assertSame([$cheese->id], $this->library()->selected($this->burger));
    }

    public function test_existing_options_stay_as_they_are_and_join_the_library_only_when_asked(): void
    {
        $group = ProductOptionGroup::query()->create(['product_id' => $this->burger->id, 'name' => ['ar' => 'زيادات', 'en' => 'Extras'], 'kind' => 'addon', 'min_select' => 0, 'max_select' => 1]);
        $option = ProductOption::query()->create(['option_group_id' => $group->id, 'name' => ['ar' => 'جبنة', 'en' => 'Cheese'], 'max_quantity' => 2]);
        ProductOption::query()->create(['option_group_id' => $group->id, 'name' => ['ar' => 'خس', 'en' => 'Lettuce']]);
        // The same name in the library: nothing is merged.
        $cheese = $this->addon('Cheese');
        $this->library()->sync($this->burger, [$cheese->id], $this->admin);
        $this->assertSame(3, $this->burger->options()->count());
        $this->assertSame([0, null], [$group->fresh()->minimumChoices(), $group->fresh()->maximumChoices()], 'Optional extras have no limit.');
        $this->assertNull($option->fresh()->addon_id);

        $page = Livewire::test(EditProduct::class, ['record' => $this->burger->id]);
        $row = $this->keyOf($page, 'data.option_groups', $group->id);
        $item = $this->keyOf($page, "data.option_groups.{$row}.options", $option->id);
        $page->callAction(TestAction::make('saveToLibrary')->schemaComponent("option_groups.{$row}.options")->arguments(['item' => $item]), ['price_currency' => 'USD', 'price_amount' => '1'])->assertHasNoFormErrors();
        $adopted = $option->fresh()->addon;
        $this->assertSame([$this->shop->id, 'Cheese'], [$adopted->store_id, $adopted->getTranslation('name', 'en')]);
        $this->assertSame(3, $this->burger->options()->count());
        // The form goes on with the same option.
        $page->call('save')->assertHasNoFormErrors();
        $this->assertEqualsCanonicalizing([$cheese->id, $adopted->id], $this->library()->selected($this->burger));
        $this->assertSame([$adopted->id, 2], [$option->fresh()->addon_id, $option->fresh()->max_quantity], 'Kept for carts saved before.');
    }

    public function test_dollar_prices_need_the_store_rate_and_the_permission_is_required(): void
    {
        $bare = $this->store();
        Livewire::test(CreateProductAddon::class)
            ->fillForm(['store_id' => $bare->id, 'name' => ['ar' => 'أ', 'en' => 'A'], 'price_currency' => 'USD', 'price_amount' => '1'])
            ->call('create')->assertHasFormErrors(['price_currency']);
        $this->addon('Free', 'SYP', '0', $bare);

        $viewer = $this->employee(['catalog.view']);
        $this->assertSame(403, rescue(fn () => $this->library()->sync($this->burger, [], $viewer), fn ($e) => $e->getStatus(), false));
        $this->actingAsAdmin($viewer);
        Livewire::test(ListProductAddons::class)->assertOk();
        Livewire::test(CreateProductAddon::class)->assertForbidden();
        $this->actingAsAdmin($this->employee(['orders.view']));
        Livewire::test(ListProductAddons::class)->assertForbidden();
    }
}
