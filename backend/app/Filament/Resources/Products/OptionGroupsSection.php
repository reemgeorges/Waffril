<?php

namespace App\Filament\Resources\Products;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\ProductAddons\ProductAddonResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\OriginalPriceFields;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\Store;
use App\Services\Catalog\ProductAddonService;
use App\Services\Catalog\ProductOptionService;
use App\Support\Catalog\CatalogPrice;
use App\Support\Money\Denomination;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 2027-01-06 — "الإضافات والخيارات" inside the product form, on the create
 * page, the edit page and in Store → Products: optional add-ons from the
 * store's library, sizes and choices. Everything is written by
 * ProductOptionService when the product is saved; prices per branch have
 * their own dialog on each saved group.
 */
final class OptionGroupsSection
{
    public static function make(): Section
    {
        return Section::make(__('admin.option_groups.section'))->icon('heroicon-o-puzzle-piece')->description(__('admin.option_groups.help'))
            ->columnSpanFull()->compact()->headerActions([self::copyAction()])
            ->schema([self::groups(), self::seen()]);
    }

    /** The store whose add-ons and groups are offered: chosen in the form, the product's, or the page's. */
    private static function storeId(?Product $product, mixed $livewire, mixed $chosen): ?int
    {
        return match (true) {
            $livewire instanceof RelationManager && $livewire->getOwnerRecord() instanceof Store => (int) $livewire->getOwnerRecord()->getKey(),
            $product !== null => (int) $product->store_id,
            default => ((int) $chosen) ?: null,
        };
    }

    /** What a group starts with: optional add-ons, ready to be picked. An empty one is not saved. */
    public static function blank(string $kind = ProductOptionGroup::KIND_ADDON): array
    {
        return [
            'id' => null, 'kind' => $kind, 'is_active' => true, 'min_select' => 0, 'max_select' => 1, 'addons' => [], 'options' => [],
            'name' => ['ar' => __('admin.addons.group_name', [], 'ar'), 'en' => __('admin.addons.group_name', [], 'en')],
        ];
    }

    private static function groups(): Repeater
    {
        return Repeater::make('option_groups')->hiddenLabel()->dehydrated(false)
            ->default([self::blank()])->addActionLabel(__('admin.option_groups.add'))
            ->collapsible()->itemLabel(fn (array $state) => self::title($state))
            ->extraItemActions([self::pricesAction()])
            ->deleteAction(fn (Action $action) => $action->requiresConfirmation()->modalDescription(__('admin.option_groups.delete_help')))
            ->loadStateFromRelationshipsUsing(function (Repeater $component, Product $record): void {
                $component->state(app(ProductOptionService::class)->rows($record) ?: [(string) Str::uuid() => self::blank()]);
            })
            ->saveRelationshipsUsing(function (Repeater $component, Product $record, Get $get): void {
                try {
                    app(ProductOptionService::class)->save($record, (array) $component->getRawState(), (array) $get('option_groups_seen'), BusinessAction::admin());
                } catch (BusinessRuleException $e) {
                    throw ValidationException::withMessages([$component->getStatePath() => $e->getMessage()]);
                }
            })
            ->schema([
                Hidden::make('id'),
                Grid::make(['default' => 1, 'sm' => 2, 'xl' => 4])->schema([
                    Select::make('kind')->label(__('admin.fields.kind'))->required()->live()->selectablePlaceholder(false)->default(ProductOptionGroup::KIND_ADDON)
                        ->options([
                            ProductOptionGroup::KIND_ADDON => __('admin.option_groups.kinds.addon'),
                            ProductOptionGroup::KIND_SIZE => __('admin.option_groups.kinds.size'),
                            ProductOptionGroup::KIND_CHOICE => __('admin.option_groups.kinds.choice'),
                        ])
                        ->afterStateUpdated(self::suggestName(...)),
                    self::name('ar')->default(fn () => __('admin.addons.group_name', [], 'ar')),
                    self::name('en')->default(fn () => __('admin.addons.group_name', [], 'en')),
                    Toggle::make('is_active')->label(__('admin.fields.is_active'))->default(true)->inline(false),
                ]),
                self::addons()->visible(fn (Get $get) => $get('kind') === ProductOptionGroup::KIND_ADDON),
                Grid::make(['default' => 2, 'xl' => 4])->visible(fn (Get $get) => $get('kind') === ProductOptionGroup::KIND_CHOICE)->schema([
                    TextInput::make('min_select')->label(__('admin.fields.min_select'))->integer()->minValue(0)->maxValue(50)->required()->default(0),
                    TextInput::make('max_select')->label(__('admin.fields.max_select'))->integer()->minValue(1)->maxValue(50)->required()->default(1)->gte('min_select'),
                ]),
                self::options(),
            ]);
    }

