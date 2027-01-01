<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Filament\Concerns\TranslatedRelationLabels;
use App\Filament\Resources\ProductAddons\ProductAddonResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Columns;
use App\Filament\Support\Fields;
use App\Filament\Support\OriginalPriceFields;
use App\Filament\Support\RowActions;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Services\Catalog\ProductAddonService;
use App\Support\Catalog\CatalogPrice;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Options (sizes, choices, extras) inside this product's groups. Prices
 * are set per branch (Branch option prices tab).
 */
class OptionsRelationManager extends RelationManager
{
    use TranslatedRelationLabels;

    protected static string $relationLabelKey = 'option';

    protected static string $relationship = 'options';

    public static function getTitle($ownerRecord, string $pageClass): string
    {
        return __('admin.products.options');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('option_group_id')->label(__('admin.fields.option_group'))->required()
                ->options(fn () => ProductOptionGroup::where('product_id', $this->getOwnerRecord()->id)->get()->mapWithKeys(fn ($g) => [$g->id => $g->name])),
            // The name of a library add-on is changed in the library, for every product that uses it.
            Fields::translatable('name')->disabled(fn (?ProductOption $record) => $record?->addon_id !== null),
            TextEntry::make('library_note')->hiddenLabel()->state(__('admin.addons.name_from_library'))
                ->visible(fn (?ProductOption $record) => $record?->addon_id !== null),
            Grid::make(2)->schema([
                TextInput::make('max_quantity')->label(__('admin.fields.max_quantity'))->integer()->minValue(1)->maxValue(ProductOption::MAX_QUANTITY)->default(1)->required(),
                TextInput::make('sort_order')->label(__('admin.fields.sort_order'))->integer()->minValue(0)->default(0),
            ]),
            Toggle::make('is_active')->label(__('admin.fields.is_active'))->default(true),
        ]);
    }

    /**
     * Product → Options (table UX overhaul 2026-11-12): option and its
     * group, quantity limit, status; filter by group.
     */
    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withoutGlobalScopes([SoftDeletingScope::class])->with('group'))
            ->columns([
                TextColumn::make('name')->label(__('admin.fields.name'))->weight(FontWeight::SemiBold)->searchable()
                    ->description(fn ($record) => $record->group?->name),
                TextColumn::make('addon_id')->label(__('admin.addons.source'))->badge()->color('info')->icon('heroicon-m-puzzle-piece')
                    ->formatStateUsing(fn () => __('admin.addons.from_library'))->placeholder('—'),
                TextColumn::make('max_quantity')->label(__('admin.fields.max_quantity'))
                    ->formatStateUsing(fn ($state) => $state ? __('admin.table.max_qty', ['n' => (int) $state]) : null),
                Columns::status(),
            ])
            ->searchPlaceholder(__('admin.table.search_option'))
            ->filters([
                SelectFilter::make('group')->label(__('admin.fields.option_group'))
                    ->relationship('group', 'id', fn (Builder $query) => $query->where('product_id', $this->getOwnerRecord()->getKey()))
                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->name),
                TrashedFilter::make(),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([
                RowActions::primary(EditAction::make()->label(__('admin.table.edit'))->mutateRecordDataUsing(Fields::withTranslations())),
                RowActions::more([$this->saveToLibraryAction(), DeleteAction::make(), RestoreAction::make()]),
            ]);
    }

    /** 2027-01-05 — an add-on typed for this product joins the store's library; the option itself stays as it is. */
    private function saveToLibraryAction(): Action
    {
        return Action::make('saveToLibrary')->label(__('admin.addons.save_to_library'))->icon('heroicon-m-puzzle-piece')
            ->modalDescription(__('admin.addons.save_to_library_help'))
            ->schema([
                OriginalPriceFields::currency('price_currency', 'price_amount')->required()->placeholder(null)->default(CatalogPrice::SYP),
                OriginalPriceFields::amount('price_amount', 'price_currency')->label(__('admin.addons.default_price')),
                OriginalPriceFields::preview('price_currency', 'price_amount', fn () => $this->getOwnerRecord()->store),
            ])
            ->visible(fn (ProductOption $record) => $record->addon_id === null && ! $record->trashed()
                && $record->group?->kind === ProductOptionGroup::KIND_ADDON && ProductAddonResource::canCreate())
            ->action(fn (ProductOption $record, array $data) => BusinessAction::run(
                fn ($admin) => app(ProductAddonService::class)->adopt($record, $data['price_currency'], $data['price_amount'], $admin)));
    }
}
