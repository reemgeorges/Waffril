<?php

namespace App\Filament\Resources\DriverTrips\Pages;

use App\Filament\Resources\DriverTrips\DriverTripResource;
use App\Filament\Support\BusinessAction;
use App\Models\DriverTrip;
use App\Services\Driver\DriverTripService;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Denomination;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ViewRecord;

class ViewDriverTrip extends ViewRecord
{
    protected static string $resource = DriverTripResource::class;

    protected function getHeaderActions(): array
    {
        $service = fn () => app(DriverTripService::class);
        $manage = fn () => AdminPermissions::currentAllows('trips.manage');
        $settle = fn () => AdminPermissions::currentAllows('trips.settle');

        return [
            Action::make('requestReturn')->label(__('admin.trips.request_return'))->icon('heroicon-o-building-office-2')->color('warning')
                ->visible(fn (DriverTrip $record) => $record->isOpen() && ! $record->return_required && $manage())
                ->requiresConfirmation()->modalDescription(__('admin.trips.request_return_help'))
                ->action(fn (DriverTrip $record) => BusinessAction::run(fn ($admin) => $service()->requestReturn($record, $admin))),
            Action::make('closeTrip')->label(__('admin.trips.close'))->icon('heroicon-o-x-circle')->color('danger')
                ->visible(fn (DriverTrip $record) => $record->isOpen() && $manage())
                ->schema([Textarea::make('reason')->label(__('admin.trips.reason'))->required()->maxLength(500)->rows(3)])
                ->modalDescription(__('admin.trips.close_help'))
                ->action(fn (DriverTrip $record, array $data) => BusinessAction::run(fn ($admin) => $service()->closeByAdmin($record, $admin, $data['reason']))),
            Action::make('recalculate')->label(__('admin.trips.recalculate'))->icon('heroicon-o-arrow-path')->color('gray')
                ->visible(fn (DriverTrip $record) => $record->status === DriverTrip::STATUS_COMPLETED && in_array($record->settlement_status, [DriverTrip::SETTLEMENT_NA, DriverTrip::SETTLEMENT_PENDING], true) && $settle())
                ->requiresConfirmation()
                ->action(fn (DriverTrip $record) => BusinessAction::run(fn ($admin) => $service()->recalculate($record, $admin))),
            Action::make('adjust')->label(__('admin.trips.adjust'))->icon('heroicon-o-adjustments-horizontal')
                ->visible(fn (DriverTrip $record) => in_array($record->settlement_status, [DriverTrip::SETTLEMENT_PENDING, DriverTrip::SETTLEMENT_APPROVED], true) && $settle())
                ->schema(fn (DriverTrip $record) => [
                    TextInput::make('amount')->label(__('admin.trips.adjust_amount'))->numeric()->required()
                        ->suffix($record->currency ? (Denomination::displayName($record->currency) ?? $record->currency->code) : null)
                        ->rule('decimal:0,'.(int) Denomination::decimals($record->currency)),
                    Textarea::make('reason')->label(__('admin.trips.adjustment_reason'))->required()->maxLength(500)->rows(2),
                ])
                ->action(fn (DriverTrip $record, array $data) => BusinessAction::run(fn ($admin) => $service()->adjust(
                    $record, $admin,
                    (string) (str_starts_with((string) $data['amount'], '-')
                        ? '-'.Denomination::toStored(ltrim((string) $data['amount'], '-'), $record->currency)
                        : Denomination::toStored((string) $data['amount'], $record->currency)),
                    $data['reason'],
                ))),
            Action::make('approve')->label(__('admin.trips.approve'))->icon('heroicon-o-check-badge')->color('success')
                ->visible(fn (DriverTrip $record) => $record->settlement_status === DriverTrip::SETTLEMENT_PENDING && $settle())
                ->requiresConfirmation()
                ->action(fn (DriverTrip $record) => BusinessAction::run(fn ($admin) => $service()->approve($record, $admin))),
            Action::make('settle')->label(__('admin.trips.settle'))->icon('heroicon-o-banknotes')->color('success')
                ->visible(fn (DriverTrip $record) => $record->settlement_status === DriverTrip::SETTLEMENT_APPROVED && $settle())
                ->schema([TextInput::make('reference')->label(__('admin.trips.reference'))->maxLength(191)])
                ->requiresConfirmation()
                ->action(fn (DriverTrip $record, array $data) => BusinessAction::run(fn ($admin) => $service()->settle($record, $admin, $data['reference'] ?? null))),
        ];
    }
}
