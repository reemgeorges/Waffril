<?php

namespace App\Events\Realtime;

use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Support\Realtime\DriverChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * WAFFRLI (2026-12-26, phase 6) — preparation of an order changed; to the
 * assigned driver's own channel only. Never on order.{id} or user.{id}:
 * customers must not see preparation details.
 */
class OrderPreparationChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $driverId, public array $payload) {}

    public static function for(Order $order, OrderFulfilment $f, string $kind): self
    {
        return new self((int) $order->driver_id, [
            'kind' => $kind,
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'state' => $f->state->value,
            'revision' => (int) $f->revision,
            'readiness_tracked' => $f->isStoreManaged(),
            'expected_ready_at' => $f->driverReadyAt()?->toIso8601String(),
            'estimated_ready_at' => $f->current_ready_at?->toIso8601String(),
            'pickup_authorized_at' => $f->pickup_authorized_at?->toIso8601String(),
            'ready_at' => $f->ready_at?->toIso8601String(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel(DriverChannel::name($this->driverId))];
    }

    public function broadcastAs(): string
    {
        return 'order.preparation_changed';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
