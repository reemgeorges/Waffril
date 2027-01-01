<?php

namespace App\Filament\Resources\Products;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\ProductAddons\ProductAddonResource;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\Products\RelationManagers\BranchOptionPricesRelationManager;
use App\Filament\Resources\Products\RelationManagers\BranchPricesRelationManager;
use App\Filament\Resources\Products\RelationManagers\OptionGroupsRelationManager;
use App\Filament\Resources\Products\RelationManagers\OptionsRelationManager;
use App\Filament\Support\AdminResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Columns;
use App\Filament\Support\Fields;
use App\Filament\Support\OptimizedImageUpload;
use App\Filament\Support\RowActions;
use App\Filament\Support\TableDefaults;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\Store;
use App\Services\Catalog\ProductAddonService;
use App\Support\Auth\AdminPermissions;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * WAFFRLI (2026-10-31). Store-owned products: one image, several
 * categories, option groups (sizes / choices / add-ons), per-branch prices
 * and availability, per-branch option prices, and pricing and option management.
 * The owning store cannot change after creation.
 */
class ProductResource extends AdminResource
{
    protected static ?string $model = Product::class;

    /**
     * UX overhaul (2026-11-12): not in the sidebar. Managed from its owning
     * workflow (Stores → store → Branches / Products / categories / ratings);
     * the pages and routes stay, protected by the same policy.
     */
    protected static bool $shouldRegisterNavigation = false;

    protected static string $labelKey = 'product';

    protected static string|\UnitEnum|null $navigationGroup = 'catalog';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?int $navigationSort = 30;

    /**
     * UX redesign (2026-11-11): the product (main column) beside its picture
     * and visibility (side column). Product categories are platform-wide (not
     * per store); a missing one can be created here by staff allowed to.
     * Opened from a store ("Add product"), the store is pre-selected.
     * Branch prices and options are managed in the tabs below the form.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])->columnSpanFull()->schema([
                Section::make(__('admin.products.section_info'))->icon('heroicon-o-cube')->columnSpan(['default' => 1, 'lg' => 2])->schema([
                    Select::make('store_id')->label(__('admin.fields.store'))->relationship('store', 'slug')
                        ->getOptionLabelFromRecordUsing(fn ($record) => $record->name)->required()->searchable()->preload()
                        ->default(fn () => request()->integer('store') ?: null)
                                // Inside Store → Branches/Products the store is the owner record.
                        ->hidden(fn ($livewire) => $livewire instanceof RelationManager)
                        ->helperText(__('admin.help.product_store'))
                        // Add-ons belong to the store: another store, another library.
                        ->live()->afterStateUpdated(fn (Set $set) => $set('library_addons', []))
                        ->disabled(fn (?Product $record) => $record !== null)->dehydrated(fn (?Product $record) => $record === null),
                    Fields::translatable('name'),
                    Select::make('categories')->label(__('admin.resources.category.plural'))
                        ->relationship('categories', 'slug')->getOptionLabelFromRecordUsing(fn ($record) => $record->name)
                        ->multiple()->preload()->required()
                        ->helperText(__('admin.help.product_categories'))
                        ->when(CategoryResource::canCreate(), fn (Select $select) => $select
                            ->createOptionForm(CategoryResource::formFields())
                            ->createOptionModalHeading(__('admin.products.new_category'))),
                    Fields::translatable('description', required: false, multiline: true),
                    static::libraryAddons(),
                ]),
                Section::make(__('admin.products.section_display'))->icon('heroicon-o-photo')->columnSpan(['default' => 1, 'lg' => 1])->schema([
                    OptimizedImageUpload::apply(FileUpload::make('image'), 'product')->label(__('admin.fields.image'))->image()->disk('public')->directory('products')->maxSize(3072)
                        ->helperText(__('admin.help.product_image')),
                    Toggle::make('is_active')->label(__('admin.fields.is_active'))->default(true)
                        ->helperText(__('admin.help.product_active')),
                    Toggle::make('is_featured')->label(__('admin.featured.toggle'))->default(false)
                        ->helperText(__('admin.featured.toggle_help'))->live(),
                    TextInput::make('featured_sort_order')->label(__('admin.featured.order_label'))->numeric()->integer()->minValue(0)->maxValue(1000000)
                        ->helperText(__('admin.featured.order_help'))->visible(fn ($get) => (bool) $get('is_featured')),
                ]),
            ]),
        ]);
    }

    /**
     * 2027-01-05 — the store's reusable add-ons used by this product. A
     * missing one is created in a dialog, kept in the library and chosen at
     * once. Saving adds or removes the product's own linked options
     * (ProductAddonService::sync); prices per branch stay in their tab.
     */
    private static function libraryAddons(): Select
    {
        $storeId = fn (Get $get, $livewire, ?Product $record): ?int => match (true) {
            $livewire instanceof RelationManager && $livewire->getOwnerRecord() instanceof Store => (int) $livewire->getOwnerRecord()->getKey(),
            $record !== null => (int) $record->store_id,
            default => ((int) $get('store_id')) ?: null,
        };

        return Select::make('library_addons')->label(__('admin.addons.field'))->helperText(__('admin.addons.field_help'))
            ->multiple()->searchable()->preload()->dehydrated(false)
            ->placeholder(fn (Get $get, $livewire, ?Product $record) => $storeId($get, $livewire, $record) === null ? __('admin.addons.choose_store_first') : null)
            // Active add-ons, and the ones this product already uses whatever their state.
            ->options(fn (Get $get, $livewire, ?Product $record) => ProductAddon::query()->where('store_id', $storeId($get, $livewire, $record) ?? 0)
                ->where(fn (Builder $query) => $query->where('is_active', true)
                    ->when($record, fn (Builder $q) => $q->orWhereIn('id', app(ProductAddonService::class)->selected($record))))
                ->orderBy('id')->get()->mapWithKeys(fn (ProductAddon $addon) => [$addon->id => ProductAddonResource::label($addon)])->all())
            ->afterStateHydrated(fn (Select $component, ?Product $record) => $component->state($record ? app(ProductAddonService::class)->selected($record) : []))
            ->saveRelationshipsUsing(function (Select $component, Product $record, $state): void {
                try {
                    app(ProductAddonService::class)->sync($record, (array) $state, BusinessAction::admin());
                } catch (BusinessRuleException $e) {
                    throw ValidationException::withMessages([$component->getStatePath() => $e->getMessage()]);
                }
            })
            ->when(ProductAddonResource::canCreate(), fn (Select $select) => $select
                ->createOptionForm(fn (Get $get, $livewire, ?Product $record) => ProductAddonResource::fields(
                    fn () => Store::query()->find($storeId($get, $livewire, $record))))
                ->createOptionModalHeading(__('admin.addons.create'))
                ->createOptionAction(fn (Action $action) => $action->visible(fn (Get $get, $livewire, ?Product $record) => $storeId($get, $livewire, $record) !== null))
                ->createOptionUsing(fn (array $data, Get $get, $livewire, ?Product $record) => app(ProductAddonService::class)
                    ->create((int) $storeId($get, $livewire, $record), $data, BusinessAction::admin())->getKey()));
    }

