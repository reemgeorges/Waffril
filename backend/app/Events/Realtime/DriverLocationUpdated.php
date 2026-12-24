<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * WAFFRLI (2026-11-03) — a driver's REAL reported position (POST
 * /api/v1/driver/location), never simulated and never stored as history.
 *
 * 2026-12-24 (phase 5, permanent business decision): customers never receive
 * the driver's live coordinates. The position goes ONLY to
 * `admin.drivers-map` (admins with drivers.track). The order channels
 * (`private-order.{id}`) stay for order.status_changed and every other order
 * event; they simply never carry `driver.location` any more. `$orderIds`
 * (the driver's current deliveries) is server-side context only: never a
 * broadcast channel and never part of the payload.
 */
class DriverLocationUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /** @param  list<int>  $orderIds */
    public function __construct(
        public int $driverId,
        public array $orderIds,
        public float $lat,
        public float $lng,
        public string $at,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('admin.drivers-map')];
    }

    public function broadcastAs(): string
    {
        return 'driver.location';
    }

    public function broadcastWith(): array
    {
        return ['driver_id' => $this->driverId, 'lat' => $this->lat, 'lng' => $this->lng, 'at' => $this->at];
    }
}
