<?php

namespace App\Filament\Resources\ProductAddons;

use App\Filament\Resources\ProductAddons\Pages\CreateProductAddon;
use App\Filament\Resources\ProductAddons\Pages\EditProductAddon;
use App\Filament\Resources\ProductAddons\Pages\ListProductAddons;
use App\Filament\Resources\ProductAddons\RelationManagers\ProductsUsingAddonRelationManager;
use App\Filament\Resources\Stores\StoreResource;
use App\Filament\Support\AdminResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Columns;
use App\Filament\Support\Fields;
use App\Filament\Support\OriginalPriceFields;
use App\Filament\Support\RowActions;
use App\Models\ProductAddon;
use App\Models\ProductOption;
use App\Models\Store;
use App\Services\Catalog\ProductAddonService;
use App\Support\Catalog\CatalogPrice;
use App\Support\Database\JsonSearch;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI (2027-01-05) — "إضافات المنتجات": each store's reusable add-ons.
 * Every write goes through ProductAddonService, which also explains what a
 * change does to the products that use the add-on.
 */
class ProductAddonResource extends AdminResource
{
    protected static ?string $model = ProductAddon::class;

    protected static string $labelKey = 'product_addon';

    protected static string|\UnitEnum|null $navigationGroup = 'catalog';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static ?int $navigationSort = 16;

