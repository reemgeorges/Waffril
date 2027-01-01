<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Stores\Pages\CreateStore;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Models\Currency;
use App\Models\StoreCategory;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Grid;
use Livewire\Livewire;
use Tests\Support\WaffrliFixtures;

/**
 * 2026-12-29 — the store page uses its width: details beside visibility and
 * logo, the money terms in one row, the store application in full width.
 * Every field that was there before is still there.
 */
class StoreFormLayoutTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private const FIELDS = ['categories', 'contact_phone', 'contact_whatsapp', 'description.ar', 'description.en', 'image', 'is_active', 'logo', 'name.ar', 'name.en',
        'plus_discount_percent', 'restaurant_discount_percent', 'slug', 'sort_order', 'store_app_branches', 'store_app_enabled', 'store_default_minutes', 'usd_to_syp_rate'];

    protected function setUp(): void
    {
        parent::setUp();
        Currency::query()->firstOrCreate(['code' => 'SYP'], ['name' => ['ar' => 'ليرة سورية', 'en' => 'Syrian pound'], 'symbol' => 'SYP', 'decimals' => 0, 'exchange_rate' => '13000', 'is_active' => true]);
    }

    public function test_every_field_is_kept_and_the_rows_are_balanced_in_both_languages(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        $store = $this->store();
        foreach (['ar', 'en'] as $locale) {
            app()->setLocale($locale);
            $page = Livewire::test(EditStore::class, ['record' => $store->id])->assertOk();
            $form = $page->instance()->getSchema('form');
            $fields = collect($form->getFlatComponents(withHidden: true))->filter(fn ($c) => $c instanceof Field)->map(fn (Field $f) => $f->getName())->unique()->sort()->values()->all();
            $this->assertSame(self::FIELDS, $fields);

            $rows = collect($form->getComponents())->filter(fn ($c) => $c instanceof Grid)->values();
            $this->assertCount(2, $rows);
            $this->assertCount(3, $rows[1]->getChildSchema()->getComponents(), 'Rate, restaurant terms and PLUS side by side.');
            $this->assertSame(3, $rows[1]->getColumns('xl'));
            $page->assertSee(__('admin.stores.section_info'))->assertSee(__('admin.stores.section_plus'))->assertSee(__('admin.pricing.syp_unit.new').' / 1 USD');
        }
        Livewire::test(CreateStore::class)->assertOk();
    }

    public function test_validation_and_saving_are_unchanged(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        $store = $this->store();
        $category = StoreCategory::query()->first() ?? StoreCategory::query()->create(['slug' => 'layout', 'name' => ['ar' => 'ت', 'en' => 'C'], 'is_active' => true]);
        Livewire::test(EditStore::class, ['record' => $store->id])
            ->fillForm(['categories' => [$category->id], 'restaurant_discount_percent' => 5, 'plus_discount_percent' => 10])->call('save')
            ->assertHasFormErrors(['plus_discount_percent']);
        Livewire::test(EditStore::class, ['record' => $store->id])
            ->fillForm(['categories' => [$category->id], 'restaurant_discount_percent' => 12, 'usd_to_syp_rate' => '131.5', 'sort_order' => 4])->call('save')
            ->assertHasNoFormErrors();
        $store->refresh();
        $this->assertSame([12.0, 13150.0, 4], [(float) $store->restaurant_discount_percent, (float) $store->usd_to_syp_rate, (int) $store->sort_order]);
    }
}