    /** A group whose name nobody typed yet follows its kind. */
    private static function suggestName(?string $state, ?string $old, Get $get, Set $set): void
    {
        $names = fn (?string $kind, string $locale) => $kind === ProductOptionGroup::KIND_ADDON ? __('admin.addons.group_name', [], $locale)
            : ($kind === ProductOptionGroup::KIND_SIZE ? __('admin.option_groups.size_name', [], $locale) : '');
        foreach (['ar', 'en'] as $locale) {
            if (blank($get("name.{$locale}")) || $get("name.{$locale}") === $names($old, $locale)) {
                $set("name.{$locale}", $names($state, $locale));
            }
        }
        if ($state !== ProductOptionGroup::KIND_ADDON && blank($get('options'))) {
            $set('options', [(string) Str::uuid() => ['id' => null, 'addon_id' => null, 'name' => ['ar' => null, 'en' => null], 'max_quantity' => 1, 'is_active' => true]]);
        }
    }

    private static function title(array $state): string
    {
        $name = $state['name'][app()->getLocale()] ?? null ?: __('admin.option_groups.new');
        $count = count((array) ($state['addons'] ?? [])) + count((array) ($state['options'] ?? []));

        return $name.' · '.__('admin.option_groups.kinds.'.($state['kind'] ?? ProductOptionGroup::KIND_ADDON)).($count > 0 ? " ({$count})" : '');
    }

    private static function name(string $locale): TextInput
    {
        return TextInput::make("name.{$locale}")->label(__('admin.fields.name').' ('.__("admin.languages.{$locale}").')')->required()->maxLength(150)
            ->extraInputAttributes(['dir' => $locale === 'ar' ? 'rtl' : 'ltr', 'lang' => $locale]);
    }

    /**
     * The store's reusable add-ons. A missing one is created in a dialog,
     * kept in the library and chosen at once.
     */
    private static function addons(): Select
    {
        $storeId = fn (Get $get, $livewire, ?Product $record) => self::storeId($record, $livewire, $get('../../store_id'));

        return Select::make('addons')->label(__('admin.addons.field'))->helperText(__('admin.addons.field_help'))
            ->multiple()->searchable()->preload()->default([])
            ->disableOptionsWhenSelectedInSiblingRepeaterItems()
            ->placeholder(fn (Get $get, $livewire, ?Product $record) => $storeId($get, $livewire, $record) === null ? __('admin.addons.choose_store_first') : __('admin.addons.search'))
            // Active add-ons, and the ones this product already uses whatever their state.
            ->options(fn (Get $get, $livewire, ?Product $record) => ProductAddon::query()->where('store_id', $storeId($get, $livewire, $record) ?? 0)
                ->where(fn (Builder $query) => $query->where('is_active', true)
                    ->when($record, fn (Builder $q) => $q->orWhereIn('id', app(ProductAddonService::class)->selected($record))))
                ->orderBy('id')->get()->mapWithKeys(fn (ProductAddon $addon) => [$addon->id => ProductAddonResource::label($addon)])->all())
            ->when(ProductAddonResource::canCreate(), fn (Select $select) => $select
                ->createOptionForm(fn (Get $get, $livewire, ?Product $record) => ProductAddonResource::fields(
                    fn () => Store::query()->find($storeId($get, $livewire, $record))))
                ->createOptionModalHeading(__('admin.addons.create'))
                ->createOptionAction(fn (Action $action) => $action->visible(fn (Get $get, $livewire, ?Product $record) => $storeId($get, $livewire, $record) !== null))
                ->createOptionUsing(fn (array $data, Get $get, $livewire, ?Product $record) => app(ProductAddonService::class)
                    ->create((int) $storeId($get, $livewire, $record), $data, BusinessAction::admin())->getKey()));
    }

