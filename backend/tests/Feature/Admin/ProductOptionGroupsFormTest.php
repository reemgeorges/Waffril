<?php

namespace Tests\Feature\Admin;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\Products\OptionGroupsSection;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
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
use App\Services\Catalog\ProductOptionService;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\Support\WaffrliFixtures;

/** 2027-01-06 — add-ons, sizes and choices are created, edited, priced and removed inside the product form. */
class ProductOptionGroupsFormTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private Store $shop;

    private Branch $branch;

    private Product $wrap;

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
        $this->category = Category::query()->create(['name' => ['ar' => 'أ', 'en' => 'C'], 'slug' => 'c', 'is_active' => true]);
        $this->wrap = $this->newProduct($this->shop);
        $this->admin = $this->superAdmin();
        $this->actingAsAdmin($this->admin);
    }

    private function newProduct(Store $store): Product
    {
        $product = $this->product($store);
        $product->categories()->attach($this->category->id);

        return $product;
    }

    private function addon(string $name, ?Store $store = null): ProductAddon
    {
        return app(ProductAddonService::class)->create(($store ?? $this->shop)->id, ['name' => ['ar' => "ع {$name}", 'en' => $name], 'price_currency' => 'SYP', 'price_amount' => '100000'], $this->admin);
    }

    private function sell(Product $product, ?Branch $branch = null): BranchProduct
    {
        return BranchProduct::query()->create(['branch_id' => ($branch ?? $this->branch)->id, 'product_id' => $product->id, 'price_currency' => 'SYP', 'price_amount' => '2000000', 'is_available' => true]);
    }

    /** @param array<string, string> $options Arabic => English */
    private function typed(string $kind, string $ar, string $en, array $options, array $more = []): array
    {
        return $more + ['kind' => $kind, 'name' => ['ar' => $ar, 'en' => $en], 'addons' => [],
            'options' => collect($options)->map(fn ($english, $arabic) => ['id' => null, 'addon_id' => null, 'name' => ['ar' => $arabic, 'en' => $english], 'max_quantity' => 1, 'is_active' => true])->values()->mapWithKeys(fn ($o, $i) => ["o{$i}" => $o])->all()] + OptionGroupsSection::blank();
    }

    private function open(?Product $product = null): mixed
    {
        return Livewire::test(EditProduct::class, ['record' => ($product ?? $this->wrap)->id]);
    }

    private function key(mixed $page, int $groupId): string
    {
        return (string) collect($page->get('data.option_groups'))->search(fn ($row) => (int) $row['id'] === $groupId);
    }

    public function test_a_product_is_created_with_addons_sizes_and_choices_on_one_page(): void
    {
        $garlic = $this->addon('Garlic');
        $page = Livewire::test(CreateProduct::class)
            ->assertSee(__('admin.option_groups.section'))->assertDontSee(__('admin.fields.max_quantity'))->assertDontSee(__('admin.fields.max_select'))
            ->fillForm(['store_id' => $this->shop->id])->fillForm(['name' => ['ar' => 'شاورما', 'en' => 'Shawarma'], 'categories' => [$this->category->id]]);
        // The first group is ready: optional add-ons of this store. A missing one is created on the spot.
        $key = array_key_first($page->get('data.option_groups'));
        $page->callAction(TestAction::make('createOption')->schemaComponent("option_groups.{$key}.addons"), ['name' => ['ar' => 'دبس رمان', 'en' => 'Molasses'], 'price_currency' => 'SYP', 'price_amount' => '2000'])->assertHasNoFormErrors();
        $molasses = ProductAddon::query()->latest('id')->firstOrFail();
        $this->assertEquals([$molasses->id], $page->get("data.option_groups.{$key}.addons"));
        $page->set("data.option_groups.{$key}.addons", [$garlic->id, $molasses->id])
            ->set('data.option_groups.size', $this->typed('size', 'الحجم', 'Size', ['صغير' => 'Small', 'كبير' => 'Large']))
            ->set('data.option_groups.bread', $this->typed('choice', 'الخبز', 'Bread', ['صاج' => 'Saj', 'تنور' => 'Tannour'], ['min_select' => 1, 'max_select' => 2]))
            ->call('create')->assertHasNoFormErrors();

        $product = Product::query()->latest('id')->firstOrFail();
        $this->assertSame([['addon', 0, null, 2], ['size', 1, 1, 2], ['choice', 1, 2, 2]], ProductOptionGroup::query()->where('product_id', $product->id)->orderBy('sort_order')->get()
            ->map(fn ($g) => [$g->kind, $g->minimumChoices(), $g->maximumChoices(), $g->options()->count()])->all());
        $this->assertSame([$garlic->id, $molasses->id], app(ProductAddonService::class)->selected($product));
        $this->assertSame([$this->shop->id, 200000.0], [$molasses->store_id, (float) $molasses->price_amount]);
        // Sold in a branch later: the add-ons are offered at their starting prices.
        $this->assertSame([100000.0, 200000.0], $this->sell($product)->options()->orderBy('product_option_id')->get()->map(fn ($p) => (float) $p->price_delta_amount)->all());
    }

    public function test_an_untouched_first_group_is_not_saved_and_an_unnamed_or_empty_one_is_refused(): void
    {
        $this->open()->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, ProductOptionGroup::query()->count());

        $this->open()->set('data.option_groups', ['g' => $this->typed('size', '', '', ['صغير' => 'Small'])])->call('save')->assertHasFormErrors(['option_groups.g.name.ar', 'option_groups.g.name.en']);
        $this->open()->set('data.option_groups', ['g' => $this->typed('size', 'الحجم', 'Size', [])])->call('save')->assertHasFormErrors(['option_groups.g.options']);
        $this->open()->set('data.option_groups', ['g' => $this->typed('choice', 'خبز', 'Bread', ['أ' => 'A'], ['min_select' => 2, 'max_select' => 1])])->call('save')->assertHasFormErrors(['option_groups.g.max_select']);
        $this->assertSame(0, ProductOptionGroup::query()->count());
    }

    public function test_saving_again_changes_nothing_and_edits_keep_ids_and_prices(): void
    {
        $row = $this->sell($this->wrap);
        $garlic = $this->addon('Garlic');
        $page = $this->open()->set('data.option_groups', ['a' => ['addons' => [$garlic->id]] + OptionGroupsSection::blank(), 'b' => $this->typed('size', 'الحجم', 'Size', ['صغير' => 'Small', 'كبير' => 'Large'])])
            ->call('save')->assertHasNoFormErrors();
        $state = fn () => [ProductOptionGroup::withTrashed()->orderBy('id')->get()->toArray(), ProductOption::withTrashed()->orderBy('id')->get()->toArray(), BranchProductOption::query()->orderBy('id')->get()->toArray()];
        $before = $state();
        $this->assertCount(3, $before[1]);
        // The same page saved twice (the rows now have their ids), and a page opened afresh.
        $page->call('save')->assertHasNoFormErrors();
        $this->open()->call('save')->assertHasNoFormErrors();
        $this->assertSame($before, $state());

        $size = ProductOptionGroup::query()->where('kind', 'size')->sole();
        [$small, $large] = $size->options()->orderBy('sort_order')->get()->all();
        $price = BranchProductOption::query()->create(['branch_product_id' => $row->id, 'product_option_id' => $large->id, 'price_delta_currency' => 'USD', 'price_delta_amount' => '1', 'is_available' => true]);

        $page = $this->open();
        $key = $this->key($page, $size->id);
        $options = $page->get("data.option_groups.{$key}.options");
        $largeKey = collect($options)->search(fn ($o) => (int) $o['id'] === $large->id);
        $options[$largeKey]['name'] = ['ar' => 'عائلي', 'en' => 'Family'];
        // Renamed, moved to the front, a third one added, the small one removed.
        $page->set("data.option_groups.{$key}.options", [$largeKey => $options[$largeKey], 'new' => ['id' => null, 'addon_id' => null, 'name' => ['ar' => 'وسط', 'en' => 'Medium'], 'max_quantity' => 1, 'is_active' => true]])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['Family', 'Medium'], $size->options()->orderBy('sort_order')->get()->map(fn ($o) => $o->getTranslation('name', 'en'))->all());
        $this->assertSame('Family', $large->fresh()->getTranslation('name', 'en'));
        $this->assertSoftDeleted($small);
        $this->assertSame('1.0000', (string) $price->fresh()->price_delta_amount);
        $this->assertSame([$garlic->id], app(ProductAddonService::class)->selected($this->wrap));
    }

    public function test_removing_a_group_keeps_the_library_and_choosing_again_brings_the_prices_back(): void
    {
        $this->sell($this->wrap);
        $garlic = $this->addon('Garlic');
        app(ProductAddonService::class)->sync($this->wrap, [$garlic->id], $this->admin);
        $option = $this->wrap->options()->sole();
        BranchProductOption::query()->where('product_option_id', $option->id)->sole()->update(['price_delta_amount' => '150000']);

        $this->open()->set('data.option_groups', [])->call('save')->assertHasNoFormErrors();
        $this->assertSoftDeleted($option);
        $this->assertSame(0, ProductOptionGroup::query()->where('product_id', $this->wrap->id)->count());
        $this->assertTrue($garlic->fresh()->is_active);

        $this->open()->set('data.option_groups', ['x' => ['addons' => [$garlic->id], 'name' => ['ar' => 'صوصات', 'en' => 'Sauces']] + OptionGroupsSection::blank()])->call('save')->assertHasNoFormErrors();
        $back = $this->wrap->options()->sole();
        $this->assertSame([$option->id, 'Sauces'], [$back->id, $back->group->getTranslation('name', 'en')]);
        $this->assertSame(150000.0, (float) BranchProductOption::query()->where('product_option_id', $option->id)->sole()->price_delta_amount);
    }

    public function test_addons_can_be_split_into_groups_but_stand_once_in_a_product(): void
    {
        [$garlic, $cheese] = [$this->addon('Garlic'), $this->addon('Cheese')];
        $group = fn (string $en, array $ids) => ['addons' => $ids, 'name' => ['ar' => "م {$en}", 'en' => $en]] + OptionGroupsSection::blank();
        $this->open()->set('data.option_groups', ['a' => $group('Sauces', [$garlic->id, $cheese->id]), 'b' => $group('Extras', [$cheese->id])])->call('save')->assertHasFormErrors();
        $this->assertSame(0, ProductOption::query()->count());

        $this->open()->set('data.option_groups', ['a' => $group('Sauces', [$garlic->id, $cheese->id])])->call('save')->assertHasNoFormErrors();
        $ids = $this->wrap->options()->orderBy('id')->pluck('id')->all();
        $page = $this->open();
        $key = array_key_first($page->get('data.option_groups'));
        $page->set("data.option_groups.{$key}.addons", [$garlic->id])->set('data.option_groups.b', $group('Extras', [$cheese->id]))->call('save')->assertHasNoFormErrors();
        $this->assertSame($ids, $this->wrap->options()->orderBy('id')->pluck('id')->all(), 'Moved, not created again.');
        $this->assertSame('Extras', $this->wrap->options()->where('addon_id', $cheese->id)->sole()->group->getTranslation('name', 'en'));
    }

    public function test_a_group_of_another_product_of_the_store_is_reused(): void
    {
        $pizza = $this->newProduct($this->shop);
        $garlic = $this->addon('Garlic');
        $this->open($pizza)->set('data.option_groups', ['a' => ['addons' => [$garlic->id]] + OptionGroupsSection::blank(), 'b' => $this->typed('size', 'الحجم', 'Size', ['صغير' => 'Small', 'كبير' => 'Large'])])->call('save')->assertHasNoFormErrors();
        $foreign = $this->newProduct($this->store());
        $this->open($foreign)->set('data.option_groups', ['b' => $this->typed('size', 'غريب', 'Foreign', ['أ' => 'A'])])->call('save')->assertHasNoFormErrors();

        $offered = OptionGroupsSection::reusable($this->shop->id, $this->wrap);
        $this->assertCount(2, $offered);
        $size = ProductOptionGroup::query()->where('product_id', $pizza->id)->where('kind', 'size')->sole();
        $page = $this->open()->callAction(TestAction::make('copyGroup')->schemaComponent(), ['group' => $size->id])->assertHasNoFormErrors();
        $this->assertCount(1, $page->get('data.option_groups'), 'It takes the place of the untouched first group.');
        $page->callAction(TestAction::make('copyGroup')->schemaComponent(), ['group' => ProductOptionGroup::query()->where('product_id', $pizza->id)->where('kind', 'addon')->sole()->id])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['size', 'addon'], ProductOptionGroup::query()->where('product_id', $this->wrap->id)->orderBy('sort_order')->pluck('kind')->all());
        $this->assertSame([$garlic->id], app(ProductAddonService::class)->selected($this->wrap));
        $this->assertSame(2, $size->options()->count(), 'The other product keeps its own options.');

        $this->expectException(BusinessRuleException::class);
        app(ProductOptionService::class)->copyRow($this->shop->id, ProductOptionGroup::query()->where('product_id', $foreign->id)->sole()->id);
    }

    public function test_branch_prices_are_set_from_the_group_in_either_currency(): void
    {
        $second = $this->branch($this->shop, $this->branch->city);
        $rows = [$this->sell($this->wrap), $this->sell($this->wrap, $second)];
        $garlic = $this->addon('Garlic');
        app(ProductAddonService::class)->sync($this->wrap, [$garlic->id], $this->admin);
        $option = $this->wrap->options()->sole();

        $page = $this->open();
        $action = TestAction::make('prices')->schemaComponent('option_groups')->arguments(['item' => $this->key($page, $option->option_group_id)]);
        $page->mountAction($action);
        $lines = $page->get('mountedActions.0.data.lines');
        $this->assertEquals([['SYP', '1000.00'], ['SYP', '1000.00']], array_values(array_map(fn ($l) => [$l['currency'], $l['amount']], $lines)), 'Shown in new SYP.');
        // Saved without a change: nothing changes.
        $before = BranchProductOption::query()->orderBy('id')->get()->toArray();
        $page->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame($before, BranchProductOption::query()->orderBy('id')->get()->toArray());

        $page->mountAction($action);
        $lines = $page->get('mountedActions.0.data.lines');
        [$first, $other] = array_keys($lines);
        $page->set("mountedActions.0.data.lines.{$first}.amount", '1500')->set("mountedActions.0.data.lines.{$other}.currency", 'USD')->set("mountedActions.0.data.lines.{$other}.amount", '0.25')
            ->set("mountedActions.0.data.lines.{$other}.is_available", false)->callMountedAction()->assertHasNoFormErrors();
        $price = fn (BranchProduct $row) => BranchProductOption::query()->where('branch_product_id', $row->id)->sole();
        $this->assertSame(['SYP', 150000.0, true], [$price($rows[0])->price_delta_currency, (float) $price($rows[0])->price_delta_amount, $price($rows[0])->is_available]);
        $this->assertSame(['USD', 0.25, false], [$price($rows[1])->price_delta_currency, (float) $price($rows[1])->price_delta_amount, $price($rows[1])->is_available]);
        $this->assertSame(100000.0, (float) $garlic->fresh()->price_amount, 'The library price stays.');
    }

    public function test_what_was_added_elsewhere_meanwhile_is_not_removed(): void
    {
        $page = $this->open();
        $cheese = $this->addon('Cheese');
        app(ProductAddonService::class)->sync($this->wrap, [$cheese->id], $this->admin);
        $page->call('save')->assertHasNoFormErrors();
        $this->assertSame([$cheese->id], app(ProductAddonService::class)->selected($this->wrap));

        // A row whose group is gone is not silently created again.
        $page = $this->open();
        ProductOptionGroup::query()->where('product_id', $this->wrap->id)->sole()->delete();
        $page->call('save')->assertHasFormErrors(['option_groups']);
    }

    public function test_refusals_leave_the_product_as_it_was(): void
    {
        $foreign = $this->addon('Foreign', tap($this->store(), fn ($store) => $store->forceFill(['usd_to_syp_rate' => '13000'])->save()));
        $garlic = $this->addon('Garlic');
        app(ProductAddonService::class)->sync($this->wrap, [$garlic->id], $this->admin);
        $service = app(ProductOptionService::class);
        $refused = function (array $rows, string $code) use ($service): void {
            try {
                $service->save($this->wrap, $rows, $service->seen($this->wrap), $this->admin);
                $this->fail('Expected '.$code);
            } catch (BusinessRuleException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        };
        $refused([['addons' => [$foreign->id]] + OptionGroupsSection::blank()], 'addon_not_available');
        $refused([['id' => 999999] + OptionGroupsSection::blank()], 'options_changed');
        $this->assertSame([$garlic->id], app(ProductAddonService::class)->selected($this->wrap));

        $package = StorePackage::query()->create(['store_id' => $this->shop->id, 'name' => ['ar' => 'ب', 'en' => 'Box'], 'price_currency' => 'USD', 'price_amount' => '9', 'is_active' => true]);
        $package->items()->create(['product_id' => $this->wrap->id, 'quantity' => 1, 'options' => [['id' => $this->wrap->options()->sole()->id, 'quantity' => 1]]]);
        $refused([], 'addon_in_package');
        $this->open()->set('data.option_groups', [])->fillForm(['name' => ['ar' => 'اسم آخر', 'en' => 'Another name']])->call('save')->assertHasFormErrors(['option_groups']);
        $this->assertNotSame('Another name', $this->wrap->fresh()->getTranslation('name', 'en'), 'The product is saved with its options or not at all.');

        $this->assertSame(403, rescue(fn () => $service->save($this->wrap, [], [], $this->employee(['catalog.view'])), fn ($e) => $e->getStatus(), false));
    }

    public function test_an_existing_group_keeps_working_and_can_become_optional_addons(): void
    {
        $group = ProductOptionGroup::query()->create(['product_id' => $this->wrap->id, 'name' => ['ar' => 'زيادات', 'en' => 'Extras'], 'kind' => 'choice', 'min_select' => 1, 'max_select' => 2]);
        $pickles = ProductOption::query()->create(['option_group_id' => $group->id, 'name' => ['ar' => 'مخلل', 'en' => 'Pickles'], 'max_quantity' => 3]);
        $size = ProductOptionGroup::query()->create(['product_id' => $this->wrap->id, 'name' => ['ar' => 'الحجم', 'en' => 'Size'], 'kind' => 'size', 'min_select' => 0, 'max_select' => 1]);
        ProductOption::query()->create(['option_group_id' => $size->id, 'name' => ['ar' => 'كبير', 'en' => 'Large']]);
        $this->open()->call('save')->assertHasNoFormErrors();
        $this->assertSame([1, 2, 3], [$group->fresh()->min_select, $group->fresh()->max_select, $pickles->fresh()->max_quantity]);
        $this->assertSame([0, 1], [$size->fresh()->min_select, $size->fresh()->max_select], 'Saving makes nothing required.');
        $size->options()->delete();
        $size->delete();

        $page = $this->open();
        $page->set('data.option_groups.'.$this->key($page, $group->id).'.kind', 'addon')->call('save')->assertHasNoFormErrors();
        $this->assertSame([0, null], [$group->fresh()->minimumChoices(), $group->fresh()->maximumChoices()]);
        $this->assertSame('Pickles', $pickles->fresh()->getTranslation('name', 'en'));
        $this->assertSame([$pickles->id], $this->wrap->options()->pluck('id')->all());
    }
}
