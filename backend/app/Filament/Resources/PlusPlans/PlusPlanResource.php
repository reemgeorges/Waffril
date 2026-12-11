<?php

namespace App\Filament\Resources\PlusPlans;

use App\Filament\Resources\PlusMemberships\PlusMembershipResource;
use App\Filament\Resources\PlusPlans\Pages\EditPlusPlan;
use App\Filament\Resources\PlusPlans\Pages\ListPlusPlans;
use App\Filament\Resources\PlusPlans\RelationManagers\StoreDiscountsRelationManager;
use App\Filament\Support\AdminResource;
use App\Filament\Support\Columns;
use App\Filament\Support\Fields;
use App\Filament\Support\RowActions;
use App\Models\PlusPlan;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI PLUS (2026-10-31). Plans and their fixed benefits (free
 * deliveries per cycle + store discounts). Payment and agreement are
 * off-platform; display_price is informational. Changes affect FUTURE
 * cycles only — confirmed cycles keep their snapshots.
 */
class PlusPlanResource extends AdminResource
{
    protected static ?string $model = PlusPlan::class;

    protected static string $labelKey = 'plus_plan';

    protected static string|\UnitEnum|null $navigationGroup = 'plus';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-sparkles';

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columnSpanFull()->schema([
                Fields::translatable('name'),
                Fields::translatable('description', required: false, multiline: true),
                Grid::make(3)->schema([
                    TextInput::make('default_duration_days')->label(__('admin.fields.default_duration_days'))->integer()->minValue(1)->maxValue(3650)->default(30)->required(),
                    // NULL = platform default; explicit 0 = no free deliveries for this plan.
                    TextInput::make('free_deliveries_override')->label(__('admin.plus.plan_free_deliveries'))
                        ->integer()->minValue(0)->maxValue(100)
                        ->helperText(__('admin.plus.plan_free_deliveries_help')),
                    TextInput::make('delivery_discount_percent_override')->label(__('plus_plan.delivery_discount'))
                        ->integer()->minValue(0)->maxValue(100)->suffix('%')
                        ->helperText(__('plus_plan.delivery_discount_help')),
                    Fields::money('display_price', required: false)->helperText(__('admin.plus.display_price_help')),
                ]),
                Toggle::make('is_active')->label(__('admin.fields.is_active'))->default(false),
            ]),
        ]);
    }

    /**
     * One editable commercial plan; legacy/demo plans are not listed here.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Stack::make([
                    Split::make([
                        Stack::make([
                            TextColumn::make('name')->label(__('admin.fields.name'))->weight(FontWeight::SemiBold)->size(TextSize::Large),
                        ])->space(1),
                        Columns::status()->grow(false),
                    ]),
                    Stack::make([
                        TextColumn::make('default_duration_days')->label(__('admin.fields.default_duration_days'))->icon('heroicon-m-calendar-days')
                            ->formatStateUsing(fn ($state) => trans_choice('admin.table.duration_days', (int) $state, ['count' => (int) $state])),
                        TextColumn::make('free_deliveries_override')->label(__('admin.plus.plan_free_deliveries'))->icon('heroicon-m-truck')
                            ->placeholder(__('admin.plus.platform_default'))
                            ->formatStateUsing(fn ($state) => $state === null
                                ? __('admin.plus.platform_default')
                                : trans_choice('admin.table.free_per_cycle', (int) $state, ['count' => (int) $state])),
                        TextColumn::make('delivery_discount_percent_override')->label(__('plus_plan.delivery_discount'))
                            ->placeholder(__('admin.plus.platform_default'))
                            ->formatStateUsing(fn ($state) => $state === null ? __('admin.plus.platform_default') : $state.'%'),
                    ])->space(1),
                    Split::make([
                        // Only ACTIVE store discounts count (the "no store discounts" label is shown only when there truly are none).
                        TextColumn::make('active_store_discounts_count')->counts('activeStoreDiscounts')->label(__('admin.plus.store_discounts'))->badge()->color('gold')->grow(false)
                            ->icon('heroicon-m-building-storefront')
                            ->formatStateUsing(fn ($state) => trans_choice('admin.table.store_discounts_count', (int) $state, ['count' => (int) $state]))
                            ->tooltip(__('admin.plus.participating_stores'))->extraAttributes(['class' => 'wf-stat-link'])
                            ->action(
                                Action::make('participatingStores')->label(__('admin.plus.participating_stores'))
                                    ->modalHeading(__('admin.plus.participating_stores_modal'))->modalWidth('lg')
                                    ->modalSubmitAction(false)->modalCancelActionLabel(__('admin.plus.participating_stores_close'))
                                    ->modalContent(fn (PlusPlan $record) => view('filament.plus.participating-stores', [
                                        'discounts' => $record->activeStoreDiscounts()->with('store')->get()->sortBy(fn ($d) => (string) $d->store?->name)->values(),
                                        'editUrl' => static::getUrl('edit', ['record' => $record]),
                                    ])),
                            ),
                        TextColumn::make('memberships_count')->counts('memberships')->label(__('admin.resources.plus_membership.plural'))->badge()->grow(false)
                            ->icon('heroicon-m-user-group')->color(fn ($state) => (int) $state > 0 ? 'primary' : 'gray')
                            ->formatStateUsing(fn ($state) => trans_choice('admin.table.members_count', (int) $state, ['count' => (int) $state]))
                            ->url(fn ($record) => PlusMembershipResource::canViewAny() ? PlusMembershipResource::getUrl('index', ['filters' => ['plan_id' => ['value' => $record->getKey()]]]) : null)
                            ->tooltip(__('admin.table.open_members'))->extraAttributes(['class' => 'wf-stat-link']),
                    ])->extraAttributes(['class' => 'wf-card-stats']),
                ])->space(3),
            ])
            ->contentGrid(['md' => 1, 'xl' => 1])
            ->recordUrl(null)
            ->recordActions([
                RowActions::primary(EditAction::make()->label(__('admin.table.edit'))),
            ])
            ->defaultSort('id');
    }

    public static function getEloquentQuery(): Builder
    {
        // Old demo plans and membership snapshots remain in the database.
        return parent::getEloquentQuery()->where('code', PlusPlan::DEFAULT_CODE);
    }

    public static function getRelations(): array
    {
        return [StoreDiscountsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlusPlans::route('/'),
            'edit' => EditPlusPlan::route('/{record}/edit'),
        ];
    }
}
