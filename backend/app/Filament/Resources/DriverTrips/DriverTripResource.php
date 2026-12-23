<?php

namespace App\Filament\Resources\DriverTrips;

use App\Filament\Resources\Drivers\DriverResource;
use App\Filament\Resources\DriverTrips\Pages\ListDriverTrips;
use App\Filament\Resources\DriverTrips\Pages\ViewDriverTrip;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Support\AdminResource;
use App\Models\Driver;
use App\Models\DriverTrip;
use App\Models\DriverTripOrder;
use App\Support\Money\Denomination;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI (2026-12-20) — Driver Trips: active and completed trips with
 * their driver, office, orders in sequence, return status, distances
 * (actual GPS vs estimated vs payable, each labelled), earnings and
 * settlement. Filters: date, driver, office, status, settlement.
 * Trips are created by the delivery flow only; the view page carries the
 * return request / override and the earnings review actions.
 */
class DriverTripResource extends AdminResource
{
    protected static ?string $model = DriverTrip::class;

    protected static string $labelKey = 'driver_trip';

    protected static string|\UnitEnum|null $navigationGroup = 'operations';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map';

    protected static ?int $navigationSort = 25;

    public static function km(?int $meters): ?string
    {
        return $meters === null ? null : number_format($meters / 1000, 2).' km';
    }

