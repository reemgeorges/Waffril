<?php

namespace App\Filament\Pages;

use App\Enums\OrderStatus;
use App\Filament\Resources\Drivers\DriverResource;
use App\Filament\Resources\DriverTrips\DriverTripResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\City;
use App\Models\Driver;
use App\Models\DriverTrip;
use App\Models\Order;
use App\Services\Maps\RoutePlanner;
use App\Support\Auth\AdminPermissions;
use App\Support\Trips\DriverPayPolicy;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI operations map (2026-11-01; live 2026-11-03; 2026-12-16 car
 * markers, filters, selected driver, delivery routes).
 *
 * - Positions are each driver's last STORED position (drivers.last_lat/lng,
 *   last_location_at). Nothing is simulated; a position older than
 *   waffrli.driver_map.stale_after_minutes is flagged `stale` and drawn as a
 *   faded "last known" marker, never as a live one.
 * - Default view (active_only) = drivers with an assigned / picked-up order,
 *   exactly as before. With active_only off, available and offline drivers
 *   that have a stored position are listed too.
 * - Delivery state comes from the real order statuses: assigned = heading
 *   to the store, picked_up = delivering to the customer. Several active
 *   orders are listed as they are; no delivery sequence is invented.
 * - Customer delivery coordinates are only sent to admins who may view
 *   orders (orders.view); every render, refresh and route call re-checks
 *   drivers.track.
 * - Routes come from RoutePlanner (server side, cached, provider optional,
 *   straight-line fallback flagged approximate).
 * - 2026-12-20 (driver trips): a driver may carry several orders; each is
 *   listed with its own stop and the marker shows the CURRENT destination
 *   (first open order of the trip). A driver returning to the office (open
 *   trip, no order) stays on the map as "Returning to Office" with a route
 *   to the office; the office itself is drawn. A stale position never gets
 *   a driver leg (it is not live).
 */
class DriverMapPage extends Page
{
    public const STATUSES = [OrderStatus::Assigned, OrderStatus::PickedUp, OrderStatus::DriverArrived];

    /** Marker states (colours and legend in the view). */
    public const STATE_AVAILABLE = 'available';

    public const STATE_TO_STORE = 'to_store';

    public const STATE_TO_CUSTOMER = 'to_customer';

    public const STATE_OFFLINE = 'offline';

    /** 2026-12-20: open trip, no order left, heading back to the office. */
    public const STATE_RETURNING = 'returning';

    protected static string|\UnitEnum|null $navigationGroup = 'operations';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map';

    protected static ?int $navigationSort = 30;

    protected static ?string $slug = 'driver-map';

    protected string $view = 'filament.pages.driver-map';

    /** Filters (Livewire state). */
    public ?int $cityId = null;

    /** Delivery status filter: assigned | picked_up | none (no active order) | null = all. */
    public ?string $status = null;

    /** online | offline | null = all. */
    public ?string $availability = null;

    public ?int $driverId = null;

    public bool $activeOnly = true;

    public static function canAccess(): bool
    {
        return AdminPermissions::currentAllows('drivers.track');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.drivers.map');
    }

    public function getTitle(): string
    {
        return __('admin.drivers.map');
    }

