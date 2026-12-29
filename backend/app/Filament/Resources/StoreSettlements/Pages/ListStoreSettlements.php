<?php

namespace App\Filament\Resources\StoreSettlements\Pages;

use App\Filament\Concerns\RefreshesOnOperationalEvents;
use App\Filament\Resources\StoreSettlements\StoreSettlementResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Fields;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Store;
use App\Models\StoreSettlementEntry;
use App\Services\Currency\CurrencyPolicy;
use App\Services\Order\StoreSettlementService;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ListStoreSettlements extends ListRecords
{
    use RefreshesOnOperationalEvents;

    protected static string $resource = StoreSettlementResource::class;

    public function getSubheading(): ?string
    {
        return __('admin.store_settlements.help');
    }

    protected function getHeaderActions(): array
    {
        $can = fn () => AdminPermissions::currentAllows('settlements.manage');

        return [
            Action::make('settle')->label(__('admin.store_settlements.settle'))->icon('heroicon-o-check-badge')
                ->visible(fn () => $can() && self::balances()->isNotEmpty())
                ->modalDescription(__('admin.store_settlements.settle_help'))
                ->schema([
                    // The option carries the balance the administrator sees: the service refuses if it changed meanwhile.
                    Select::make('account')->label(__('admin.fields.store'))->required()->searchable()
                        ->options(fn () => self::balances()->mapWithKeys(fn (StoreSettlementEntry $row) => [
                            $row->store_id.':'.$row->currency_id.':'.Money::toStorage(Money::of((string) $row->balance)) => $row->store?->name.' — '.StoreSettlementResource::balanceText($row->balance, $row->currency),
                        ])->all()),
                    TextInput::make('reference')->label(__('admin.store_settlements.reference'))->maxLength(120),
                    Textarea::make('note')->label(__('admin.fields.note'))->maxLength(500),
                    Hidden::make('idempotency_key')->default(fn () => (string) Str::uuid()),
                ])
                ->action(function (array $data): void {
                    [$store, $currency, $balance] = explode(':', $data['account']);
                    BusinessAction::run(fn ($admin) => app(StoreSettlementService::class)->settle(Store::withTrashed()->findOrFail($store), (int) $currency, $balance, $admin, $data['idempotency_key'], $data['reference'] ?? null, $data['note'] ?? null));
                }),
            Action::make('adjust')->label(__('admin.store_settlements.adjust'))->icon('heroicon-o-pencil-square')->color('gray')
                ->visible($can)
                ->modalDescription(__('admin.store_settlements.adjust_help'))
                ->schema(fn () => [
                    Select::make('store_id')->label(__('admin.fields.store'))->required()->searchable()
                        ->options(fn () => Store::query()->get(['id', 'name'])->mapWithKeys(fn (Store $s) => [$s->id => $s->name])->all()),
                    TextInput::make('order_number')->label(__('admin.fields.order_number'))->maxLength(40),
                    ToggleButtons::make('direction')->label(__('admin.store_settlements.direction'))->inline()->required()->options([
                        'to_restaurant' => __('admin.store_settlements.direction_to_restaurant'), 'from_restaurant' => __('admin.store_settlements.direction_from_restaurant'),
                    ]),
                    Fields::recordMoney('amount', self::currency())->required()->gt(0),
                    Textarea::make('note')->label(__('admin.fields.reason'))->required()->minLength(5)->maxLength(500),
                    Hidden::make('idempotency_key')->default(fn () => (string) Str::uuid()),
                ])
                ->action(fn (array $data) => BusinessAction::run(function ($admin) use ($data) {
                    $order = filled($data['order_number'] ?? null)
                        ? Order::query()->where('order_number', trim($data['order_number']))->whereHas('branch', fn (Builder $q) => $q->withTrashed()->where('store_id', $data['store_id']))->first() : null;
                    if (filled($data['order_number'] ?? null) && $order === null) {
                        throw new \LogicException(__('admin.store_settlements.order_not_of_store'));
                    }
                    $amount = Money::of((string) $data['amount']);

                    return app(StoreSettlementService::class)->adjust(Store::query()->findOrFail($data['store_id']), $order?->currency_id ?? self::currency()->id,
                        (string) ($data['direction'] === 'to_restaurant' ? $amount : $amount->negated()), $data['note'], $admin, $data['idempotency_key'], $order);
                })),
        ];
    }

    public function getTabs(): array
    {
        return [
            'open' => Tab::make(__('admin.store_settlements.state_open'))->modifyQueryUsing(fn (Builder $query) => $query->whereNull('store_settlement_id')),
            'settled' => Tab::make(__('admin.store_settlements.state_settled'))->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('store_settlement_id')),
            'all' => Tab::make(__('admin.dispatch.tab_all')),
        ];
    }

    private static function currency(): ?Currency
    {
        return CurrencyPolicy::displayCurrency(null);
    }

    /** Open balance of every restaurant that has one. @return Collection<int, StoreSettlementEntry> */
    private static function balances(): Collection
    {
        return StoreSettlementEntry::query()->whereNull('store_settlement_id')->groupBy('store_id', 'currency_id')
            ->selectRaw('store_id, currency_id, SUM(amount) AS balance')->with(['store', 'currency'])->get();
    }
}
