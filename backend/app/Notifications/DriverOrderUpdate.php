<?php

namespace App\Notifications;

use App\Models\Order;

/**
 * WAFFRLI driver API (2026-11-02) — tells a driver that one of their
 * deliveries changed (assigned, unassigned, cancelled).
 * 2026-11-03: stored + live on driver.{id} + FCM push (AppNotification).
 * The stored shape is unchanged (event = assigned|unassigned|cancelled,
 * type driver.order_{event}).
 */
class DriverOrderUpdate extends AppNotification
{
    public const EVENTS = ['assigned', 'unassigned', 'cancelled'];

    public function __construct(public string $event, public Order $order) {}

    public function event(): string
    {
        return 'driver.order_'.$this->event;
    }

    public function toArray(object $notifiable): array
    {
        return ['event' => $this->event] + parent::toArray($notifiable);
    }

    protected function texts(): array
    {
        return [
            'title' => $this->both('notifications.driver.order_title'),
            'body' => $this->both('notifications.driver.order.'.$this->event, ['number' => $this->order->order_number]),
        ];
    }

    /**
     * One notification per order in the phone's drawer (driver phase 7): a cancellation or a reassignment
     * replaces the order's earlier assignment and preparation notifications, even with the app closed.
     */
    public static function tag(int $orderId): string
    {
        return 'order-'.$orderId;
    }

    public function toPush(object $notifiable): array
    {
        return parent::toPush($notifiable) + ['tag' => self::tag((int) $this->order->id)]
            // An assignment that waited in the queue is not announced once the order moved on.
            + ($this->event === 'assigned' ? ['relevant_while' => ['order_id' => (int) $this->order->id, 'driver_id' => (int) $notifiable->getKey(), 'order_statuses' => ['assigned']]] : []);
    }

    protected function references(): array
    {
        return ['order_id' => $this->order->id, 'order_number' => $this->order->order_number];
    }
}