    protected function ensureCanTrack(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    protected function canSeeCustomerLocation(): bool
    {
        return AdminPermissions::currentAllows('orders.view');
    }

    /** @return list<string> active statuses the status filter keeps */
    protected function activeStatuses(): array
    {
        $values = array_map(fn ($s) => $s->value, self::STATUSES);

        return in_array($this->status, $values, true) ? [$this->status] : $values;
    }

    protected function driversQuery(): Builder
    {
        $statuses = $this->activeStatuses();
        $onlyActive = ($this->activeOnly && $this->status !== 'none') || in_array($this->status, ['assigned', 'picked_up'], true);

        return Driver::query()
            ->where('is_active', true)
            ->when($this->driverId, fn ($q) => $q->whereKey($this->driverId))
            ->when($onlyActive, fn ($q) => $q->where(fn ($w) => $w->whereHas('activeOrders', fn ($o) => $o->whereIn('status', $statuses)
                ->when($this->cityId, fn ($c) => $c->where('city_id', $this->cityId)))
                // Returning to the office: open trip without an order (unless a delivery status is filtered).
                ->when($this->status === null, fn ($r) => $r->orWhereHas('trips', fn ($t) => $t->where('status', DriverTrip::STATUS_RETURNING))
                    ->when($this->cityId, fn ($c) => $c->where('city_id', $this->cityId)))))
            ->when(! $onlyActive, fn ($q) => $q->where(fn ($w) => $w->whereNotNull('last_lat')->orWhereHas('activeOrders'))
                ->when($this->status === 'none', fn ($n) => $n->whereDoesntHave('activeOrders'))
                ->when($this->cityId, fn ($c) => $c->where(fn ($w) => $w->where('city_id', $this->cityId)
                    ->orWhereHas('activeOrders', fn ($o) => $o->where('city_id', $this->cityId)))))
            ->when($this->availability === 'online', fn ($q) => $q->where('availability', '!=', Driver::AVAILABILITY_OFFLINE))
            ->when($this->availability === 'offline', fn ($q) => $q->where('availability', Driver::AVAILABILITY_OFFLINE));
    }

    /** @return list<array<string, mixed>> one entry per driver on the map */
    public function markers(): array
    {
        $this->ensureCanTrack();

        $statuses = $this->activeStatuses();
        $staleAfter = (int) config('waffrli.driver_map.stale_after_minutes', 10);
        $customer = $this->canSeeCustomerLocation();
        $orderLinks = OrderResource::canViewAny();
        $driverLinks = DriverResource::canViewAny();

        return $this->driversQuery()
            ->with([
                'city',
                'activeOrders' => fn ($q) => $q->whereIn('status', $statuses)->orderBy('assigned_at')->orderBy('id'),
                'activeOrders.branch.store',
                'trips' => fn ($q) => $q->whereIn('status', DriverTrip::OPEN_STATUSES)->with('openTripOrders'),
            ])
            ->orderBy('name')->orderBy('id')
            ->limit(max(1, (int) config('waffrli.driver_map.max_drivers', 500)))
            ->get()
            ->map(function (Driver $driver) use ($staleAfter, $customer, $orderLinks, $driverLinks) {
                $at = $driver->last_location_at ? Carbon::parse($driver->last_location_at) : null;
                $orders = $driver->activeOrders;
                $pickedUp = $orders->contains(fn (Order $o) => $o->status->isAfterPickup());
                $trip = $driver->trips->first();
                $returning = $trip !== null && $trip->status === DriverTrip::STATUS_RETURNING && $orders->isEmpty();
                // Current destination: the first open order of the trip (else the first active order).
                $sequence = $trip ? $trip->openTripOrders->pluck('sequence', 'order_id') : collect();
                $current = $orders->sortBy(fn (Order $o) => [$sequence[$o->id] ?? PHP_INT_MAX, $o->assigned_at?->getTimestamp() ?? 0, $o->id])->first();
                $state = match (true) {
                    $returning => self::STATE_RETURNING,
                    $orders->isEmpty() && $driver->availability === Driver::AVAILABILITY_OFFLINE => self::STATE_OFFLINE,
                    $orders->isEmpty() => self::STATE_AVAILABLE,
                    $pickedUp => self::STATE_TO_CUSTOMER,
                    default => self::STATE_TO_STORE,
                };

                return [
                    'id' => $driver->id,
                    'name' => $driver->name,
                    'phone' => $driver->phone,
                    'city' => $driver->city?->name,
                    'lat' => $driver->last_lat !== null ? (float) $driver->last_lat : null,
                    'lng' => $driver->last_lng !== null ? (float) $driver->last_lng : null,
                    'updated_at' => $at?->toIso8601String(),
                    'updated_human' => $at?->diffForHumans(),
                    'stale' => $at === null || $at->lt(now()->subMinutes($staleAfter)),
                    'online' => $driver->availability !== Driver::AVAILABILITY_OFFLINE,
                    'availability_label' => __('admin.driver_map.availability.'.($driver->availability === Driver::AVAILABILITY_OFFLINE ? 'offline' : 'online')),
                    'state' => $state,
                    // Kept for existing consumers: the delivery status of the marker (null without an active order).
                    'status' => $orders->isEmpty() ? null : ($pickedUp ? OrderStatus::PickedUp->value : OrderStatus::Assigned->value),
                    'url' => $driverLinks ? DriverResource::getUrl('edit', ['record' => $driver]) : null,
                    'trip' => $trip ? [
                        'id' => $trip->id, 'status' => $trip->status, 'return_required' => (bool) $trip->return_required,
                        'url' => DriverTripResource::canViewAny() ? DriverTripResource::getUrl('view', ['record' => $trip]) : null,
                    ] : null,
                    'current_destination' => $returning
                        ? ($this->point($trip->office_lat, $trip->office_lng) ?? []) + ['kind' => 'office', 'order_id' => null]
                        : ($current ? ['kind' => $current->status === OrderStatus::Assigned ? 'store' : 'customer', 'order_id' => $current->id] : null),
                    'orders' => $orders->sortBy(fn (Order $o) => [$sequence[$o->id] ?? PHP_INT_MAX, $o->id])->map(fn (Order $o) => [
                        'id' => $o->id,
                        'number' => $o->order_number,
                        'status' => $o->status->value,
                        'status_label' => $o->status->label(),
                        'branch' => $o->branch?->name,
                        'store' => $o->branch?->store?->name,
                        'pickup' => $this->point($o->branch?->lat, $o->branch?->lng),
                        'delivery' => $customer ? $this->point($o->delivery_lat, $o->delivery_lng) : null,
                        'url' => $orderLinks ? OrderResource::getUrl('view', ['record' => $o]) : null,
                    ])->values()->all(),
                ];
            })
            ->values()
            ->all();
    }

    /** @return array{lat: float, lng: float}|null */
    protected function point(mixed $lat, mixed $lng): ?array
    {
        if ($lat === null || $lng === null || ! is_numeric($lat) || ! is_numeric($lng)) {
            return null;
        }
        $lat = (float) $lat;
        $lng = (float) $lng;
        if (abs($lat) > 90 || abs($lng) > 180 || ($lat === 0.0 && $lng === 0.0)) {
            return null;
        }

        return ['lat' => $lat, 'lng' => $lng];
    }

    /**
     * Route legs for one active order, following its real status:
     * - assigned: driver → store branch (primary, blue) + store → customer (dashed preview);
     * - picked_up: driver → customer (primary, green).
     * A stale or missing driver position gives no driver leg. Finished,
     * cancelled or reassigned orders give no route.
     *
     * @return array{order_id: int, status: ?string, legs: list<array<string, mixed>>}
     */
    public function route(int $orderId): array
    {
        $this->ensureCanTrack();

        $order = Order::query()->with(['driver', 'branch'])->whereKey($orderId)
            ->whereIn('status', array_map(fn ($s) => $s->value, self::STATUSES))->whereNotNull('driver_id')->first();
        if (! $order) {
            return ['order_id' => $orderId, 'status' => null, 'legs' => []];
        }

        $planner = app(RoutePlanner::class);
        $staleAfter = (int) config('waffrli.driver_map.stale_after_minutes', 10);
        $driver = $order->driver;
        $fresh = $driver?->last_location_at && Carbon::parse($driver->last_location_at)->gte(now()->subMinutes($staleAfter));
        $from = $fresh ? $this->point($driver->last_lat, $driver->last_lng) : null;
        $pickup = $this->point($order->branch?->lat, $order->branch?->lng);
        $delivery = $this->canSeeCustomerLocation() ? $this->point($order->delivery_lat, $order->delivery_lng) : null;

        $leg = fn (string $kind, array $a, array $b) => ['kind' => $kind] + $planner->plan([$a['lat'], $a['lng']], [$b['lat'], $b['lng']]);
        $legs = [];
        if ($order->status === OrderStatus::Assigned) {
            if ($from && $pickup) {
                $legs[] = $leg('to_store', $from, $pickup);
            }
            if ($pickup && $delivery) {
                $legs[] = $leg('preview', $pickup, $delivery);
            }
        } elseif ($from && $delivery) {
            $legs[] = $leg('to_customer', $from, $delivery);
        }

        return ['order_id' => $order->id, 'status' => $order->status->value, 'legs' => $legs];
    }

    /**
     * 2026-12-20 — the route of a driver returning to the office: driver →
     * office, only from a FRESH position (a stale one is not live).
     *
     * @return array{driver_id: int, status: ?string, legs: list<array<string, mixed>>}
     */
    public function officeRoute(int $driverId): array
    {
        $this->ensureCanTrack();

        $trip = DriverTrip::query()->where('driver_id', $driverId)->where('status', DriverTrip::STATUS_RETURNING)->with('driver')->first();
        if (! $trip) {
            return ['driver_id' => $driverId, 'status' => null, 'legs' => []];
        }
        $staleAfter = (int) config('waffrli.driver_map.stale_after_minutes', 10);
        $driver = $trip->driver;
        $fresh = $driver?->last_location_at && Carbon::parse($driver->last_location_at)->gte(now()->subMinutes($staleAfter));
        $from = $fresh ? $this->point($driver->last_lat, $driver->last_lng) : null;
        $office = $this->point($trip->office_lat, $trip->office_lng);
        $legs = $from && $office ? [['kind' => 'to_office'] + app(RoutePlanner::class)->plan([$from['lat'], $from['lng']], [$office['lat'], $office['lng']])] : [];

        return ['driver_id' => $driverId, 'status' => $trip->status, 'legs' => $legs];
    }

    /** Polled from the page and called by the Reverb listener. */
    public function refreshMap(bool $fit = false): void
    {
        $this->dispatch('driver-map-updated', markers: $this->markers(), fit: $fit);
    }

    public function updatedCityId(): void
    {
        $this->refreshMap(fit: true);
    }

    public function updatedStatus(): void
    {
        $this->refreshMap(fit: true);
    }

    public function updatedAvailability(): void
    {
        $this->refreshMap(fit: true);
    }

    public function updatedActiveOnly(): void
    {
        $this->refreshMap(fit: true);
    }

    public function updatedDriverId(): void
    {
        $this->refreshMap(fit: true);
    }

    /** @return list<array{id: int, name: string, phone: ?string}> for the searchable driver picker */
    protected function driverOptions(): array
    {
        return Driver::query()->where('is_active', true)->orderBy('name')->orderBy('id')->limit(1000)
            ->get(['id', 'name', 'phone'])->map(fn (Driver $d) => ['id' => $d->id, 'name' => $d->name, 'phone' => $d->phone])->all();
    }

    protected function getViewData(): array
    {
        $labels = __('admin.driver_map');

        return [
            'markers' => $this->markers(),
            'drivers' => $this->driverOptions(),
            'cities' => City::query()->where('is_active', true)->orderBy('sort_order')->get()->mapWithKeys(fn (City $c) => [$c->id => $c->name])->all(),
            'statuses' => collect(self::STATUSES)->mapWithKeys(fn (OrderStatus $s) => [$s->value => $s->label()])->all(),
            'refreshSeconds' => max(5, (int) config('waffrli.driver_map.refresh_seconds', 30)),
            'realtime' => (bool) config('filament.broadcasting.echo'),
            'staleMinutes' => (int) config('waffrli.driver_map.stale_after_minutes', 10),
            'tileUrl' => config('waffrli.driver_map.tile_url'),
            'tileAttribution' => config('waffrli.driver_map.tile_attribution'),
            'deviationMeters' => max(30, (int) config('waffrli.routing.deviation_meters', 150)),
            'canSeeCustomer' => $this->canSeeCustomerLocation(),
            'office' => DriverPayPolicy::office(),
            'labels' => is_array($labels) ? $labels : [],
        ];
    }
}
