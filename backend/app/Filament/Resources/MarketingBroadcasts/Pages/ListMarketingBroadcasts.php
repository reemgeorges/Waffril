<?php

namespace App\Filament\Resources\MarketingBroadcasts\Pages;

use App\Filament\Concerns\RefreshesOnOperationalEvents;
use App\Filament\Resources\MarketingBroadcasts\MarketingBroadcastResource;
use App\Filament\Support\BusinessAction;
use App\Models\City;
use App\Models\MarketingBroadcast;
use App\Services\Notifications\MarketingBroadcastService;
use App\Support\Auth\AdminPermissions;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;

class ListMarketingBroadcasts extends ListRecords
{
    use RefreshesOnOperationalEvents;

    protected static string $resource = MarketingBroadcastResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('send')->label(__('admin.marketing.singular'))->icon('heroicon-o-paper-airplane')
                ->visible(fn () => AdminPermissions::currentAllows('notifications.marketing'))
                ->requiresConfirmation()
                ->schema([
                    TextInput::make('title.ar')->label(__('admin.marketing.title_ar'))->required()->maxLength(120)->extraInputAttributes(['dir' => 'rtl']),
                    TextInput::make('title.en')->label(__('admin.marketing.title_en'))->required()->maxLength(120)->extraInputAttributes(['dir' => 'ltr']),
                    Textarea::make('body.ar')->label(__('admin.marketing.body_ar'))->required()->maxLength(500)->extraInputAttributes(['dir' => 'rtl']),
                    Textarea::make('body.en')->label(__('admin.marketing.body_en'))->required()->maxLength(500)->extraInputAttributes(['dir' => 'ltr']),
                    // 2026-12-23: one or more recipient groups; regular and PLUS never overlap.
                    CheckboxList::make('audiences')->label(__('admin.marketing.audiences'))->required()->live()
                        ->default([MarketingBroadcast::PRESET_ALL_CUSTOMERS])
                        ->options(collect(MarketingBroadcast::SELECTABLE)->mapWithKeys(fn ($group) => [$group => __('admin.marketing.groups.'.$group)]))
                        ->descriptions(collect(MarketingBroadcast::SELECTABLE)->mapWithKeys(fn ($group) => [$group => __('admin.marketing.group_help.'.$group)]))
                        ->columns(['default' => 1, 'md' => 2]),
                    Placeholder::make('estimate')->label(__('admin.marketing.estimate'))
                        ->content(function ($get) {
                            $selection = array_values((array) $get('audiences'));
                            if ($selection === []) {
                                return '—';
                            }
                            $e = app(MarketingBroadcastService::class)->estimate($selection, $get('audience'), $get('city_id') ? (int) $get('city_id') : null);

                            return __('admin.marketing.estimate_text', [
                                'total' => number_format($e['total']), 'devices' => number_format($e['with_device']),
                                'groups' => collect($e['groups'])->map(fn ($n, $g) => __('admin.marketing.groups.'.$g).': '.number_format($n))->implode(' · '),
                            ]);
                        }),
                    DateTimePicker::make('scheduled_for')->label(__('admin.marketing.scheduled_for'))->seconds(false)
                        ->minDate(now())->helperText(__('admin.marketing.scheduled_help')),
                    Select::make('audience')->label(__('admin.marketing.scope'))->required()->live()
                        ->default(MarketingBroadcast::AUDIENCE_ALL)
                        ->options([
                            MarketingBroadcast::AUDIENCE_ALL => __('admin.marketing.scope_all'),
                            MarketingBroadcast::AUDIENCE_CITY => __('admin.marketing.scope_city'),
                        ]),
                    Select::make('city_id')->label(__('admin.fields.city'))
                        ->helperText(__('admin.marketing.city_help'))
                        ->options(fn () => City::query()->where('is_active', true)->get()->mapWithKeys(fn (City $c) => [$c->id => $c->name]))
                        ->searchable()->live()
                        ->visible(fn ($get) => $get('audience') === MarketingBroadcast::AUDIENCE_CITY)
                        ->required(fn ($get) => $get('audience') === MarketingBroadcast::AUDIENCE_CITY),
                ])
                ->action(fn (array $data) => BusinessAction::run(fn ($admin) => app(MarketingBroadcastService::class)->create($admin, $data))),
        ];
    }
}