    /** Sizes and choices of this product; in an add-on group only add-ons typed before there was a library. */
    private static function options(): Repeater
    {
        $addon = fn (Get $get) => $get('kind') === ProductOptionGroup::KIND_ADDON;

        return Repeater::make('options')->hiddenLabel()->compact()->default([])->defaultItems(0)
            ->label(fn (Get $get) => $addon($get) ? __('admin.option_groups.own_addons') : __('admin.products.options'))
            ->hiddenLabel(fn (Get $get) => ! $addon($get))
            ->visible(fn (Get $get) => ! $addon($get) || filled($get('options')))
            ->addable(fn (Get $get) => ! $addon($get))->minItems(fn (Get $get) => $addon($get) ? 0 : 1)
            ->addActionLabel(__('admin.option_groups.add_option'))
            ->table([
                TableColumn::make(__('admin.fields.name').' ('.__('admin.languages.ar').')')->markAsRequired(),
                TableColumn::make(__('admin.fields.name').' ('.__('admin.languages.en').')')->markAsRequired(),
                TableColumn::make(__('admin.fields.is_active'))->width('6rem'),
            ])
            ->extraItemActions([self::saveToLibraryAction()])
            ->schema([
                Hidden::make('id'), Hidden::make('addon_id'), Hidden::make('max_quantity')->default(1),
                self::name('ar')->disabled(fn (Get $get) => filled($get('addon_id'))),
                self::name('en')->disabled(fn (Get $get) => filled($get('addon_id'))),
                Toggle::make('is_active')->label(__('admin.fields.is_active'))->default(true)->inline(false),
            ]);
    }

    /** The groups and options the form was opened with; see ProductOptionService::save(). */
    private static function seen(): Hidden
    {
        return Hidden::make('option_groups_seen')->dehydrated(false)
            ->loadStateFromRelationshipsUsing(fn (Hidden $component, Product $record) => $component->state(app(ProductOptionService::class)->seen($record)));
    }

    /** An add-on typed for this product joins the store's library; the option itself stays as it is. */
    private static function saveToLibraryAction(): Action
    {
        $option = fn (array $arguments, Repeater $component) => ProductOption::query()->find($component->getRawItemState($arguments['item'])['id'] ?? 0);

        return Action::make('saveToLibrary')->label(__('admin.addons.save_to_library'))->icon('heroicon-m-puzzle-piece')->color('info')->iconButton()
            ->tooltip(__('admin.addons.save_to_library'))->modalDescription(__('admin.addons.save_to_library_help'))->modalWidth(Width::Large)
            ->schema(fn (?Product $record) => [
                OriginalPriceFields::currency('price_currency', 'price_amount')->required()->placeholder(null)->default(CatalogPrice::SYP),
                OriginalPriceFields::amount('price_amount', 'price_currency')->label(__('admin.addons.default_price')),
                OriginalPriceFields::preview('price_currency', 'price_amount', fn () => $record?->store),
            ])
            ->visible(function (array $arguments, Repeater $component) use ($option): bool {
                $found = isset($arguments['item']) ? $option($arguments, $component) : null;

                return $found !== null && $found->addon_id === null && (bool) $found->group?->isAddon() && ProductAddonResource::canCreate();
            })
            ->action(function (array $arguments, array $data, Repeater $component, $livewire) use ($option): void {
                $found = $option($arguments, $component);
                $addon = BusinessAction::run(fn ($admin) => app(ProductAddonService::class)->adopt($found, $data['price_currency'], $data['price_amount'], $admin));
                if ($addon === null) {
                    return;
                }
                // The row moves from the product's own add-ons to the chosen library add-ons.
                $path = Str::beforeLast($component->getStatePath(), '.');
                data_set($livewire, $path.'.options', array_diff_key((array) data_get($livewire, $path.'.options'), [$arguments['item'] => true]));
                data_set($livewire, $path.'.addons', [...(array) data_get($livewire, $path.'.addons'), $addon->id]);
            });
    }

    /** A group of another product of the store, with new options of its own. */
    private static function copyAction(): Action
    {
        $storeId = fn (Get $get, $livewire, ?Product $record) => self::storeId($record, $livewire, $get('store_id'));

        return Action::make('copyGroup')->label(__('admin.option_groups.copy'))->icon('heroicon-m-document-duplicate')->color('gray')->size('sm')
            ->modalDescription(__('admin.option_groups.copy_help'))->modalWidth(Width::Large)
            ->visible(fn (Get $get, $livewire, ?Product $record) => $storeId($get, $livewire, $record) !== null)
            ->schema(fn (Get $get, $livewire, ?Product $record) => [
                Select::make('group')->label(__('admin.fields.option_group'))->required()->searchable()->options(self::reusable((int) $storeId($get, $livewire, $record), $record)),
            ])
            ->action(function (array $data, Get $get, Set $set, $livewire, ?Product $record) use ($storeId): void {
                try {
                    $row = app(ProductOptionService::class)->copyRow((int) $storeId($get, $livewire, $record), (int) $data['group']);
                } catch (BusinessRuleException $e) {
                    BusinessAction::run(fn () => throw $e);

                    return;
                }
                $rows = (array) $get('option_groups');
                // An add-on stands once in a product; the untouched first group makes room.
                $row['addons'] = array_values(array_diff($row['addons'], ...array_values(array_map(fn ($r) => array_map('intval', (array) ($r['addons'] ?? [])), $rows))));
                $rows = array_filter($rows, fn ($r) => filled($r['id'] ?? null) || filled($r['addons'] ?? null) || filled($r['options'] ?? null));
                $row['options'] = collect($row['options'])->mapWithKeys(fn ($option) => [(string) Str::uuid() => $option])->all();
                $set('option_groups', $rows + [(string) Str::uuid() => $row]);
            });
    }

