<?php

namespace App\Filament\Resources\DriverTrips;

use App\Filament\Resources\Drivers\DriverResource;
use App\Filament\Resources\DriverTrips\Pages\ListDriverTrips;
use App\Filament\Resources\DriverTrips\Pages\ViewDriverTrip;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Support\AdminResource;
use App\Filament\Support\TableDefaults;
use App\Models\Driver;
use App\Models\DriverTrip;
use App\Models\DriverTripOrder;
use App\Support\Auth\AdminPermissions;
use App\Support\Money\Denomination;
use App\Support\Settings\PlatformSettings;
use App\Support\Time\AdminTimezone;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI (2026-12-20) — Driver Trips: active and completed trips with
 * their driver, orders in sequence, delivery / return / total distance,
 * compensation and its settlement; technical details in a closed section. Filters: date, driver, office, status, settlement.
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

    /** What an administrator must not miss about a trip; null when there is nothing special. */
    public static function attention(DriverTrip $trip): ?string
    {
        return match (true) {
            $trip->returnDistanceMissing() && $trip->return_lock_status === DriverTrip::LOCK_PENDING => __('admin.trips.return_pending'),
            $trip->returnDistanceMissing() => __('admin.trips.return_unknown'),
            $trip->status === DriverTrip::STATUS_COMPLETED && $trip->deliveryMeters() === null => __('admin.trips.delivery_unknown'),
            $trip->return_required && $trip->isOpen() => __('admin.trips.return_required'),
            $trip->completion === DriverTrip::COMPLETION_ADMIN => __('admin.trips.completion.closed_by_admin'),
            default => null,
        };
    }

    /**
     * 2027-01-01: one screen answers who, when, how many orders, how far and how much. Offices, raw
     * positions, GPS and routing details are on the trip page (advanced section).
     */
    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label(__('admin.trips.number'))->prefix('#')->sortable()->searchable(),
            TextColumn::make('driver.name')->label(__('admin.trips.driver'))->searchable()
                ->url(fn (DriverTrip $record) => $record->driver && DriverResource::canViewAny() ? DriverResource::getUrl('edit', ['record' => $record->driver]) : null),
            TextColumn::make('started_at')->label(__('admin.trips.started'))->dateTime()->sortable(),
            TextColumn::make('completed_at')->label(__('admin.trips.completed'))->dateTime()->placeholder('—')->sortable(),
            TextColumn::make('status')->label(__('admin.fields.status'))->badge()
                ->formatStateUsing(fn ($state) => __('admin.trips.status.'.$state))->color(fn ($state) => self::statusColor($state))
                ->description(fn (DriverTrip $record) => self::attention($record))->wrap(),
            TextColumn::make('trip_orders_count')->counts('tripOrders')->label(__('admin.trips.orders')),
            TextColumn::make('delivery_distance')->label(__('admin.trips.delivery_distance'))->state(fn (DriverTrip $record) => self::km($record->deliveryMeters()))->placeholder('—'),
            TextColumn::make('return_distance')->label(__('admin.trips.return_distance'))->state(fn (DriverTrip $record) => self::km($record->payableReturnMeters()))->placeholder('—'),
            TextColumn::make('total_distance')->label(__('admin.trips.total_distance'))->state(fn (DriverTrip $record) => self::km($record->totalMeters()))->placeholder('—')->weight(FontWeight::SemiBold),
            TextColumn::make('total_amount')->label(__('admin.trips.compensation'))->placeholder('—')
                ->formatStateUsing(fn ($state, DriverTrip $record) => self::money($record, $state))
                ->description(fn (DriverTrip $record) => $record->total_amount !== null ? __('admin.trips.settlement.'.$record->settlement_status) : null),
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
                    // Business days (platform timezone), like every other report.
                    ->when($data['from'] ?? null, fn ($q, $d) => $q->where('started_at', '>=', Carbon::parse($d, PlatformSettings::timezone())->startOfDay()->utc()))
                    ->when($data['until'] ?? null, fn ($q, $d) => $q->where('started_at', '<', Carbon::parse($d, PlatformSettings::timezone())->startOfDay()->addDay()->utc()))),
            ])
            ->recordActions([ViewAction::make()])
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['driver', 'currency']))
            ->defaultSort('id', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        $entry = fn (string $name, string $label) => TextEntry::make($name)->label(__($label))->placeholder('—');

        $distance = fn (string $name, string $label, \Closure $meters) => TextEntry::make($name)->label(__($label))->placeholder('—')->state(fn (DriverTrip $record) => self::km($meters($record)));

        return $schema->components([
            Section::make(fn (DriverTrip $record) => __('admin.resources.driver_trip.singular').' #'.$record->id)->icon('heroicon-o-map')->columns(['default' => 1, 'sm' => 2, 'lg' => 4])->schema([
                $entry('driver.name', 'admin.trips.driver'),
                TextEntry::make('status')->label(__('admin.fields.status'))->badge()
                    ->formatStateUsing(fn ($state) => __('admin.trips.status.'.$state))->color(fn ($state) => self::statusColor($state))
                    ->helperText(fn (DriverTrip $record) => $record->completion ? __('admin.trips.completion.'.$record->completion) : null),
                $entry('started_at', 'admin.trips.started')->dateTime(),
                $entry('completed_at', 'admin.trips.completed')->dateTime(),
                TextEntry::make('attention')->label(__('admin.trips.attention'))->badge()->color('warning')->columnSpanFull()
                    ->state(fn (DriverTrip $record) => self::attention($record))->visible(fn (DriverTrip $record) => self::attention($record) !== null),
                TextEntry::make('override_reason')->label(__('admin.trips.override'))->columnSpanFull()
                    ->helperText(fn (DriverTrip $record) => $record->overrideBy?->name)->visible(fn (DriverTrip $record) => $record->override_reason !== null),
            ]),
            Section::make(__('admin.trips.distances'))->icon('heroicon-o-arrows-right-left')->columns(['default' => 1, 'sm' => 3])->schema([
                $distance('delivery_distance', 'admin.trips.delivery_distance', fn (DriverTrip $r) => $r->deliveryMeters()),
                $distance('return_distance', 'admin.trips.return_distance', fn (DriverTrip $r) => $r->payableReturnMeters()),
                $distance('total_distance', 'admin.trips.total_distance', fn (DriverTrip $r) => $r->totalMeters())->weight('bold'),
            ]),
            Section::make(__('admin.trips.orders_sequence'))->icon('heroicon-o-shopping-bag')->schema([
                TextEntry::make('orders_list')->hiddenLabel()->html()
                    ->state(fn (DriverTrip $record) => self::ordersHtml($record)),
            ]),
            Section::make(__('admin.trips.compensation'))->icon('heroicon-o-banknotes')->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                ->visible(fn (DriverTrip $record) => $record->total_amount !== null)->schema([
                    TextEntry::make('total_amount')->label(__('admin.trips.total'))->weight('bold')->formatStateUsing(fn ($state, DriverTrip $record) => self::money($record, $state)),
                    TextEntry::make('settlement_status')->label(__('admin.trips.settlement_status'))->badge()
                        ->formatStateUsing(fn ($state) => __('admin.trips.settlement.'.$state))->color(fn ($state) => self::settlementColor($state)),
                    TextEntry::make('payable_distance_m')->label(__('admin.trips.payable'))->placeholder('—')->formatStateUsing(fn ($state) => self::km($state))
                        ->visible(fn (DriverTrip $record) => $record->payable_distance_m !== $record->totalMeters()),
                    TextEntry::make('adjustment_amount')->label(__('admin.trips.adjustment'))->formatStateUsing(fn ($state, DriverTrip $record) => self::money($record, $state))
                        ->helperText(fn (DriverTrip $record) => $record->adjustment_reason)->visible(fn (DriverTrip $record) => $record->adjustment_reason !== null),
                    TextEntry::make('approved_at')->label(__('admin.trips.approved'))->dateTime()->helperText(fn (DriverTrip $record) => $record->approvedBy?->name)->visible(fn (DriverTrip $record) => $record->approved_at !== null),
                    TextEntry::make('settled_at')->label(__('admin.trips.settled'))->dateTime()->visible(fn (DriverTrip $record) => $record->settled_at !== null)
                        ->helperText(fn (DriverTrip $record) => implode(' · ', array_filter([$record->settledBy?->name, $record->settlement_reference]))),
                    TextEntry::make('breakdown')->label(__('admin.trips.breakdown'))->columnSpanFull()->placeholder('—')->state(fn (DriverTrip $record) => self::breakdown($record)),
                ]),
            // For troubleshooting: who handles returns or earnings opens it when needed.
            Section::make(__('admin.trips.advanced'))->icon('heroicon-o-wrench-screwdriver')->collapsed()->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                ->visible(fn () => AdminPermissions::currentAllows('trips.manage') || AdminPermissions::currentAllows('trips.settle'))->schema([
                    $entry('office_name', 'admin.trips.office'),
                    TextEntry::make('start_source')->label(__('admin.trips.start'))->formatStateUsing(fn ($state) => __('admin.trips.start_source.'.$state)),
                    TextEntry::make('return_requested_at')->label(__('admin.trips.return_requested'))->dateTime()->helperText(fn (DriverTrip $record) => $record->returnRequestedBy?->name)
                        ->visible(fn (DriverTrip $record) => $record->return_requested_at !== null),
                    TextEntry::make('return_lock_status')->label(__('admin.trips.return_lock'))->badge()->placeholder('—')
                        ->formatStateUsing(fn ($state) => __('admin.trips.lock_status.'.$state))->color(fn ($state) => $state === DriverTrip::LOCK_LOCKED ? 'success' : 'warning')
                        ->helperText(fn (DriverTrip $record) => $record->return_locked_at ? __('admin.trips.locked_at', ['time' => AdminTimezone::format($record->return_locked_at, TableDefaults::dateTimeFormat())]) : null),
                    TextEntry::make('return_origin')->label(__('admin.trips.return_origin'))->placeholder('—')
                        ->state(fn (DriverTrip $record) => $record->return_origin_lat !== null ? "{$record->return_origin_lat}, {$record->return_origin_lng}" : null),
                    TextEntry::make('returned_at')->label(__('admin.trips.returned'))->dateTime()->visible(fn (DriverTrip $record) => $record->returned_at !== null)
                        ->helperText(fn (DriverTrip $record) => $record->arrivalVerification() ? __('admin.trips.arrival_verification.'.$record->arrivalVerification()) : null),
                    TextEntry::make('distance_basis')->label(__('admin.trips.basis'))->placeholder('—')->formatStateUsing(fn ($state) => __('admin.trips.basis_values.'.$state)),
                    TextEntry::make('actual_distance_m')->label(__('admin.trips.actual'))->formatStateUsing(fn ($state) => self::km((int) $state))
                        ->helperText(fn (DriverTrip $record) => __('admin.trips.gps_segments').': '.(int) $record->gps_segments),
                    TextEntry::make('estimated_distance_m')->placeholder('—')
                        ->label(fn (DriverTrip $record) => $record->estimate_source === 'osrm' || $record->estimate_source === null ? __('admin.trips.estimated') : __('admin.trips.estimated_approx'))
                        ->formatStateUsing(fn ($state) => self::km($state)),
                    ViewEntry::make('route_map')->hiddenLabel()->view('filament.trips.route-map')->columnSpanFull(),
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
