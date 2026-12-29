<?php

namespace App\Filament\Resources\Orders;

use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\RelationManagers\CancellationRequestsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\DeliveryOffersRelationManager;
use App\Filament\Resources\Orders\RelationManagers\DriverRatingsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\OrderRatingsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\RefundsRelationManager;
use App\Filament\Resources\Orders\RelationManagers\StatusHistoriesRelationManager;
use App\Filament\Resources\Orders\Support\DispatchPanel;
use App\Filament\Resources\Orders\Support\FulfilmentPanel;
use App\Filament\Resources\StoreSettlements\StoreSettlementResource;
use App\Filament\Support\AdminResource;
use App\Filament\Support\DateRangeFilter;
use App\Filament\Support\Fields;
use App\Filament\Support\RowActions;
use App\Filament\Support\TableDefaults;
use App\Models\Order;
use App\Models\RestaurantPaymentClaim;
use App\Models\StoreSettlementEntry;
use App\Services\Delivery\DeliveryOfferService;
use App\Services\Driver\RestaurantPaymentHoldService;
use App\Services\Order\PickupService;
use App\Support\Time\AdminTimezone;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI (2026-10-31). Orders: listing with status/branch/city/date
 * filters and urgent/scheduled indicators; the order page runs the
 * workflow (accept, recommended driver assignment, cancellation incl.
 * after pickup, refunds) exclusively through OrderAdminService and
 * RefundService. Orders are never created or edited by admins.
 */
class OrderResource extends AdminResource
{
    protected static ?string $model = Order::class;

    protected static string $labelKey = 'order';

    protected static string|\UnitEnum|null $navigationGroup = 'operations';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 10;

