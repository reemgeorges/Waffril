<?php

namespace App\Services\Fulfilment;

use App\Enums\OrderStatus;
use App\Events\Realtime\OrderPreparationChanged;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Notifications\DriverPreparationUpdate;
use App\Services\Realtime\Notify;
use App\Services\Realtime\Realtime;

/**
 * WAFFRLI (2026-12-26, phase 6) — preparation news for the driver assigned
 * NOW, and only while the order still has to be collected. A pending offer
 * is not an assignment: that driver hears nothing here.
 */
final class DriverFulfilmentNotifier
{
    public static function send(Order $order, OrderFulfilment $f, string $kind): void
    {
        if ($order->driver_id === null || $order->status !== OrderStatus::Assigned) {
            return;
        }
        $driver = Driver::query()->find($order->driver_id);
        if ($driver === null) {
            return;
        }
        Notify::send($driver, new DriverPreparationUpdate($kind, $order, $f, (int) $driver->id));
        Realtime::publish(OrderPreparationChanged::for($order, $f, $kind));
    }

    /** Live refresh only. */
    public static function changed(Order $order, OrderFulfilment $f, string $kind): void
    {
        if ($order->driver_id !== null && $order->status === OrderStatus::Assigned) {
            Realtime::publish(OrderPreparationChanged::for($order, $f, $kind));
        }
    }
}
