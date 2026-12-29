<?php

namespace App\Filament\Resources\StoreSettlements;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\StoreSettlements\Pages\ListStoreSettlements;
use App\Filament\Support\AdminResource;
use App\Filament\Support\DateRangeFilter;
use App\Filament\Support\Fields;
use App\Filament\Support\TableDefaults;
use App\Models\Currency;
use App\Models\StoreSettlementEntry;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Money;
use App\Support\Time\AdminTimezone;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * WAFFRLI (2027-01-02) — restaurant accounts for self-pickup orders: what
 * each handover left between the platform and the restaurant, and when it
 * was settled. Read-only rows; the two actions go through
 * StoreSettlementService. Driver payments to restaurants are not here.
 */
class StoreSettlementResource extends AdminResource
{
    protected static ?string $model = StoreSettlementEntry::class;

    protected static string $labelKey = 'store_settlement';

    protected static ?string $slug = 'store-settlements';

    protected static string|\UnitEnum|null $navigationGroup = 'finance';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?int $navigationSort = 12;

    /** "The platform owes the restaurant SYP 30.00" — the direction in words, never a bare minus. */
    public static function balanceText(mixed $amount, ?Currency $currency): string
    {
        $value = Money::of((string) ($amount ?? '0'));

        return __('admin.store_settlements.'.($value->isZero() ? 'even' : ($value->isPositive() ? 'to_restaurant' : 'from_restaurant')),
            ['amount' => Fields::formatMoney((string) $value->abs(), $currency)]);
    }

    public static function table(Table $table): Table
    {
        $time = fn ($at) => $at !== null ? AdminTimezone::format($at, TableDefaults::dateTimeFormat()) : null;

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['store', 'branch', 'order', 'currency', 'settlement.settledBy', 'createdBy']))
            ->columns([
                TextColumn::make('created_at')->label(__('admin.fields.created_at'))->formatStateUsing(fn ($state) => $time($state))->sortable(),
                TextColumn::make('store.name')->label(__('admin.fields.store'))->weight(FontWeight::SemiBold)
                    ->description(fn (StoreSettlementEntry $record) => $record->branch?->name),
                TextColumn::make('type')->label(__('admin.fields.type'))->badge()
                    ->formatStateUsing(fn (string $state) => __('admin.store_settlements.type_'.$state))
                    ->color(fn (string $state) => $state === StoreSettlementEntry::TYPE_PICKUP_SALE ? 'info' : 'warning')
                    ->description(fn (StoreSettlementEntry $record) => $record->order?->order_number ?? $record->createdBy?->name)
                    ->url(fn (StoreSettlementEntry $record) => $record->order_id !== null && AdminPermissions::currentAllows('orders.view') ? OrderResource::getUrl('view', ['record' => $record->order_id]) : null),
                TextColumn::make('restaurant_payable')->label(__('admin.store_settlements.payable'))->visibleFrom('lg')
                    ->formatStateUsing(fn ($state, StoreSettlementEntry $record) => $record->type === StoreSettlementEntry::TYPE_PICKUP_SALE ? Fields::formatMoney($state, $record->currency) : '—'),
                TextColumn::make('customer_cash')->label(__('admin.store_settlements.cash'))->visibleFrom('lg')
                    ->formatStateUsing(fn ($state, StoreSettlementEntry $record) => $record->type === StoreSettlementEntry::TYPE_PICKUP_SALE ? Fields::formatMoney($state, $record->currency) : '—'),
                TextColumn::make('amount')->label(__('admin.store_settlements.result'))->wrap()
                    ->formatStateUsing(fn ($state, StoreSettlementEntry $record) => self::balanceText($state, $record->currency))
                    ->description(fn (StoreSettlementEntry $record) => $record->note),
                TextColumn::make('state')->label(__('admin.fields.status'))->badge()
                    ->state(fn (StoreSettlementEntry $record) => $record->store_settlement_id === null ? 'open' : 'settled')
                    ->formatStateUsing(fn (string $state) => __('admin.store_settlements.state_'.$state))
                    ->color(fn (string $state) => $state === 'open' ? 'warning' : 'success')
                    ->description(fn (StoreSettlementEntry $record) => $record->settlement !== null
                        ? collect([$time($record->settlement->settled_at), $record->settlement->settledBy?->name, $record->settlement->reference])->filter()->implode(' · ') : null),
            ])
            ->filters([
                SelectFilter::make('store_id')->label(__('admin.fields.store'))->relationship('store', 'slug')
                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->name)->searchable()->preload(),
                DateRangeFilter::make('created_between', 'created_at', __('admin.fields.created_at')),
            ])
            ->emptyStateDescription(__('admin.store_settlements.empty'))
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListStoreSettlements::route('/')];
    }
}