    protected static ?string $navParent = StoreResource::class;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columnSpanFull()->schema([
                Select::make('store_id')->label(__('admin.fields.store'))->required()->searchable()->live()
                    ->options(fn () => Store::query()->orderBy('id')->get()->mapWithKeys(fn (Store $s) => [$s->id => $s->name]))
                    ->helperText(__('admin.addons.store_help'))
                    ->disabled(fn (?ProductAddon $record) => $record !== null)->dehydrated(fn (?ProductAddon $record) => $record === null),
                ...static::fields(fn (Get $get, ?ProductAddon $record = null) => $record?->store ?? Store::query()->find($get('store_id'))),
            ]),
        ]);
    }

    /** The add-on itself; the product form opens the same fields in a dialog. @param \Closure(Get): ?Store $store */
    public static function fields(\Closure $store): array
    {
        return [
            Fields::translatable('name'),
            Grid::make(['default' => 1, 'sm' => 3])->schema([
                OriginalPriceFields::currency('price_currency', 'price_amount')->required()->placeholder(null)->default(CatalogPrice::SYP)
                    ->rule(fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($store, $get): void {
                        if (! CatalogPrice::priceable(strtoupper((string) $value), $store($get))) {
                            $fail(__('admin.pricing.store_rate_required'));
                        }
                    }),
                OriginalPriceFields::amount('price_amount', 'price_currency')->label(__('admin.addons.default_price')),
                TextInput::make('max_quantity')->label(__('admin.fields.max_quantity'))->integer()->minValue(1)->maxValue(ProductOption::MAX_QUANTITY)->default(1)->required(),
            ]),
            OriginalPriceFields::preview('price_currency', 'price_amount', $store)->helperText(__('admin.addons.default_price_help')),
        ];
    }

    /** "جبنة إضافية — 5,000 ل.س": two add-ons with the same name are told apart by their price. */
    public static function label(ProductAddon $addon): string
    {
        return $addon->name.' — '.static::price($addon).($addon->is_active ? '' : ' ('.__('admin.table.inactive').')');
    }

    public static function price(ProductAddon $addon): string
    {
        return OriginalPriceFields::original($addon->price_currency, $addon->price_amount);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('store')->withCount('options'))
            ->columns([
                TextColumn::make('name')->label(__('admin.fields.name'))->weight(FontWeight::SemiBold)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where(fn ($q) => JsonSearch::apply($q, 'name', $search)))
                    ->description(fn (ProductAddon $record) => $record->store?->name),
                TextColumn::make('price_amount')->label(__('admin.addons.default_price'))
                    ->formatStateUsing(fn (ProductAddon $record) => static::price($record))
                    ->tooltip(fn (ProductAddon $record) => OriginalPriceFields::customerPrice($record->price_currency, $record->price_amount, $record->store)),
                TextColumn::make('options_count')->label(__('admin.addons.used_in'))->badge()
                    ->formatStateUsing(fn ($state) => trans_choice('admin.table.products_count', (int) $state, ['count' => (int) $state]))
                    ->color(fn ($state) => (int) $state > 0 ? 'primary' : 'gray')
                    ->url(fn (ProductAddon $record) => static::can('update', $record) ? static::getUrl('edit', ['record' => $record]) : null),
                Columns::status(),
            ])
            ->searchPlaceholder(__('admin.addons.search'))
            ->filters([
                SelectFilter::make('store_id')->label(__('admin.fields.store'))->relationship('store', 'slug')
                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->name)->searchable()->preload(),
                TernaryFilter::make('is_active')->label(__('admin.fields.status'))
                    ->trueLabel(__('admin.table.active'))->falseLabel(__('admin.table.inactive')),
            ])
            ->recordActions([
                RowActions::primary(EditAction::make()),
                RowActions::more([static::switchAction(false), static::switchAction(true), static::deleteAction()]),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateDescription(__('admin.addons.empty'));
    }

    /** Activate / deactivate, with the affected products in the dialog. */
    public static function switchAction(bool $active): Action
    {
        return Action::make($active ? 'activate' : 'deactivate')
            ->label(__($active ? 'admin.table.activate' : 'admin.table.deactivate'))
            ->icon($active ? 'heroicon-m-play-circle' : 'heroicon-m-pause-circle')->color($active ? 'success' : 'warning')
            ->requiresConfirmation()
            ->modalDescription(fn (ProductAddon $record) => static::usageText($record))
            ->schema(fn (ProductAddon $record) => app(ProductAddonService::class)->productNames($record)->isEmpty() ? [] : [
                Toggle::make('in_products')->label(__($active ? 'admin.addons.activate_in_products' : 'admin.addons.deactivate_in_products'))->default(true)
                    ->helperText(__($active ? 'admin.addons.activate_in_products_help' : 'admin.addons.deactivate_in_products_help')),
            ])
            ->visible(fn (ProductAddon $record) => $record->is_active !== $active && static::can('update', $record))
            ->action(fn (ProductAddon $record, array $data) => BusinessAction::run(
                fn ($admin) => app(ProductAddonService::class)->setActive($record, $active, (bool) ($data['in_products'] ?? false), $admin)));
    }

    /** Offered only while no product uses the add-on; the service checks again. */
    public static function deleteAction(): Action
    {
        return Action::make('delete')->label(__('admin.addons.delete'))->icon('heroicon-m-trash')->color('danger')->requiresConfirmation()
            ->modalDescription(fn (ProductAddon $record) => static::usageText($record))
            ->disabled(fn (ProductAddon $record) => $record->options()->exists())
            ->tooltip(fn (ProductAddon $record) => $record->options()->exists() ? __('admin.addons.delete_blocked') : null)
            ->visible(fn (ProductAddon $record) => static::can('delete', $record))
            ->action(function (ProductAddon $record, $livewire): void {
                $done = BusinessAction::run(function ($admin) use ($record) {
                    app(ProductAddonService::class)->delete($record, $admin);

                    return true;
                });
                if ($done && $livewire instanceof EditProductAddon) {
                    $livewire->redirect(static::getUrl('index'));
                }
            });
    }

    public static function usageText(ProductAddon $addon): string
    {
        $names = app(ProductAddonService::class)->productNames($addon);

        return $names->isEmpty() ? __('admin.addons.not_used') : __('admin.addons.used_by', [
            'count' => $names->count(),
            'products' => $names->take(10)->implode(app()->getLocale() === 'ar' ? '، ' : ', ').($names->count() > 10 ? ' …' : ''),
        ]);
    }

    public static function getRelations(): array
    {
        return ['products' => ProductsUsingAddonRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductAddons::route('/'),
            'create' => CreateProductAddon::route('/create'),
            'edit' => EditProductAddon::route('/{record}/edit'),
        ];
    }
}
