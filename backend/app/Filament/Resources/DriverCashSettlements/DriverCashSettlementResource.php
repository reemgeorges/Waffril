<?php

namespace App\Filament\Resources\DriverCashSettlements;

use App\Filament\Resources\DriverCashSettlements\Pages\ListDriverCashSettlements;
use App\Filament\Support\AdminResource;
use App\Filament\Support\BusinessAction;
use App\Filament\Support\Fields;
use App\Filament\Support\RowActions;
use App\Filament\Support\TableDefaults;
use App\Models\DriverCashSettlement;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Driver\DriverSettlementRequestService;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Money;
use App\Support\Time\AdminTimezone;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class DriverCashSettlementResource extends AdminResource
{
    protected static ?string $model = DriverCashSettlement::class;

    protected static string $labelKey = 'driver_cash_settlement';

    protected static string|\UnitEnum|null $navigationGroup = 'finance';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-scale';

    protected static ?int $navigationSort = 10;

    public static function table(Table $table): Table
    {
        $can = fn () => AdminPermissions::currentAllows('settlements.manage');
        $money = fn ($state, $record) => Fields::formatMoney($state, $record->currency);
        $payable = fn (DriverCashSettlement $record) => $can() && $record->status !== DriverCashSettlement::STATUS_SETTLED
            && Money::of($record->remaining_amount)->isPositive();
        $operation = fn () => Hidden::make('operation_id')->default(fn () => (string) Str::uuid())->required()->rule('uuid');

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['driver', 'currency', 'settledBy']))
            ->columns([
                TextColumn::make('business_date')->label(__('admin.fields.business_date'))->date()->timezone(config('app.timezone'))->sortable()->weight(FontWeight::SemiBold)
                    ->description(fn ($record) => $record->driver?->name)
                    ->searchable(query: fn ($query, string $search) => $query->whereHas('driver', fn ($d) => $d->where('name', 'like', "%{$search}%"))),
                TextColumn::make('expected_amount')->label(__('admin.fields.expected_amount'))->formatStateUsing($money)
                    ->description(fn ($record) => Fields::historicalCurrencyNote($record->currency)),
                // 2026-12-23: restaurant payments made by the driver (offset against customer cash).
                TextColumn::make('restaurant_paid_amount')->label(__('admin.restaurant_terms.restaurant_paid'))->formatStateUsing($money)
                    ->description(fn (DriverCashSettlement $record) => Money::of($record->reimbursement_due_amount)->isPositive()
                        ? __('admin.restaurant_terms.reimbursement_due', ['amount' => Fields::formatMoney($record->reimbursement_due_amount, $record->currency)]) : null),
                TextColumn::make('received_amount')->label(__('admin.fields.received_amount'))->state(fn ($record) => $record->received_amount ?? '0')->formatStateUsing($money),
                TextColumn::make('written_off_amount')->label(__('settlement_receipts.written_off'))->formatStateUsing($money),
                TextColumn::make('remaining_amount')->label(__('settlement_receipts.remaining'))->state(fn ($record) => $record->remaining_amount)->formatStateUsing($money)->weight(FontWeight::SemiBold)
                    ->color(fn ($state) => Money::of((string) $state)->isPositive() ? 'warning' : 'success'),
                TextColumn::make('status')->label(__('admin.fields.status'))->badge()
                    ->color(fn ($state) => match ($state) {
                        'settled' => 'success', 'disputed' => 'danger', default => 'warning'
                    })
                    ->formatStateUsing(fn ($state) => __("admin.settlements.status_{$state}"))
                    ->description(fn (DriverCashSettlement $record) => match (true) {
                        $record->status === DriverCashSettlement::STATUS_SETTLED && $record->completion === DriverCashSettlement::COMPLETION_ZERO_AUTO => __('admin.settlements.completion_zero_balance_auto'),
                        $record->settledBy !== null => __('admin.table.by', ['name' => $record->settledBy->name]),
                        $record->requested_at !== null => __('admin.settlements.requested_by_driver', ['at' => AdminTimezone::format($record->requested_at, TableDefaults::dateTimeFormat())]),
                        default => null,
                    }),
                TextColumn::make('note')->label(__('admin.fields.note'))->limit(60)->wrap()->placeholder('—')->visibleFrom('lg'),
            ])
            ->searchPlaceholder(__('admin.table.search_settlements'))
            ->filters([
                SelectFilter::make('status')->label(__('admin.fields.status'))->options([
                    'open' => __('admin.settlements.status_open'), 'settled' => __('admin.settlements.status_settled'), 'disputed' => __('admin.settlements.status_disputed'),
                ]),
                SelectFilter::make('driver_id')->label(__('admin.fields.driver'))->relationship('driver', 'name')->searchable()->preload()
                    ->hidden(fn ($livewire) => $livewire instanceof RelationManager),
                SelectFilter::make('currency_id')->label(__('admin.fields.currency'))->relationship('currency', 'code'),
            ])
            ->recordActions([
                RowActions::primary(Action::make('settle')->label(__('settlement_receipts.record'))->icon('heroicon-m-banknotes')
                    ->visible($payable)
                    ->schema(fn (DriverCashSettlement $record) => [
                        $operation(),
                        Fields::recordMoney('received_amount', $record->currency)->required()
                            ->minValue(0)->maxValue(Fields::presentedDefault($record->remaining_amount, $record->currency))
                            ->helperText(__('settlement_receipts.payment_help', ['amount' => Fields::formatMoney($record->remaining_amount, $record->currency)])),
                        Textarea::make('note')->label(__('admin.fields.note'))->maxLength(500),
                    ])
                    ->requiresConfirmation()
                    ->action(fn (DriverCashSettlement $record, array $data) => BusinessAction::run(fn ($admin) => app(DriverCashSettlementService::class)
                        ->recordPayment($record, (string) $data['received_amount'], $data['note'] ?? null, $admin, (string) $data['operation_id'])))),
                RowActions::more([
                    // 2026-12-23: pay the driver back for restaurant payments beyond the day's customer cash.
                    Action::make('reimburse')->label(__('admin.restaurant_terms.reimburse'))->icon('heroicon-m-arrow-uturn-left')->color('info')
                        ->visible(fn (DriverCashSettlement $record) => $can() && Money::of($record->reimbursement_due_amount)->isPositive())
                        ->requiresConfirmation()
                        ->schema(fn (DriverCashSettlement $record) => [
                            $operation(),
                            Fields::recordMoney('reimbursed_amount', $record->currency)->required()
                                ->minValue(0)->maxValue(Fields::presentedDefault($record->reimbursement_due_amount, $record->currency))
                                ->helperText(__('admin.restaurant_terms.reimburse_help', ['amount' => Fields::formatMoney($record->reimbursement_due_amount, $record->currency)])),
                            Textarea::make('note')->label(__('admin.fields.note'))->maxLength(500),
                        ])
                        ->action(fn (DriverCashSettlement $record, array $data) => BusinessAction::run(fn ($admin) => app(DriverCashSettlementService::class)
                            ->recordReimbursement($record, (string) $data['reimbursed_amount'], $data['note'] ?? null, $admin, (string) $data['operation_id']))),
                    Action::make('receipts')->label(__('settlement_receipts.history'))->icon('heroicon-o-document-text')
                        ->visible($can)->modalSubmitAction(false)->modalCancelActionLabel(__('settlement_receipts.close'))
                        ->modalContent(fn (DriverCashSettlement $record) => view('filament.settlements.receipts', [
                            'settlement' => $record, 'receipts' => $record->receipts()->with('admin')->orderBy('id')->get(),
                        ])),
                    Action::make('writeOff')->label(__('settlement_receipts.write_off'))->icon('heroicon-m-exclamation-triangle')->color('danger')
                        ->visible($payable)->requiresConfirmation()
                        ->modalDescription(fn ($record) => __('settlement_receipts.write_off_help', ['amount' => Fields::formatMoney($record->remaining_amount, $record->currency)]))
                        ->schema(fn (DriverCashSettlement $record) => [
                            $operation(), Hidden::make('remaining')->default($record->remaining_amount)->required(),
                            Textarea::make('note')->label(__('admin.fields.note'))->required()->maxLength(500),
                        ])
                        ->action(fn (DriverCashSettlement $record, array $data) => BusinessAction::run(fn ($admin) => app(DriverCashSettlementService::class)
                            ->writeOff($record, (string) $data['remaining'], $data['note'], $admin, (string) $data['operation_id']))),
                    // 2027-01-01: nothing to hand over, but something kept the day from closing by itself.
                    Action::make('closeZero')->label(__('admin.settlements.close_zero'))->icon('heroicon-m-check-circle')->color('success')
                        ->visible(fn (DriverCashSettlement $record) => $can() && $record->status !== DriverCashSettlement::STATUS_SETTLED && $record->isBalanced())
                        ->requiresConfirmation()
                        ->modalDescription(fn (DriverCashSettlement $record) => __('admin.settlements.close_zero_help', [
                            'open' => collect(app(DriverSettlementRequestService::class)->unresolved((int) $record->driver_id))
                                ->map(fn (int $count, string $code) => __('messages.driver.settlement.unresolved.'.$code).' ('.$count.')')->implode('، ') ?: '—',
                        ]))
                        ->schema([Textarea::make('note')->label(__('admin.fields.note'))->required()->maxLength(500)])
                        ->action(fn (DriverCashSettlement $record, array $data) => BusinessAction::run(fn ($admin) => app(DriverSettlementRequestService::class)->closeReviewed($record, $admin, (string) $data['note']))),
                    Action::make('refresh')->label(__('admin.settlements.refresh'))->icon('heroicon-m-arrow-path')
                        ->visible($can)
                        ->action(fn (DriverCashSettlement $record) => BusinessAction::run(fn ($admin) => app(DriverCashSettlementService::class)
                            ->prepare($record->driver, $record->currency, $record->business_date->toDateString(), $admin))),
                ]),
            ])
            ->defaultSort('business_date', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListDriverCashSettlements::route('/')];
    }
}
