<?php

namespace App\Filament\Resources\StorePackages;

use App\Filament\Resources\StorePackages\Pages\CreateStorePackage;
use App\Filament\Resources\StorePackages\Pages\EditStorePackage;
use App\Filament\Resources\StorePackages\Pages\ListStorePackages;
use App\Filament\Resources\Stores\StoreResource;
use App\Filament\Support\AdminResource;
use App\Filament\Support\Columns;
use App\Filament\Support\Fields;
use App\Filament\Support\OptimizedImageUpload;
use App\Filament\Support\OriginalPriceFields;
use App\Filament\Support\RowActions;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\Store;
use App\Models\StorePackage;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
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
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * WAFFRLI (2026-12-23) — store packages (bundles): name and description in
 * both languages, picture (WebP pipeline), price in USD (× the store's own
 * rate) or SYP, the store's products with quantities (some free) and a fixed
 * option configuration, and per-branch availability with an optional stock.
 * Rules are enforced by StorePackageService (same store, no nesting, option
 * rules); delete = soft delete.
 */
class StorePackageResource extends AdminResource
{
    protected static ?string $model = StorePackage::class;

    protected static string $labelKey = 'store_package';

    protected static string|\UnitEnum|null $navigationGroup = 'catalog';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-gift';

    protected static ?int $navigationSort = 15;

    protected static ?string $navParent = StoreResource::class;

    public static function form(Schema $schema): Schema
    {
        $storeOf = fn (Get $get) => Store::query()->find($get('store_id'));

        return $schema->components([
            Section::make(__('admin.packages.section_general'))->icon('heroicon-o-gift')->columns(2)->columnSpanFull()->schema([
                Select::make('store_id')->label(__('admin.fields.store'))->required()->searchable()->live()
                    ->options(fn () => Store::query()->orderBy('id')->get()->mapWithKeys(fn ($s) => [$s->id => $s->name]))
                    ->disabled(fn (?StorePackage $record) => $record !== null)->dehydrated(),
                Toggle::make('is_active')->label(__('admin.fields.is_active'))->default(true)->inline(false),
                Fields::translatable('name')->columnSpanFull(),
                Fields::translatable('description', required: false, multiline: true, max: 1000)->columnSpanFull(),
                OptimizedImageUpload::apply(FileUpload::make('image'), 'package')->label(__('admin.fields.image'))->image()->imageEditor(false)
                    ->disk('public')->directory('packages')->maxSize(4096)->columnSpanFull(),
                TextInput::make('sort_order')->label(__('admin.fields.sort_order'))->integer()->minValue(0)->default(0),
            ]),
            Section::make(__('admin.packages.section_price'))->icon('heroicon-o-banknotes')->columns(3)->columnSpanFull()
                ->description(__('admin.packages.price_help'))->schema([
                    OriginalPriceFields::currency('price_currency')->required()->placeholder(null),
                    OriginalPriceFields::amount('price_amount', 'price_currency'),
                    OriginalPriceFields::preview('price_currency', 'price_amount', fn () => null)
                        ->state(fn (Get $get) => OriginalPriceFields::describe($get('price_currency'), $get('price_currency') === 'SYP'
                            ? (string) (\App\Support\Money\Denomination::toStored((string) $get('price_amount'), OriginalPriceFields::syp()) ?? $get('price_amount'))
                            : $get('price_amount'), $storeOf($get)) ?? '—'),
                ]),
            Section::make(__('admin.packages.section_contents'))->icon('heroicon-o-squares-plus')->columnSpanFull()
                ->description(__('admin.packages.contents_help'))->schema([
                    Repeater::make('items')->relationship()->hiddenLabel()->orderColumn('sort_order')->minItems(1)->defaultItems(1)
                        ->addActionLabel(__('admin.packages.add_product'))->columns(4)
                        ->schema([
                            Select::make('product_id')->label(__('admin.fields.product'))->required()->searchable()->live()->columnSpan(2)
                                ->options(fn (Get $get) => Product::query()->where('store_id', $get('../../store_id'))->orderBy('id')->get()->mapWithKeys(fn ($p) => [$p->id => $p->name])),
                            TextInput::make('quantity')->label(__('admin.fields.quantity'))->integer()->minValue(1)->maxValue(99)->default(1)->required(),
                            Toggle::make('is_free')->label(__('admin.packages.is_free'))->inline(false),
                            Repeater::make('options')->label(__('admin.packages.options'))->columnSpanFull()->defaultItems(0)->columns(2)
                                ->addActionLabel(__('admin.packages.add_option'))
                                ->schema([
                                    Select::make('id')->label(__('admin.fields.option'))->required()
                                        ->options(fn (Get $get) => ProductOption::query()->with('group')->where('product_id', $get('../../product_id'))->get()
                                            ->mapWithKeys(fn ($o) => [$o->id => ($o->group?->name ? $o->group->name.': ' : '').$o->name])),
                                    TextInput::make('quantity')->label(__('admin.fields.quantity'))->integer()->minValue(1)->maxValue(20)->default(1)->required(),
                                ]),
                        ]),
                ]),
            Section::make(__('admin.packages.section_branches'))->icon('heroicon-o-building-storefront')->columnSpanFull()
                ->description(__('admin.packages.branches_help'))->schema([
                    Repeater::make('branches')->relationship()->hiddenLabel()->defaultItems(0)->columns(3)
                        ->addActionLabel(__('admin.packages.add_branch'))
                        ->schema([
                            Select::make('branch_id')->label(__('admin.fields.branch'))->required()->distinct()
                                ->options(fn (Get $get) => Branch::query()->where('store_id', $get('../../store_id'))->get()->mapWithKeys(fn ($b) => [$b->id => $b->name])),
                            Toggle::make('is_available')->label(__('admin.fields.is_available'))->default(true)->inline(false),
                            TextInput::make('stock_quantity')->label(__('admin.packages.stock'))->integer()->minValue(0)
                                ->helperText(__('admin.packages.stock_help')),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['store', 'items', 'branches']))
            ->columns([
                TextColumn::make('name')->label(__('admin.fields.name'))->weight(FontWeight::SemiBold)
                    ->description(fn (StorePackage $record) => $record->store?->name)
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('name', 'like', "%{$search}%")),
                TextColumn::make('price_amount')->label(__('admin.fields.price'))
                    ->formatStateUsing(fn (StorePackage $record) => OriginalPriceFields::describe($record->price_currency, $record->price_amount, $record->store) ?? '—'),
                TextColumn::make('items_count')->label(__('admin.packages.contents_count'))->state(fn (StorePackage $record) => $record->items->sum('quantity')),
                TextColumn::make('branches_count')->label(__('admin.packages.branches_count'))->state(fn (StorePackage $record) => $record->branches->where('is_available', true)->count()),
                Columns::status('is_active', __('admin.table.active'), __('admin.table.inactive'))->label(__('admin.fields.status')),
            ])
            ->filters([
                SelectFilter::make('store_id')->label(__('admin.fields.store'))->relationship('store', 'name')->searchable()->preload(),
                TrashedFilter::make(),
            ])
            ->recordActions([
                RowActions::primary(EditAction::make()),
                RowActions::more([DeleteAction::make(), RestoreAction::make()]),
            ])
            ->defaultSort('sort_order');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStorePackages::route('/'),
            'create' => CreateStorePackage::route('/create'),
            'edit' => EditStorePackage::route('/{record}/edit'),
        ];
    }
}