    /** Groups of the store's other products, each different one once. @return array<int, string> */
    public static function reusable(int $storeId, ?Product $product): array
    {
        return ProductOptionGroup::query()->where('is_active', true)->with(['options', 'product'])->orderByDesc('id')
            ->whereHas('product', fn (Builder $q) => $q->where('store_id', $storeId)->when($product, fn ($p) => $p->whereKeyNot($product->id)))->limit(500)->get()
            ->filter(fn (ProductOptionGroup $group) => $group->options->isNotEmpty())
            ->unique(fn (ProductOptionGroup $group) => json_encode([$group->kind, $group->name, $group->options->map->name->all(), $group->minimumChoices(), $group->maximumChoices()]))
            ->mapWithKeys(fn (ProductOptionGroup $group) => [$group->id => $group->name.': '.Str::limit($group->options->map->name->implode(app()->getLocale() === 'ar' ? '، ' : ', '), 80).' — '.$group->product?->name])
            ->all();
    }

    /** Price and availability of one saved group's options in every branch that sells the product. */
    private static function pricesAction(): Action
    {
        $groupId = fn (array $arguments, Repeater $component): int => (int) ($component->getRawItemState($arguments['item'])['id'] ?? 0);

        return Action::make('prices')->label(__('admin.products.branch_option_prices'))->tooltip(__('admin.products.branch_option_prices'))
            ->icon('heroicon-m-currency-dollar')->color('primary')->modalWidth(Width::FourExtraLarge)
            ->modalHeading(__('admin.products.branch_option_prices'))->modalDescription(__('admin.option_groups.prices_help'))->modalSubmitActionLabel(__('admin.actions.save'))
            ->visible(fn (array $arguments, Repeater $component, ?Product $record) => $record !== null && isset($arguments['item'])
                && $groupId($arguments, $component) > 0 && $record->branchProducts()->exists())
            ->fillForm(fn (array $arguments, Repeater $component, Product $record) => ['lines' => array_map(fn (array $line) => [
                'branch_product_id' => $line['row']->id, 'product_option_id' => $line['option']->id,
                'branch' => (string) $line['row']->branch?->name, 'option' => (string) $line['option']->name,
                'currency' => $line['price'] === null ? CatalogPrice::SYP : $line['price']->price_delta_currency,
                'amount' => $line['price'] === null ? null : self::shownAmount($line['price']->price_delta_currency, $line['price']->price_delta_amount),
                'is_available' => $line['price'] === null || $line['price']->is_available,
            ], app(ProductOptionService::class)->prices($record, $groupId($arguments, $component)))])
            ->schema([
                Repeater::make('lines')->hiddenLabel()->compact()->addable(false)->deletable(false)->reorderable(false)
                    ->table([
                        TableColumn::make(__('admin.fields.branch')), TableColumn::make(__('admin.fields.option')),
                        TableColumn::make(__('admin.pricing.original_currency'))->width('9rem'), TableColumn::make(__('admin.fields.price_delta'))->width('11rem'),
                        TableColumn::make(__('admin.fields.is_available'))->width('6rem'),
                    ])
                    ->schema([
                        Hidden::make('branch_product_id'), Hidden::make('product_option_id'),
                        TextInput::make('branch')->disabled()->dehydrated(false), TextInput::make('option')->disabled()->dehydrated(false),
                        OriginalPriceFields::currency('currency', 'amount')->helperText(null),
                        OriginalPriceFields::amount('amount', 'currency')->required(false),
                        Toggle::make('is_available'),
                    ]),
            ])
            ->action(fn (array $data, Product $record) => BusinessAction::run(function ($admin) use ($data, $record) {
                app(ProductOptionService::class)->savePrices($record, $data['lines'] ?? [], $admin);

                return true;
            }));
    }

    /** As it is typed: new SYP for a SYP price, the dollars otherwise. */
    private static function shownAmount(?string $currency, mixed $amount): ?string
    {
        return match (true) {
            $currency === null || $amount === null => null,
            $currency === CatalogPrice::SYP => Denomination::presentString((string) $amount, OriginalPriceFields::syp()),
            default => rtrim(rtrim((string) $amount, '0'), '.'),
        };
    }
}