    /**
     * All products (opened from Stores; table UX overhaul 2026-11-12):
     * picture, name with its store and categories, branch pricing
     * and status. "Prices & availability" is the primary action.
     */
    public static function table(Table $table): Table
    {
        $edit = fn (Product $record, ?string $tab = null) => static::getUrl('edit', ['record' => $record]).($tab ? '?relation='.$tab : '');

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['store', 'categories']))
            ->columns([
                Columns::picture('image', fn (Product $record) => $record->name),
                TextColumn::make('name')->label(__('admin.fields.name'))->searchable()->sortable()->weight(FontWeight::SemiBold)
                    ->description(fn (Product $record) => collect([$record->store?->name, $record->categories->map->name->implode(' · ')])->filter()->implode(' — ')),
                TextColumn::make('branch_products_count')->counts('branchProducts')->label(__('admin.stores.sold_in_branches'))->badge()
                    ->formatStateUsing(fn ($state) => (int) $state > 0
                        ? trans_choice('admin.table.branches_count', (int) $state, ['count' => (int) $state])
                        : __('admin.table.not_priced'))
                    ->icon(fn ($state) => (int) $state > 0 ? 'heroicon-m-check-badge' : 'heroicon-m-exclamation-triangle')
                    ->color(fn ($state) => (int) $state > 0 ? 'success' : 'warning')
                    ->url(fn (Product $record) => $edit($record, 'branch-prices'))
                    ->extraAttributes(['class' => 'wf-stat-link'])->width(TableDefaults::COMPACT_WIDTH),
                IconColumn::make('is_featured')->label(__('admin.featured.column'))->boolean()->trueIcon('heroicon-s-star')->falseIcon('heroicon-o-star')
                    ->trueColor('warning')->falseColor('gray')->sortable()->width(TableDefaults::COMPACT_WIDTH),
                TextInputColumn::make('featured_sort_order')->label(__('admin.featured.order'))->type('number')->sortable()
                    ->rules(['nullable', 'integer', 'min:0', 'max:1000000'])
                    ->visible(fn () => static::can('viewAny'))
                    ->disabled(fn (Product $record) => ! static::can('update', $record) || ! $record->is_featured)->width('6rem'),
                Columns::status(),
            ])
            ->searchPlaceholder(__('admin.table.search_product_name'))
            ->filters([
                SelectFilter::make('store_id')->label(__('admin.fields.store'))->relationship('store', 'slug')
                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->name)->searchable()->preload(),
                SelectFilter::make('categories')->label(__('admin.resources.category.plural'))->relationship('categories', 'slug')
                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->name)->multiple()->preload(),
                TernaryFilter::make('priced')->label(__('admin.table.priced_filter'))
                    ->trueLabel(__('admin.table.priced'))->falseLabel(__('admin.table.not_priced'))
                    ->queries(
                        true: fn (Builder $query) => $query->has('branchProducts'),
                        false: fn (Builder $query) => $query->doesntHave('branchProducts'),
                    ),
                TernaryFilter::make('is_featured')->label(__('admin.featured.filter'))
                    ->trueLabel(__('admin.featured.only'))->falseLabel(__('admin.featured.not')),
                TernaryFilter::make('is_active')->label(__('admin.fields.status'))
                    ->trueLabel(__('admin.table.active'))->falseLabel(__('admin.table.inactive')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                RowActions::primary(Action::make('manage')->label(__('admin.table.prices_and_availability'))->icon('heroicon-m-currency-dollar')
                    ->url(fn (Product $record) => $edit($record, 'branch-prices'))
                    ->visible(fn (Product $record) => static::can('update', $record))),
                RowActions::more([
                    EditAction::make()->label(__('admin.table.edit_details')),
                    ...RowActions::activation(static::class),
                    ...RowActions::switch(static::class, 'is_featured',
                        on: ['feature', 'admin.featured.feature', 'admin.featured.feature_confirm', 'heroicon-m-star'],
                        off: ['unfeature', 'admin.featured.unfeature', 'admin.featured.unfeature_confirm', 'heroicon-o-star'],
                        using: fn (Product $record, bool $value) => static::setFeatured(collect([$record]), $value)),
                    DeleteAction::make(), RestoreAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('feature')->label(__('admin.featured.bulk_feature'))->icon('heroicon-m-star')->requiresConfirmation()
                        ->modalDescription(__('admin.featured.bulk_confirm'))->deselectRecordsAfterCompletion()
                        ->authorize(fn () => static::can('viewAny') && static::canEditAny())
                        ->action(fn (Collection $records) => static::setFeatured($records, true)),
                    BulkAction::make('unfeature')->label(__('admin.featured.bulk_unfeature'))->icon('heroicon-o-star')->color('gray')->requiresConfirmation()
                        ->modalDescription(__('admin.featured.bulk_confirm'))->deselectRecordsAfterCompletion()
                        ->authorize(fn () => static::can('viewAny') && static::canEditAny())
                        ->action(fn (Collection $records) => static::setFeatured($records, false)),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    protected static function canEditAny(): bool
    {
        return AdminPermissions::currentAllows('catalog.manage');
    }

    /**
     * Features or unfeatures products (single or bulk). Newly featured
     * products without an order go to the end of the featured list;
     * unfeaturing clears the order. Requires catalog.manage per record.
     *
     * @param  Collection<int, Product>  $records
     */
    public static function setFeatured(Collection $records, bool $featured): void
    {
        $next = (int) Product::query()->where('is_featured', true)->max('featured_sort_order');
        foreach ($records as $product) {
            if (! static::can('update', $product)) {
                continue;
            }
            if ($featured) {
                $product->forceFill(['is_featured' => true, 'featured_sort_order' => $product->featured_sort_order ?? ++$next])->save();
            } else {
                $product->forceFill(['is_featured' => false, 'featured_sort_order' => null])->save();
            }
        }
        Notification::make()->title(__('admin.featured.changed'))->success()->send();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getRelations(): array
    {
        // Pricing first: after adding a product the admin sets its price in
        // each branch (?relation=branch-prices). Keys allow direct links.
        return [
            'branch-prices' => BranchPricesRelationManager::class,
            'option-groups' => OptionGroupsRelationManager::class,
            'options' => OptionsRelationManager::class,
            'branch-option-prices' => BranchOptionPricesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }
}
