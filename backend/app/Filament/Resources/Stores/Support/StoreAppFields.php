<?php

namespace App\Filament\Resources\Stores\Support;

use App\Models\Branch;
use App\Models\OrderFulfilment;
use App\Models\Store;
use App\Services\StoreApp\StoreAccountService;
use App\Support\Auth\AdminPermissions;
use App\Support\Fulfilment\FulfilmentPolicy;
use App\Support\Settings\PlatformSettings;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * WAFFRLI (2026-12-26, phase 6) — Store Application activation inside the
 * store and branch forms. Shown only with `store_app.manage`; nothing here
 * is mass assigned: after the form is saved StoreAccountService::configure()
 * authorizes, applies and audits the change.
 *
 * Rule: a branch uses the application only while the platform switch, its
 * store AND the branch itself are on (and an active account covers it).
 */
final class StoreAppFields
{
    public static function storeSection(): Section
    {
        return Section::make(__('fulfilment.store_app.section'))->icon('heroicon-o-device-phone-mobile')
            ->description(fn () => PlatformSettings::get('fulfilment.store_app_enabled') ? __('fulfilment.store_app.section_help') : __('fulfilment.store_app.platform_off'))
            ->visible(fn () => AdminPermissions::currentAllows('store_app.manage'))
            ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
            ->schema([
                Toggle::make('store_app_enabled')->label(__('fulfilment.store_app.enable_store'))->default(false)->live()->dehydrated(false)
                    ->afterStateHydrated(fn (Toggle $component, ?Store $record) => $component->state((bool) $record?->store_app_enabled))
                    // First activation: start with every branch; the administrator unticks the others.
                    ->afterStateUpdated(function (bool $state, Get $get, Set $set, ?Store $record): void {
                        if ($state && $record !== null && ($get('store_app_branches') ?? []) === []) {
                            $set('store_app_branches', $record->branches()->pluck('id')->map(fn ($id) => (string) $id)->all());
                        }
                    })
                    ->helperText(function (?Store $record, Get $get): string {
                        if ($record === null) {
                            return __('fulfilment.store_app.create_help');
                        }
                        $open = $get('store_app_enabled') ? 0 : OrderFulfilment::query()->where('store_id', $record->id)->open()->where('processing_mode', OrderFulfilment::MODE_APP)->whereNull('taken_over_at')->count();

                        return $open > 0 ? __('fulfilment.store_app.open_orders_warning', ['count' => $open]) : __('fulfilment.store_app.enable_help');
                    })
                    ->saveRelationshipsUsing(function (Store $record, $state, Get $get): void {
                        $chosen = array_map('intval', (array) ($get('store_app_branches') ?? []));
                        $branches = $record->branches()->pluck('id')->mapWithKeys(fn ($id) => [(int) $id => in_array((int) $id, $chosen, true)])->all();
                        app(StoreAccountService::class)->configure($record, (bool) $state, $branches,
                            filled($get('store_default_minutes')) ? (int) $get('store_default_minutes') : null, AdminPermissions::current());
                    }),
                CheckboxList::make('store_app_branches')->label(__('fulfilment.store_app.branches'))->dehydrated(false)->bulkToggleable()->columns(['default' => 1, 'sm' => 2])
                    ->options(fn (?Store $record) => $record?->branches()->get()->mapWithKeys(fn (Branch $b) => [$b->id => $b->name])->all() ?? [])
                    ->afterStateHydrated(fn (CheckboxList $component, ?Store $record) => $component->state($record?->branches()->where('store_app_enabled', true)->pluck('id')->map(fn ($id) => (string) $id)->all() ?? []))
                    ->visible(fn (?Store $record, Get $get) => $record !== null && $get('store_app_enabled'))
                    ->helperText(__('fulfilment.store_app.branches_help')),
                TextInput::make('store_default_minutes')->label(__('fulfilment.store_app.default_minutes'))->integer()->dehydrated(false)
                    ->minValue(FulfilmentPolicy::min())->maxValue(FulfilmentPolicy::max())->suffix(__('fulfilment.admin.minutes_short'))
                    ->afterStateHydrated(fn (TextInput $component, ?Store $record) => $component->state($record?->default_preparation_minutes))
                    ->placeholder(fn () => (string) PlatformSettings::get('fulfilment.default_preparation_minutes'))
                    ->helperText(__('fulfilment.store_app.default_minutes_help')),
            ]);
    }

    public static function branchSection(): Section
    {
        return Section::make(__('fulfilment.store_app.section'))->icon('heroicon-o-device-phone-mobile')->schema([
            Toggle::make('store_app_enabled')->label(__('fulfilment.store_app.enable_branch'))->dehydrated(false)
                ->visible(fn () => AdminPermissions::currentAllows('store_app.manage'))
                // A new branch follows its store.
                ->afterStateHydrated(fn (Toggle $component, ?Branch $record, $livewire) => $component->state($record !== null
                    ? (bool) $record->store_app_enabled : (bool) (self::owner($livewire)?->store_app_enabled)))
                ->helperText(fn (?Branch $record, $livewire) => ($record?->store ?? self::owner($livewire))?->store_app_enabled === false
                    ? __('fulfilment.store_app.store_is_off') : __('fulfilment.store_app.enable_branch_help'))
                ->saveRelationshipsUsing(function (Branch $record, $state): void {
                    if ((bool) $record->store_app_enabled !== (bool) $state) {
                        $store = $record->store;
                        app(StoreAccountService::class)->configure($store, (bool) $store->store_app_enabled, [$record->id => (bool) $state], $store->default_preparation_minutes, AdminPermissions::current());
                    }
                }),
            TextInput::make('default_preparation_minutes')->label(__('fulfilment.store_app.default_minutes'))->integer()
                ->minValue(FulfilmentPolicy::min())->maxValue(FulfilmentPolicy::max())->suffix(__('fulfilment.admin.minutes_short'))
                ->placeholder(fn (?Branch $record, $livewire) => (string) (($record?->store ?? self::owner($livewire))?->default_preparation_minutes ?? PlatformSettings::get('fulfilment.default_preparation_minutes')))
                ->helperText(__('fulfilment.store_app.branch_minutes_help')),
        ]);
    }

    /** The store a branch is being added to (relation manager). */
    private static function owner(mixed $livewire): ?Store
    {
        $owner = is_object($livewire) && method_exists($livewire, 'getOwnerRecord') ? $livewire->getOwnerRecord() : null;

        return $owner instanceof Store ? $owner : null;
    }
}
