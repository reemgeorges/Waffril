<?php

namespace App\Events\Realtime;

use App\Models\Order;
use App\Support\Localization\Label;
use App\Support\Realtime\DriverChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * WAFFRLI (2026-11-03) — an order changed status (or driver). Published by
 * OrderStateMachine for EVERY transition, to:
 *   order.{id}               the customer's live order screen
 *   user.{customer}          the customer's order lists
 *   driver.{current|prev}    the delivering driver; a previous driver learns
 *                            that the delivery was taken away
 *   admin.orders             operations dashboards
 * The payload carries identifiers and the new state only — no addresses,
 * phone numbers, amounts or positions; clients re-fetch details over the
 * authenticated API.
 */
class OrderStatusChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public int $orderId,
        public string $orderNumber,
        public int $userId,
        public string $from,
        public string $to,
        public ?int $driverId,
        public ?int $previousDriverId,
        public string $at,
        public string $fulfillmentMethod = Order::METHOD_DELIVERY,
    ) {}

    public static function fromTransition(Order $order, string $from, ?int $previousDriverId): self
    {
        return new self(
            (int) $order->id, (string) $order->order_number, (int) $order->user_id, $from, $order->status->value,
            $order->driver_id !== null ? (int) $order->driver_id : null, $previousDriverId, now()->toIso8601String(),
            (string) $order->fulfillment_method,
        );
    }

    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('order.'.$this->orderId),
            new PrivateChannel('user.'.$this->userId),
            new PrivateChannel('admin.orders'),
        ];
        foreach (array_unique(array_filter([$this->driverId, $this->previousDriverId])) as $driverId) {
            $channels[] = new PrivateChannel(DriverChannel::name((int) $driverId));
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'order.status_changed';
    }

    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->orderId,
            'order_number' => $this->orderNumber,
            'from' => $this->from,
            'status' => $this->to,
            // Display text in both languages (one channel can have AR and EN listeners);
            // `status` stays the stable machine value.
            'fulfillment_method' => $this->fulfillmentMethod,
            'status_labels' => $this->fulfillmentMethod === Order::METHOD_PICKUP && $this->to === 'delivered'
                ? ['ar' => __('fulfilment.customer_pickup.stages.collected', [], 'ar'), 'en' => __('fulfilment.customer_pickup.stages.collected', [], 'en')] : ['ar' => Label::text('admin.order_status.'.$this->to, [], 'ar'), 'en' => Label::text('admin.order_status.'.$this->to, [], 'en')],
            'driver_changed' => $this->driverId !== $this->previousDriverId,
            'tracking' => in_array($this->to, ['assigned', 'picked_up', 'driver_arrived'], true) && $this->driverId !== null,
            'at' => $this->at,
        ];
    }
}
