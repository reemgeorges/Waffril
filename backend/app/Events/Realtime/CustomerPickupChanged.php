<?php

namespace App\Events\Realtime;

use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Services\Order\PickupService;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * WAFFRLI (2027-01-02) — a self-pickup order became ready or its expected
 * time changed. To the order's own customer only (order.{id}, user.{id});
 * never the pickup code. Status changes keep using `order.status_changed`.
 */
class CustomerPickupChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $userId, public array $payload) {}

    public static function for(Order $order, OrderFulfilment $f): self
    {
        $stage = PickupService::stage($order);

        return new self((int) $order->user_id, [
            'order_id' => (int) $order->id, 'order_number' => (string) $order->order_number, 'fulfillment_method' => (string) $order->fulfillment_method,
            'stage' => $stage,
            'stage_labels' => ['ar' => __('fulfilment.customer_pickup.stages.'.$stage, [], 'ar'), 'en' => __('fulfilment.customer_pickup.stages.'.$stage, [], 'en')],
            'revision' => (int) $f->revision,
            'expected_ready_at' => $f->current_ready_at?->toIso8601String(),
            'ready_at' => $f->ready_at?->toIso8601String(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('order.'.$this->payload['order_id']), new PrivateChannel('user.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'order.pickup_changed';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
