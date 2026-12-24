<?php

namespace App\Filament\Resources\Orders\Support;

use App\Support\Fulfilment\FulfilmentPolicy;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;

/** WAFFRLI (2026-12-26, phase 6) — form fields shared by the preparation actions. The services validate again. */
final class PreparationFields
{
    public static function minutes(int $default): Component
    {
        return TextInput::make('preparation_minutes')->label(__('fulfilment.admin.preparation_minutes'))
            ->integer()->required()->default($default)
            ->minValue(FulfilmentPolicy::min())->maxValue(FulfilmentPolicy::max())
            ->datalist(FulfilmentPolicy::quickMinutes())->suffix(__('fulfilment.admin.minutes_short'))
            ->helperText(__('fulfilment.admin.preparation_range', ['min' => FulfilmentPolicy::min(), 'max' => FulfilmentPolicy::max()]));
    }

    public static function reason(bool $required = true): Textarea
    {
        return Textarea::make('reason')->label(__('fulfilment.admin.reason'))->required($required)->minLength(5)->maxLength(500)->rows(3);
    }
}
