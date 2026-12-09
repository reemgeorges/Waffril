<?php

namespace App\Filament\Resources\Drivers\Pages;

use App\Filament\Resources\Drivers\DriverResource;
use App\Services\Driver\DriverMovementReport;
use App\Support\Auth\AdminPermissions;
use App\Support\Settings\PlatformSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class EditDriver extends EditRecord
{
    protected static string $resource = DriverResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('movement')->label(__('driver_movement.title'))->icon('heroicon-o-map')->color('primary')
                ->visible(fn () => AdminPermissions::currentAllows('drivers.view') || AdminPermissions::currentAllows('drivers.manage'))
                ->modalHeading(__('driver_movement.title'))->modalWidth('7xl')->modalSubmitAction(false)
                ->schema([
                    Select::make('period')->label(__('driver_movement.period'))->options(collect(['today', 'week', 'month', 'custom'])->mapWithKeys(fn ($p) => [$p => __('driver_movement.'.$p)])->all())->default('today')->live()->required(),
                    DatePicker::make('from')->label(__('driver_movement.from'))->default(fn () => now(PlatformSettings::timezone())->startOfMonth()->toDateString())->maxDate(fn () => now(PlatformSettings::timezone()))->live()->visible(fn (Get $get) => $get('period') === 'custom'),
                    DatePicker::make('to')->label(__('driver_movement.to'))->default(fn () => now(PlatformSettings::timezone())->toDateString())->maxDate(fn () => now(PlatformSettings::timezone()))->live()->visible(fn (Get $get) => $get('period') === 'custom'),
                    Placeholder::make('report')->hiddenLabel()->content(function (Get $get) {
                        abort_unless(AdminPermissions::currentAllows('drivers.view') || AdminPermissions::currentAllows('drivers.manage'), 403);
                        try {
                            $report = app(DriverMovementReport::class)->driver((int) $this->getRecord()->getKey(), (string) ($get('period') ?: 'today'), $get('from'), $get('to'));
                            return new HtmlString(view('filament.driver-movement.driver', compact('report'))->render());
                        } catch (ValidationException $e) {
                            return __('driver_movement.range_error');
                        }
                    }),
                ]),
        ];
    }
}