    public static function money(DriverTrip $trip, mixed $stored): ?string
    {
        if ($stored === null || $trip->currency === null) {
            return null;
        }

        return Denomination::presentString((string) $stored, $trip->currency).' '.(Denomination::displayName($trip->currency) ?? $trip->currency->code);
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            DriverTrip::STATUS_ACTIVE => 'info',
            DriverTrip::STATUS_RETURNING => 'warning',
            DriverTrip::STATUS_COMPLETED => 'success',
            default => 'gray',
        };
    }

    public static function settlementColor(?string $status): string
    {
        return match ($status) {
            DriverTrip::SETTLEMENT_PENDING => 'warning',
            DriverTrip::SETTLEMENT_APPROVED => 'info',
            DriverTrip::SETTLEMENT_SETTLED => 'success',
            default => 'gray',
        };
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('#')->sortable(),
            TextColumn::make('driver.name')->label(__('admin.trips.driver'))->searchable()
                ->url(fn (DriverTrip $record) => $record->driver && DriverResource::canViewAny() ? DriverResource::getUrl('edit', ['record' => $record->driver]) : null),
            TextColumn::make('status')->label(__('admin.fields.status'))->badge()
                ->formatStateUsing(fn ($state) => __('admin.trips.status.'.$state))->color(fn ($state) => self::statusColor($state))
                ->description(fn (DriverTrip $record) => $record->return_required && $record->isOpen() ? __('admin.trips.return_required') : null),
            TextColumn::make('office_name')->label(__('admin.trips.office'))->placeholder('—')->toggleable(),
            TextColumn::make('trip_orders_count')->counts('tripOrders')->label(__('admin.trips.orders')),
            TextColumn::make('actual_distance_m')->label(__('admin.trips.actual'))->formatStateUsing(fn ($state) => self::km((int) $state)),
            TextColumn::make('estimated_distance_m')->label(__('admin.trips.estimated'))->formatStateUsing(fn ($state) => self::km($state))->placeholder('—')->toggleable(),
            TextColumn::make('return_locked_distance_m')->label(__('admin.trips.return_locked'))->placeholder('—')
                ->formatStateUsing(fn ($state) => self::km($state))
                ->description(fn (DriverTrip $record) => $record->return_lock_status === DriverTrip::LOCK_PENDING ? __('admin.trips.lock_status.pending_routing') : null)->toggleable(),
            TextColumn::make('payable_distance_m')->label(__('admin.trips.payable'))->formatStateUsing(fn ($state) => self::km($state))->placeholder('—'),
            TextColumn::make('total_amount')->label(__('admin.trips.earnings'))->placeholder('—')
                ->formatStateUsing(fn ($state, DriverTrip $record) => self::money($record, $state)),
            TextColumn::make('settlement_status')->label(__('admin.trips.settlement_status'))->badge()
                ->formatStateUsing(fn ($state) => __('admin.trips.settlement.'.$state))->color(fn ($state) => self::settlementColor($state)),
            TextColumn::make('started_at')->label(__('admin.trips.started'))->dateTime()->sortable(),
            TextColumn::make('completed_at')->label(__('admin.trips.completed'))->dateTime()->placeholder('—')->sortable()->toggleable(),
        ])
            ->filters([
                SelectFilter::make('status')->label(__('admin.fields.status'))->multiple()
                    ->options(collect(['active', 'returning', 'completed', 'cancelled'])->mapWithKeys(fn ($s) => [$s => __('admin.trips.status.'.$s)])),
                SelectFilter::make('driver_id')->label(__('admin.trips.driver'))->searchable()
                    ->options(fn () => Driver::query()->orderBy('name')->limit(500)->pluck('name', 'id')),
                SelectFilter::make('office_name')->label(__('admin.trips.office'))
                    ->options(fn () => DriverTrip::query()->whereNotNull('office_name')->distinct()->orderBy('office_name')->pluck('office_name', 'office_name')),
                SelectFilter::make('settlement_status')->label(__('admin.trips.settlement_status'))
                    ->options(collect(['not_applicable', 'pending_review', 'approved', 'settled'])->mapWithKeys(fn ($s) => [$s => __('admin.trips.settlement.'.$s)])),
                Filter::make('started')->schema([
                    DatePicker::make('from')->label(__('admin.trips.from')),
                    DatePicker::make('until')->label(__('admin.trips.until')),
                ])->query(fn (Builder $query, array $data) => $query
                    ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('started_at', '>=', $d))
                    ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('started_at', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()])
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['driver', 'currency']))
            ->defaultSort('id', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        $entry = fn (string $name, string $label) => TextEntry::make($name)->label(__($label))->placeholder('—');

        return $schema->components([
            Section::make(__('admin.resources.driver_trip.singular'))->icon('heroicon-o-map')->columns(['default' => 1, 'md' => 3])->schema([
                $entry('driver.name', 'admin.trips.driver'),
                TextEntry::make('status')->label(__('admin.fields.status'))->badge()
                    ->formatStateUsing(fn ($state) => __('admin.trips.status.'.$state))->color(fn ($state) => self::statusColor($state)),
                TextEntry::make('completion')->label(__('admin.trips.completed'))->placeholder('—')
                    ->formatStateUsing(fn ($state) => __('admin.trips.completion.'.$state)),
                $entry('started_at', 'admin.trips.started')->dateTime(),
                $entry('completed_at', 'admin.trips.completed')->dateTime(),
                TextEntry::make('start_source')->label(__('admin.trips.start'))
                    ->formatStateUsing(fn ($state, DriverTrip $record) => __('admin.trips.start_source.'.$state).($record->start_lat !== null ? " ({$record->start_lat}, {$record->start_lng})" : '')),
                $entry('office_name', 'admin.trips.office'),
            ]),
            Section::make(__('admin.trips.return'))->icon('heroicon-o-building-office-2')->columns(['default' => 1, 'md' => 3])->schema([
                TextEntry::make('return_required')->label(__('admin.trips.return_required'))->badge()
                    ->formatStateUsing(fn ($state) => $state ? '✓' : '—')->color(fn ($state) => $state ? 'warning' : 'gray'),
                TextEntry::make('return_requested_at')->label(__('admin.trips.return_requested'))->dateTime()->placeholder('—')
                    ->helperText(fn (DriverTrip $record) => $record->returnRequestedBy?->name),
                $entry('return_started_at', 'admin.trips.return_started')->dateTime(),
                $entry('returned_at', 'admin.trips.returned')->dateTime(),
                TextEntry::make('return_arrival_distance_m')->label(__('admin.trips.arrival_distance'))->placeholder('—')->formatStateUsing(fn ($state) => $state.' m'),
                TextEntry::make('return_lock_status')->label(__('admin.trips.return_lock'))->badge()->placeholder('—')
                    ->formatStateUsing(fn ($state) => __('admin.trips.lock_status.'.$state))
                    ->color(fn ($state) => $state === DriverTrip::LOCK_LOCKED ? 'success' : 'warning'),
                TextEntry::make('return_locked_distance_m')->label(__('admin.trips.return_locked'))->placeholder('—')
                    ->formatStateUsing(fn ($state, DriverTrip $record) => self::km($state).($record->return_lock_source ? ' · '.strtoupper($record->return_lock_source) : ''))
                    ->helperText(fn (DriverTrip $record) => $record->return_locked_at ? __('admin.trips.locked_at', ['time' => $record->return_locked_at->format('Y-m-d H:i')]) : null),
                TextEntry::make('return_origin')->label(__('admin.trips.return_origin'))->placeholder('—')
                    ->state(fn (DriverTrip $record) => $record->return_origin_lat !== null ? "{$record->return_origin_lat}, {$record->return_origin_lng} ({$record->return_origin_source})" : null)
                    ->helperText(fn (DriverTrip $record) => $record->return_straight_line_m !== null ? __('admin.trips.straight_line_reference', ['km' => self::km($record->return_straight_line_m)]) : null),
                TextEntry::make('override_reason')->label(__('admin.trips.override'))->placeholder('—')
                    ->helperText(fn (DriverTrip $record) => $record->overrideBy?->name),
            ]),
            Section::make(__('admin.trips.orders_sequence'))->icon('heroicon-o-shopping-bag')->schema([
                TextEntry::make('orders_list')->hiddenLabel()->html()
                    ->state(fn (DriverTrip $record) => self::ordersHtml($record)),
            ]),
            Section::make(__('admin.trips.distances'))->icon('heroicon-o-arrows-right-left')->columns(['default' => 1, 'md' => 4])->schema([
                TextEntry::make('actual_distance_m')->label(__('admin.trips.actual'))->formatStateUsing(fn ($state) => self::km((int) $state)),
                TextEntry::make('return_actual_distance_m')->label(__('admin.trips.return_actual'))->formatStateUsing(fn ($state) => self::km((int) $state))
                    ->helperText(__('admin.trips.return_actual_help')),
                TextEntry::make('estimated_distance_m')->placeholder('—')
                    ->label(fn (DriverTrip $record) => $record->estimate_source === 'osrm' || $record->estimate_source === null ? __('admin.trips.estimated') : __('admin.trips.estimated_approx'))
                    ->formatStateUsing(fn ($state) => self::km($state)),
                TextEntry::make('return_estimated_distance_m')->label(__('admin.trips.return_locked'))->placeholder('—')->formatStateUsing(fn ($state) => self::km($state)),
                TextEntry::make('payable_distance_m')->label(__('admin.trips.payable'))->placeholder('—')->formatStateUsing(fn ($state) => self::km($state))->weight('bold'),
                TextEntry::make('distance_basis')->label(__('admin.trips.basis'))->placeholder('—')->formatStateUsing(fn ($state) => __('admin.trips.basis_values.'.$state)),
                $entry('gps_segments', 'admin.trips.gps_segments'),
            ]),
            Section::make(__('admin.trips.earnings'))->icon('heroicon-o-banknotes')->columns(['default' => 1, 'md' => 4])->schema([
                TextEntry::make('settlement_status')->label(__('admin.trips.settlement_status'))->badge()
                    ->formatStateUsing(fn ($state) => __('admin.trips.settlement.'.$state))->color(fn ($state) => self::settlementColor($state)),
                TextEntry::make('earnings_amount')->label(__('admin.trips.earnings'))->placeholder('—')->formatStateUsing(fn ($state, DriverTrip $record) => self::money($record, $state)),
                TextEntry::make('adjustment_amount')->label(__('admin.trips.adjustment'))->placeholder('—')->formatStateUsing(fn ($state, DriverTrip $record) => self::money($record, $state))
                    ->helperText(fn (DriverTrip $record) => $record->adjustment_reason),
                TextEntry::make('total_amount')->label(__('admin.trips.total'))->placeholder('—')->weight('bold')->formatStateUsing(fn ($state, DriverTrip $record) => self::money($record, $state)),
                TextEntry::make('breakdown')->label(__('admin.trips.breakdown'))->columnSpanFull()->placeholder('—')
                    ->state(fn (DriverTrip $record) => self::breakdown($record)),
                TextEntry::make('approved_at')->label(__('admin.trips.approved'))->dateTime()->placeholder('—')->helperText(fn (DriverTrip $record) => $record->approvedBy?->name),
                TextEntry::make('settled_at')->label(__('admin.trips.settled'))->dateTime()->placeholder('—')->helperText(fn (DriverTrip $record) => $record->settledBy?->name),
                $entry('settlement_reference', 'admin.trips.reference'),
            ]),
            Section::make(__('admin.trips.route'))->icon('heroicon-o-map-pin')->description(__('admin.trips.route_help'))->schema([
                ViewEntry::make('route_map')->hiddenLabel()->view('filament.trips.route-map'),
            ]),
        ]);
    }

    public static function breakdown(DriverTrip $trip): ?string
    {
        $b = $trip->earnings_breakdown;
        if (! is_array($b)) {
            return null;
        }
        $parts = [
            __('admin.trips.base').': '.self::money($trip, $b['base'] ?? 0),
            __('admin.trips.distance_pay').' ('.($b['payable_km'] ?? 0).' km): '.self::money($trip, $b['distance'] ?? 0),
            __('admin.trips.delivery_pay').' ('.($b['delivered_orders'] ?? 0).'): '.self::money($trip, $b['deliveries'] ?? 0),
        ];
        if ($b['minimum_applied'] ?? false) {
            $parts[] = __('admin.trips.minimum_applied');
        }

        return implode(' · ', $parts);
    }

    public static function ordersHtml(DriverTrip $trip): string
    {
        $rows = $trip->tripOrders()->with('order')->get();
        if ($rows->isEmpty()) {
            return '—';
        }
        $html = '<ol class="list-decimal ps-5 space-y-1">';
        foreach ($rows as $row) {
            /** @var DriverTripOrder $row */
            $number = e($row->order?->order_number ?? '#'.$row->order_id);
            $link = $row->order && OrderResource::canViewAny() ? '<a class="text-primary-600 underline" href="'.e(OrderResource::getUrl('view', ['record' => $row->order])).'">'.$number.'</a>' : $number;
            $outcome = __('admin.trips.outcome.'.($row->outcome ?? 'open'));
            $status = e($row->order?->status->label() ?? '');
            $times = collect(['picked_up_at' => '↑', 'arrived_at' => '⌂', 'delivered_at' => '✓'])
                ->map(fn ($icon, $field) => $row->{$field} ? $icon.' '.$row->{$field}->format('H:i') : null)->filter()->implode(' ');
            $html .= "<li>{$link} — {$status} · ".e($outcome).($times ? ' · '.e($times) : '').'</li>';
        }

        return $html.'</ol>';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['driver', 'currency', 'returnRequestedBy', 'overrideBy', 'approvedBy', 'settledBy']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDriverTrips::route('/'),
            'view' => ViewDriverTrip::route('/{record}'),
        ];
    }
}
