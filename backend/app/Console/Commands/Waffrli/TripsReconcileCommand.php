<?php

namespace App\Console\Commands\Waffrli;

use App\Enums\OrderStatus;
use App\Models\DriverTrip;
use App\Models\DriverTripOrder;
use App\Models\Order;
use App\Services\Driver\DriverTripService;
use Illuminate\Console\Command;

/**
 * WAFFRLI (2026-12-24, phase 5) — diagnoses order ↔ driver-trip
 * inconsistencies. Read-only by default. With --apply it only re-attaches
 * ACTIVE orders (assigned / picked up / arrived) that have no open trip
 * link; it never edits delivered, cancelled, completed or settled trips,
 * distances or earnings (those are reported for an administrator to decide).
 *
 *   php artisan waffrli:trips-reconcile
 *   php artisan waffrli:trips-reconcile --apply
 */
class TripsReconcileCommand extends Command
{
    protected $signature = 'waffrli:trips-reconcile {--apply : Re-attach active orders that lost their trip link (default: report only)}';

    protected $description = 'Report (and optionally repair) orders and driver trips that are out of step';

    public function handle(DriverTripService $trips): int
    {
        $active = Order::query()->whereNotNull('driver_id')->whereIn('status', OrderStatus::onTheRoad())->orderBy('id')->get(['id', 'order_number', 'driver_id', 'status']);
        $unlinked = $active->reject(fn (Order $order) => $trips->isLinked($order))->values();

        $deliveredUnlinked = Order::query()->whereNotNull('driver_id')->where('status', OrderStatus::Delivered->value)
            ->where('delivered_at', '>=', now()->subDays(30))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('driver_trip_orders')->whereColumn('driver_trip_orders.order_id', 'orders.id'))
            ->orderBy('id')->limit(200)->get(['id', 'order_number', 'driver_id', 'delivered_at']);

        $multipleOpen = DriverTrip::query()->whereIn('status', DriverTrip::OPEN_STATUSES)
            ->selectRaw('driver_id, COUNT(*) as open_trips')->groupBy('driver_id')->havingRaw('COUNT(*) > 1')->get();

        $openLinksOnClosedOrders = DriverTripOrder::query()->whereNull('detached_at')
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Cancelled->value))
            ->count();

        $this->line('Active orders without an open trip link: '.$unlinked->count());
        foreach ($unlinked as $order) {
            $this->line("  - order {$order->order_number} (#{$order->id}), driver #{$order->driver_id}, {$order->status->value}");
        }
        $this->line('Delivered orders (last 30 days) never linked to a trip: '.$deliveredUnlinked->count().' — report only: no distance or earnings are invented');
        foreach ($deliveredUnlinked as $order) {
            $this->line("  - order {$order->order_number} (#{$order->id}), driver #{$order->driver_id}, delivered {$order->delivered_at?->toIso8601String()}");
        }
        $this->line('Drivers with more than one open trip: '.$multipleOpen->count());
        foreach ($multipleOpen as $row) {
            $this->line("  - driver #{$row->driver_id}: {$row->open_trips} open trips");
        }
        $this->line('Cancelled orders still open in a trip: '.$openLinksOnClosedOrders);

        if (! $this->option('apply')) {
            $this->info('Report only. Nothing was changed. Use --apply to re-attach the active orders listed above.');

            return self::SUCCESS;
        }
        $fixed = 0;
        foreach ($unlinked as $order) {
            try {
                $fixed += $trips->reattach($order) ? 1 : 0;
            } catch (\Throwable $e) {
                report($e);
                $this->warn("  order #{$order->id}: {$e->getMessage()}");
            }
        }
        $this->info("Re-attached {$fixed} active order(s). Delivered or settled history was not changed.");

        return self::SUCCESS;
    }
}