    public static function getNavigationBadge(): ?string
    {
        $count = Order::query()->awaitingReview()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function infolist(Schema $schema): Schema
    {
        // Display only (redesign 2026-11-11): stored values are untouched.
        $money = fn (string $field) => TextEntry::make($field)->label(__("admin.fields.{$field}"))->inlineLabel()
            ->alignEnd()->formatStateUsing(fn ($state, Order $record) => Fields::formatMoney($state, $record->currency))
            // A non-operational (historical) currency is stated once, on the total.
            ->helperText(fn (Order $record) => $field === 'total'
                ? (Fields::historicalCurrencyNote($record->currency) ?? Fields::storedDenominationNote($record->total, $record->currency))
                : null);

        return $schema->components([
            // Phase 6 (2026-12-26): store confirmation, preparation, open problems.
            Section::make(__('fulfilment.admin.panel_title'))->icon('heroicon-o-building-storefront')->columnSpanFull()
                ->visible(fn (Order $record) => $record->fulfilment !== null)
                ->schema([
                    View::make('filament.orders.fulfilment-panel')->viewData(fn (Order $record) => ['panel' => FulfilmentPanel::data($record), 'timeline' => FulfilmentPanel::timeline($record)]),
                ]),
            // Dispatch B4 (2026-11-10): live delivery-offer status.
            Section::make(__('admin.dispatch.panel_title'))->icon('heroicon-o-paper-airplane')->columnSpanFull()
                ->visible(fn (Order $record) => DispatchPanel::visible($record))
                ->schema([
                    View::make('filament.orders.dispatch-panel')->viewData(fn (Order $record) => ['panel' => DispatchPanel::data($record)]),
                ]),
            // 2027-01-02: self-pickup — everything the counter and the customer's call need.
            Section::make(__('admin.pickup.section'))->icon('heroicon-o-shopping-bag')->columnSpanFull()->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                ->visible(fn (Order $record) => $record->isPickup())->schema([
                    TextEntry::make('pickup_branch')->label(__('admin.pickup.branch'))
                        ->state(fn (Order $record) => collect([$record->branch?->store?->name, $record->branch?->name, $record->branch?->address])->filter()->implode(' · ')),
                    TextEntry::make('pickup_minutes')->label(__('admin.pickup.preparation'))->placeholder('—')
                        ->state(fn (Order $record) => $record->fulfilment?->original_prep_minutes !== null ? $record->fulfilment->original_prep_minutes.' '.__('fulfilment.admin.minutes_short') : null),
                    TextEntry::make('pickup_stage')->label(__('admin.fields.status'))->badge()
                        ->state(fn (Order $record) => __('fulfilment.customer_pickup.stages.'.PickupService::stage($record)))
                        ->color(fn (Order $record) => match (PickupService::stage($record)) {
                            'ready_for_pickup', 'collected' => 'success', 'cancelled' => 'danger', default => 'info'
                        }),
                    TextEntry::make('pickup_payment')->label(__('admin.pickup.payment'))->state(fn (Order $record) => PickupService::payment($record)['method_label']),
                    TextEntry::make('pickup_due')->label(__('admin.pickup.due'))->weight(FontWeight::SemiBold)
                        ->state(fn (Order $record) => Fields::formatMoney((string) PickupService::outstanding($record), $record->currency)),
                    TextEntry::make('pickup_collected')->label(__('admin.pickup.collected'))->placeholder(__('admin.pickup.not_yet'))
                        ->state(fn (Order $record) => $record->pickup?->collected_at !== null ? collect([
                            AdminTimezone::format($record->pickup->collected_at, TableDefaults::dateTimeFormat()),
                            __('fulfilment.actors.'.$record->pickup->confirmed_by_type).' · '.$record->pickup->confirmedByName(),
                            __('fulfilment.customer_pickup.verification.'.$record->pickup->verification),
                            $record->pickup->override_reason,
                        ])->filter()->implode(' — ') : null),
                ]),
            // UX redesign round 2: where the order stands, at a glance.
            Section::make()->columnSpanFull()->schema([
                View::make('filament.orders.progress')->viewData(fn (Order $record) => ['record' => $record]),
            ])->extraAttributes(['class' => 'wf-steps-section']),
            // Main column: what the order is and where it goes; side column: the money.
            Grid::make(['default' => 1, 'xl' => 3])->columnSpanFull()->schema([
                Group::make()->columnSpan(['default' => 1, 'xl' => 2])->schema([
                    Section::make(__('admin.orders.summary'))->icon('heroicon-o-clipboard-document-list')->columns(['default' => 1, 'sm' => 2, 'lg' => 3])->schema([
                        TextEntry::make('order_number')->label(__('admin.fields.order_number'))->weight(FontWeight::SemiBold),
                        TextEntry::make('status')->label(__('admin.fields.status'))->badge()
                            ->formatStateUsing(fn ($state, Order $record) => $record->statusLabel())->color(fn ($state) => $state->color()),
                        self::methodEntry(),
                        TextEntry::make('type')->label(__('admin.fields.type'))->formatStateUsing(fn ($state) => __("admin.orders.type_{$state}")),
                        TextEntry::make('user.phone')->label(__('admin.fields.customer'))
                            ->formatStateUsing(fn ($state, Order $record) => $record->user?->fullName().' '.$state),
                        TextEntry::make('branch.name')->label(__('admin.fields.branch')),
                        TextEntry::make('city.name')->label(__('admin.fields.city')),
                        TextEntry::make('driver.name')->label(__('admin.fields.driver'))->placeholder('—')->hidden(fn (Order $record) => $record->isPickup()),
                        TextEntry::make('created_at')->label(__('admin.fields.created_at'))->dateTime(),
                        TextEntry::make('scheduled_for')->label(__('admin.fields.scheduled_for'))->dateTime()->placeholder('—'),
                        TextEntry::make('urgent_at')->label(__('admin.orders.urgent'))->dateTime()->placeholder('—')->color('danger'),
                        TextEntry::make('customer_notes')->label(__('admin.fields.customer_notes'))->placeholder('—')->columnSpanFull(),
                    ]),
                    Section::make(__('admin.orders.delivery'))->hidden(fn (Order $record) => $record->isPickup())->icon('heroicon-o-map-pin')->columns(['default' => 1, 'sm' => 2, 'lg' => 3])->schema([
                        TextEntry::make('delivery_address')->label(__('admin.fields.address'))->columnSpanFull()
                            ->formatStateUsing(fn ($state) => is_array($state)
                                ? (collect([$state['label'] ?? null, $state['line'] ?? null, $state['details'] ?? null])
                                    ->filter(fn ($part) => is_scalar($part) && trim((string) $part) !== '')->implode(' · ')
                                    ?: json_encode($state, JSON_UNESCAPED_UNICODE))
                                : (string) $state),
                        TextEntry::make('deliveryArea.name')->label(__('admin.fields.delivery_area'))->placeholder('—'),
                        TextEntry::make('delivery_distance_km')->label(__('admin.fields.delivery_distance_km'))
                            ->formatStateUsing(fn ($state) => Fields::formatDecimal($state)),
                        TextEntry::make('distance_method')->label(__('admin.fields.distance_method'))
                            ->formatStateUsing(fn ($state) => __('admin.orders.distance_methods.'.$state) !== 'admin.orders.distance_methods.'.$state ? __('admin.orders.distance_methods.'.$state) : $state),
                    ]),
                ]),
                Group::make()->columnSpan(['default' => 1, 'xl' => 1])->schema([
                    Section::make(__('admin.orders.amounts'))->icon('heroicon-o-banknotes')->schema([
                        TextEntry::make('currency.code')->label(__('admin.fields.currency'))->inlineLabel()->alignEnd(),
                        TextEntry::make('exchange_rate')->label(__('admin.fields.exchange_rate'))->inlineLabel()->alignEnd()
                            ->formatStateUsing(fn ($state) => Fields::formatDecimal($state)),
                        $money('subtotal'), $money('offer_discount_total'), $money('plus_discount_amount'),
                        $money('delivery_fee_original')->hidden(fn (Order $record) => $record->isPickup()), $money('delivery_fee')->hidden(fn (Order $record) => $record->isPickup()),
                        IconEntry::make('free_delivery_applied')->label(__('admin.fields.free_delivery_applied'))->inlineLabel()->boolean()->falseIcon('heroicon-o-minus')->falseColor('gray')->hidden(fn (Order $record) => $record->isPickup()),
                        $money('total')->weight(FontWeight::Bold)->size(TextSize::Large),
                    ]),
                    // 2026-12-23: the internal restaurant split snapshotted at checkout (admins only).
                    Section::make(__('admin.restaurant_terms.order_section'))->icon('heroicon-o-building-storefront')->collapsible()
                        ->description(fn (Order $record) => $record->restaurant_payable_amount === null ? __('admin.restaurant_terms.not_snapshotted') : null)
                        ->schema([
                            TextEntry::make('restaurant_discount_percent')->label(__('admin.restaurant_terms.percent'))->inlineLabel()->alignEnd()
                                ->formatStateUsing(fn ($state, Order $record) => Fields::formatDecimal($state).'% — '.__('admin.restaurant_terms.basis.'.($record->restaurant_terms_basis ?? 'not_configured')))
                                ->placeholder('—'),
                            $money('restaurant_discount_base')->label(__('admin.restaurant_terms.base'))->placeholder('—'),
                            $money('restaurant_discount_amount')->label(__('admin.restaurant_terms.discount'))->placeholder('—'),
                            $money('restaurant_payable_amount')->label(__('admin.restaurant_terms.payable'))->weight(FontWeight::SemiBold)->placeholder('—'),
                            $money('restaurant_customer_plus')->label(__('admin.restaurant_terms.customer_plus'))->state(fn (Order $record) => $record->plus_discount_amount),
                            $money('restaurant_funded_offer_amount')->label(__('admin.restaurant_terms.restaurant_funded_offers'))->placeholder('—'),
                            $money('platform_funded_offer_amount')->label(__('admin.restaurant_terms.platform_funded_offers'))->placeholder('—'),
                            $money('platform_retained_discount_amount')->label(__('admin.restaurant_terms.platform_retained'))->placeholder('—'),
                            // Explicit platform cost beyond the restaurant's funding (never hidden in a negative number).
                            $money('platform_subsidy_amount')->label(__('admin.restaurant_terms.platform_subsidy'))->placeholder('—')
                                ->helperText(fn (Order $record) => $record->platform_subsidy_reason ? __('admin.restaurant_terms.subsidy_reasons.'.$record->platform_subsidy_reason) : null),
                            TextEntry::make('restaurant_payment_state')->label(__('admin.restaurant_terms.payment'))->inlineLabel()->alignEnd()
                                ->state(fn (Order $record) => $record->isPickup() ? self::pickupSettlement($record) : (($p = $record->restaurantPayment) !== null
                                    ? __('admin.restaurant_terms.payment_confirmed', ['driver' => $p->driver?->name, 'time' => $p->confirmed_at?->timezone(config('app.timezone'))->format('Y-m-d H:i')])
                                    : self::pendingRestaurantPayment($record)))
                                ->visible(fn (Order $record) => $record->restaurant_payable_amount !== null),
                        ]),
                ]),
            ]),
            Section::make(__('order_driver_ratings.order_singular'))->icon('heroicon-o-star')->columnSpanFull()->columns(3)->schema([
                TextEntry::make('order_rating_score')->label(__('order_driver_ratings.stars'))
                    ->state(fn (Order $record) => $record->orderRating?->rating
                        ? str_repeat('★', $record->orderRating->rating) : __('order_driver_ratings.not_rated')),
                TextEntry::make('order_rating_comment')->label(__('order_driver_ratings.comment'))
                    ->state(fn (Order $record) => $record->orderRating?->comment)->placeholder('—'),
                TextEntry::make('order_rating_state')->label(__('order_driver_ratings.visibility'))
                    ->state(fn (Order $record) => ! $record->orderRating ? '—'
                        : ($record->orderRating->is_hidden ? __('order_driver_ratings.hidden') : __('order_driver_ratings.visible'))),
            ]),
            Section::make(__('order_driver_ratings.driver_singular'))->hidden(fn (Order $record) => $record->isPickup())->icon('heroicon-o-truck')->columnSpanFull()->columns(3)->schema([
                TextEntry::make('driver_rating_score')->label(__('order_driver_ratings.stars'))
                    ->state(fn (Order $record) => $record->driverRating?->rating
                        ? str_repeat('★', $record->driverRating->rating) : __('order_driver_ratings.not_rated')),
                TextEntry::make('driver_rating_comment')->label(__('order_driver_ratings.comment'))
                    ->state(fn (Order $record) => $record->driverRating?->comment)->placeholder('—'),
                TextEntry::make('driver_rating_state')->label(__('order_driver_ratings.visibility'))
                    ->state(fn (Order $record) => ! $record->driverRating ? '—'
                        : ($record->driverRating->is_hidden ? __('order_driver_ratings.hidden') : __('order_driver_ratings.visible'))),
            ]),
        ]);
    }

    /**
     * Orders (table UX overhaul 2026-11-12; work tabs since 2026-11-11). The
     * columns follow the questions an employee asks: which order and how
     * old, what state and how urgent, which customer, which branch, who
     * delivers, how much. "View order" is the one row action (accept,
     * assign and cancel live on the order page with their own checks). On
     * phones: order, status, type, customer, total and the action.
     */
    public static function table(Table $table): Table
    {
        $waitingTab = fn ($livewire) => ($livewire->activeTab ?? null) === 'waiting_for_driver';

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['branch.store', 'city', 'driver', 'currency', 'user', 'orderRating', 'driverRating', 'fulfilment']))
            // Dispatch B4: orders without an available driver stand out.
            ->recordClasses(fn (Order $record) => $record->dispatch_state === Order::DISPATCH_NO_DRIVER ? 'waffrli-row-no-driver' : null)
            ->columns([
                TextColumn::make('order_number')->label(__('admin.fields.order_number'))->searchable()->sortable()->weight(FontWeight::SemiBold)
                    ->description(fn (Order $record) => $record->created_at?->diffForHumans())
                    ->tooltip(fn (Order $record) => AdminTimezone::format($record->created_at, TableDefaults::dateTimeFormat())),
                TextColumn::make('status')->label(__('admin.fields.status'))->badge()
                    ->formatStateUsing(fn ($state, Order $record) => $record->statusLabel())->color(fn ($state) => $state->color())
                    // Phase 6: what the store is doing with it, while that matters.
                    ->description(fn (Order $record) => $record->fulfilment?->state->isOpen() ? $record->fulfilment->state->label() : null),
                TextColumn::make('fulfillment_method')->label(__('admin.pickup.method'))->badge()
                    ->formatStateUsing(fn (string $state) => __('fulfilment.fulfillment_methods.'.$state))
                    ->icon(fn (string $state) => $state === Order::METHOD_PICKUP ? 'heroicon-m-shopping-bag' : 'heroicon-m-truck')
                    ->color(fn (string $state) => $state === Order::METHOD_PICKUP ? 'success' : 'gray'),
                // Type and urgency as one labelled badge (icon + words; colour
                // is never the only signal); a scheduled order shows its time.
                TextColumn::make('type')->label(__('admin.fields.type'))->badge()
                    ->state(fn (Order $record) => $record->urgent_at !== null && $record->status === OrderStatus::Pending ? 'urgent' : $record->type)
                    ->formatStateUsing(fn (string $state) => $state === 'urgent' ? __('admin.orders.urgent') : __("admin.orders.type_{$state}"))
                    ->icon(fn (string $state) => match ($state) {
                        'urgent' => 'heroicon-m-exclamation-triangle',
                        Order::TYPE_SCHEDULED => 'heroicon-m-calendar',
                        default => 'heroicon-m-bolt',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'urgent' => 'danger',
                        Order::TYPE_SCHEDULED => 'info',
                        default => 'gray',
                    })
                    ->description(fn (Order $record) => $record->scheduled_for
                        ? __('admin.table.scheduled_for', ['date' => AdminTimezone::format($record->scheduled_for, 'j M، H:i')]) : null),
                TextColumn::make('user.first_name')->label(__('admin.fields.customer'))
                    ->state(fn (Order $record) => $record->user?->fullName())
                    ->description(fn (Order $record) => Fields::ltr($record->user?->phone))
                    ->searchable(query: Fields::searchCustomer('user')),
                TextColumn::make('branch.name')->label(__('admin.fields.branch'))
                    ->description(fn (Order $record) => collect([$record->branch?->store?->name, $record->city?->name])->filter()->implode(' · '))
                    ->visibleFrom('md'),
                TextColumn::make('driver.name')->label(__('admin.table.driver'))->placeholder(fn (Order $record) => $record->isPickup() ? __('admin.pickup.no_driver') : __('admin.table.not_assigned'))
                    ->icon(fn (Order $record) => $record->driver ? 'heroicon-m-truck' : null)->visibleFrom('lg'),
                // Dispatch B4: "Waiting for driver" queue columns (that tab only).
                TextColumn::make('order_age')->label(__('admin.dispatch.order_age'))->visible($waitingTab)
                    ->state(fn (Order $record) => $record->created_at?->diffForHumans(short: true)),
                TextColumn::make('dispatch_state')->label(__('admin.dispatch.state'))->badge()->visible($waitingTab)
                    ->formatStateUsing(fn ($state) => __("admin.dispatch.state_{$state}"))
                    ->color(fn ($state) => $state === Order::DISPATCH_NO_DRIVER ? 'danger' : 'warning'),
                TextColumn::make('dispatch_attempts')->label(__('admin.dispatch.attempts'))->visible($waitingTab)
                    ->formatStateUsing(fn ($state, Order $record) => $record->dispatch_round.' / '.$state.'/'.DeliveryOfferService::maxAttemptsPerRound()),
                TextColumn::make('latestDeliveryOffer.status')->label(__('admin.dispatch.latest_offer'))->badge()->visible($waitingTab)
                    ->formatStateUsing(fn ($state) => $state?->label())->color(fn ($state) => $state ? DispatchPanel::statusColor($state) : 'gray')->placeholder('—'),
                IconColumn::make('needs_attention')->label(__('admin.dispatch.needs_attention'))->boolean()->visible($waitingTab)
                    ->state(fn (Order $record) => $record->dispatch_state === Order::DISPATCH_NO_DRIVER)->trueColor('danger')->trueIcon('heroicon-o-exclamation-triangle')->falseIcon('heroicon-o-minus')->falseColor('gray'),
                TextColumn::make('orderRating.rating')->label(__('order_driver_ratings.order_singular'))
                    ->formatStateUsing(fn ($state) => $state ? str_repeat('★', (int) $state) : '—')
                    ->color('warning')->placeholder('—')->visibleFrom('xl'),
                TextColumn::make('driverRating.rating')->label(__('order_driver_ratings.driver_singular'))
                    ->formatStateUsing(fn ($state) => $state ? str_repeat('★', (int) $state) : '—')
                    ->color('warning')->placeholder('—')->visibleFrom('xl'),
                TextColumn::make('total')->label(__('admin.fields.total'))->alignEnd()->weight(FontWeight::SemiBold)
                    ->formatStateUsing(fn ($state, Order $record) => Fields::formatMoney($state, $record->currency))
                    ->description(fn ($record) => Fields::historicalCurrencyNote($record->currency)),
                TextColumn::make('created_at')->label(__('admin.fields.created_at'))->dateTime()->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->searchPlaceholder(__('admin.table.search_orders'))
            ->filters([
                SelectFilter::make('status')->label(__('admin.fields.status'))->options(OrderStatus::options())->multiple(),
                SelectFilter::make('fulfillment_method')->label(__('admin.pickup.method'))->options([
                    Order::METHOD_DELIVERY => __('fulfilment.fulfillment_methods.delivery'), Order::METHOD_PICKUP => __('fulfilment.fulfillment_methods.pickup'),
                ]),
                SelectFilter::make('type')->label(__('admin.fields.type'))->options([
                    Order::TYPE_IMMEDIATE => __('admin.orders.type_immediate'),
                    Order::TYPE_SCHEDULED => __('admin.orders.type_scheduled'),
                ]),
                TernaryFilter::make('urgent')->label(__('admin.orders.urgent'))
                    ->queries(true: fn (Builder $query) => $query->whereNotNull('urgent_at'), false: fn (Builder $query) => $query->whereNull('urgent_at')),
                SelectFilter::make('branch_id')->label(__('admin.fields.branch'))->relationship('branch', 'id')
                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->name)->searchable()->preload(),
                SelectFilter::make('city_id')->label(__('admin.fields.city'))->relationship('city', 'id')
                    ->getOptionLabelFromRecordUsing(fn ($record) => $record->name),
                SelectFilter::make('driver_id')->label(__('admin.table.driver'))->relationship('driver', 'name')->searchable()->preload(),
                TernaryFilter::make('assigned')->label(__('admin.table.driver_assigned'))
                    ->trueLabel(__('admin.table.assigned'))->falseLabel(__('admin.table.unassigned'))
                    ->queries(true: fn (Builder $query) => $query->whereNotNull('driver_id'), false: fn (Builder $query) => $query->whereNull('driver_id')->where('fulfillment_method', Order::METHOD_DELIVERY)),
                DateRangeFilter::make('created_between', 'created_at', __('admin.fields.created_at')),
            ])
            ->recordActions([RowActions::primary(ViewAction::make()->label(__('admin.table.view_order')))])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            ItemsRelationManager::class,
            PaymentsRelationManager::class,
            StatusHistoriesRelationManager::class,
            CancellationRequestsRelationManager::class,
            RefundsRelationManager::class,
            DeliveryOffersRelationManager::class,

            OrderRatingsRelationManager::class,
            DriverRatingsRelationManager::class,
        ];
    }

    protected static function methodEntry(): TextEntry
    {
        return TextEntry::make('fulfillment_method')->label(__('admin.pickup.method'))->badge()
            ->formatStateUsing(fn (string $state) => __('fulfilment.fulfillment_methods.'.$state))
            ->icon(fn (string $state) => $state === Order::METHOD_PICKUP ? 'heroicon-m-shopping-bag' : 'heroicon-m-truck')
            ->color(fn (string $state) => $state === Order::METHOD_PICKUP ? 'success' : 'gray');
    }

    /** Self-pickup: no driver pays the restaurant; the handover leaves an entry in the restaurant's account. */
    protected static function pickupSettlement(Order $record): string
    {
        $entry = $record->storeSettlementEntries->firstWhere('type', StoreSettlementEntry::TYPE_PICKUP_SALE);

        return $entry === null ? __('admin.store_settlements.at_handover')
            : StoreSettlementResource::balanceText($entry->amount, $record->currency).' — '.__('admin.store_settlements.state_'.($entry->store_settlement_id === null ? 'open' : 'settled'));
    }

    /** Driver phase 7.1: why the restaurant payment is stopped, if it is. */
    protected static function pendingRestaurantPayment(Order $record): string
    {
        return match (true) {
            $record->restaurantPaymentClaims->contains('status', RestaurantPaymentClaim::STATUS_PENDING) => __('admin.restaurant_payment_checks.state_claim'),
            in_array($record->status, [OrderStatus::Accepted, ...OrderStatus::onTheRoadCases()], true) && ($check = RestaurantPaymentHoldService::openChecks($record)->first()) !== null => __('admin.restaurant_payment_checks.state_check', ['driver' => $check->driver?->name ?? '—']),
            default => __('admin.restaurant_terms.payment_pending'),
        };
    }

    public static function getPages(): array
    {
        return ['index' => ListOrders::route('/'), 'view' => ViewOrder::route('/{record}')];
    }
}
