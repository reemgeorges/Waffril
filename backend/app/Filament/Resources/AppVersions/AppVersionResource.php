<?php

namespace App\Filament\Resources\AppVersions;

use App\Filament\Resources\AppVersions\Pages\ManageAppVersions;
use App\Filament\Support\AdminResource;
use App\Filament\Support\BusinessAction;
use App\Models\AppVersion;
use App\Services\AppVersion\AppVersionService;
use App\Support\AppVersion\SemanticVersion;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI (2026-12-20) — version policy of the customer and driver apps on
 * Android and iOS (four fixed rows). Disabled by default: until an admin
 * enables a row, every installed version is "up to date". Saving goes
 * through AppVersionService (semantic version validation + audit).
 */
class AppVersionResource extends AdminResource
{
    protected static ?string $model = AppVersion::class;

    protected static string $labelKey = 'app_version';

    protected static string|\UnitEnum|null $navigationGroup = 'platform';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-device-phone-mobile';

    protected static ?int $navigationSort = 14;

    public static function versionRule(): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) {
            if (filled($value) && ! SemanticVersion::isValid((string) $value)) {
                $fail(__('admin.app_versions.invalid_version'));
            }
        };
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('app_type')->label(__('admin.app_versions.app'))->badge()
                ->formatStateUsing(fn ($state) => __('admin.app_versions.apps.'.$state))->color(fn ($state) => $state === 'driver' ? 'warning' : 'info'),
            TextColumn::make('platform')->label(__('admin.app_versions.platform'))
                ->formatStateUsing(fn ($state) => __('admin.app_versions.platforms.'.$state)),
            IconColumn::make('is_enabled')->label(__('admin.app_versions.enabled'))->boolean(),
            TextColumn::make('latest_version')->label(__('admin.app_versions.latest'))->placeholder('—')
                ->formatStateUsing(fn ($state, AppVersion $record) => $state.($record->latest_build !== null ? " ({$record->latest_build})" : '')),
            TextColumn::make('min_supported_version')->label(__('admin.app_versions.minimum'))->placeholder('—')
                ->formatStateUsing(fn ($state, AppVersion $record) => $state.($record->min_supported_build !== null ? " ({$record->min_supported_build})" : '')),
            TextColumn::make('update_mode')->label(__('admin.app_versions.mode'))->badge()
                ->formatStateUsing(fn ($state) => __('admin.app_versions.modes.'.$state))
                ->color(fn ($state) => $state === AppVersion::MODE_MANDATORY ? 'danger' : 'gray'),
            TextColumn::make('updated_at')->label(__('admin.fields.updated_at'))->since()->color('gray'),
        ])
            ->recordActions([
                Action::make('configure')->label(__('filament-actions::edit.single.label'))->icon('heroicon-o-pencil-square')
                    ->visible(fn (AppVersion $record) => static::canEdit($record))
                    ->fillForm(fn (AppVersion $record) => $record->only([
                        'is_enabled', 'latest_version', 'latest_build', 'min_supported_version', 'min_supported_build', 'update_mode', 'store_url',
                    ]) + ['message' => ['ar' => $record->message['ar'] ?? null, 'en' => $record->message['en'] ?? null]])
                    ->schema([
                        Toggle::make('is_enabled')->label(__('admin.app_versions.enabled'))->helperText(__('admin.app_versions.enabled_help')),
                        Grid::make(2)->schema([
                            TextInput::make('latest_version')->label(__('admin.app_versions.latest'))->placeholder('1.4.2')->maxLength(32)
                                ->rule(fn () => self::versionRule())->requiredIf('is_enabled', true),
                            TextInput::make('latest_build')->label(__('admin.app_versions.latest_build'))->integer()->minValue(0),
                            TextInput::make('min_supported_version')->label(__('admin.app_versions.minimum'))->placeholder('1.2.0')->maxLength(32)
                                ->rule(fn () => self::versionRule())->helperText(__('admin.app_versions.minimum_help')),
                            TextInput::make('min_supported_build')->label(__('admin.app_versions.minimum_build'))->integer()->minValue(0),
                        ]),
                        Select::make('update_mode')->label(__('admin.app_versions.mode'))->required()->native(false)
                            ->options([AppVersion::MODE_OPTIONAL => __('admin.app_versions.modes.optional'), AppVersion::MODE_MANDATORY => __('admin.app_versions.modes.mandatory')])
                            ->helperText(__('admin.app_versions.mode_help')),
                        TextInput::make('store_url')->label(__('admin.app_versions.store_url'))->url()->maxLength(500)
                            ->rule('starts_with:https://')->extraInputAttributes(['dir' => 'ltr']),
                        Grid::make(2)->schema([
                            Textarea::make('message.ar')->label(__('admin.app_versions.message').' (AR)')->rows(3)->maxLength(500)->extraInputAttributes(['dir' => 'rtl']),
                            Textarea::make('message.en')->label(__('admin.app_versions.message').' (EN)')->rows(3)->maxLength(500)->extraInputAttributes(['dir' => 'ltr']),
                        ]),
                    ])
                    ->action(fn (AppVersion $record, array $data) => BusinessAction::run(
                        fn ($admin) => app(AppVersionService::class)->update($record, $data, $admin), __('admin.notifications.saved'))),
            ])
            ->paginated(false)
            ->defaultSort(fn (Builder $query) => $query->orderBy('app_type')->orderBy('platform'));
    }

    public static function getPages(): array
    {
        return ['index' => ManageAppVersions::route('/')];
    }
}
