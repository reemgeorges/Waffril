<?php

namespace App\Filament\Resources\ProductAddons\RelationManagers;

use App\Filament\Concerns\TranslatedRelationLabels;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Columns;
use App\Filament\Support\RowActions;
use App\Models\ProductOption;
use App\Services\Catalog\ProductAddonService;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Where the add-on is used: each product, in how many branches it is priced, and its removal from that product. */
class ProductsUsingAddonRelationManager extends RelationManager
{
    use TranslatedRelationLabels;

    protected static string $relationLabelKey = 'product';

    protected static string $relationship = 'options';

    public static function getTitle($ownerRecord, string $pageClass): string
    {
        return __('admin.addons.used_in');
    }

    public static function getBadge($ownerRecord, string $pageClass): ?string
    {
        return (string) $ownerRecord->options()->count();
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $manage = fn (ProductOption $record) => $record->product !== null && ProductResource::can('update', $record->product);

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['product', 'group'])->withCount('branchOptions'))
            ->columns([
                TextColumn::make('product.name')->label(__('admin.fields.product'))->weight(FontWeight::SemiBold)
                    ->description(fn (ProductOption $record) => $record->group?->name),
                TextColumn::make('branch_options_count')->label(__('admin.addons.priced_branches'))->badge()
                    ->formatStateUsing(fn ($state) => trans_choice('admin.table.branches_count', (int) $state, ['count' => (int) $state])),
                Columns::status(),
            ])
            ->recordActions([
                RowActions::primary(Action::make('prices')->label(__('admin.products.branch_option_prices'))->icon('heroicon-m-currency-dollar')
                    ->url(fn (ProductOption $record) => ProductResource::getUrl('edit', ['record' => $record->product_id]).'?relation=branch-option-prices')
                    ->visible($manage)),
                RowActions::more([
                    Action::make('remove')->label(__('admin.addons.remove_from_product'))->icon('heroicon-m-x-circle')->color('danger')
                        ->requiresConfirmation()->modalDescription(__('admin.addons.remove_from_product_help'))->visible($manage)
                        ->action(fn (ProductOption $record) => BusinessAction::run(fn ($admin) => app(ProductAddonService::class)->detach($record, $admin))),
                ]),
            ])
            ->emptyStateHeading(__('admin.addons.not_used'))->emptyStateDescription(null);
    }
}
