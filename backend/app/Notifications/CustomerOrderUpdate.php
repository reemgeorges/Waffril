<?php

namespace App\Notifications;

use App\Models\Order;

/**
 * WAFFRLI (2026-11-03) — order events for the customer (stored, live on
 * user.{id}, FCM). Identifiers only; the app re-reads the order.
 */
class CustomerOrderUpdate extends AppNotification
{
    /** Order events a customer is told about (texts: lang/{ar,en}/notifications.php). */
    public const KINDS = ['accepted', 'assigned', 'picked_up', 'driver_arrived', 'delivered', 'cancelled', 'cancellation_rejected', 'refunded',
        // 2027-01-02: self-pickup orders only.
        'ready_for_pickup', 'pickup_time_changed', 'pickup_reminder', 'collected'];

    public function __construct(public string $kind, public Order $order) {}

    public function event(): string
    {
        return 'order.'.$this->kind;
    }

    protected function texts(): array
    {
        $number = ['number' => $this->order->order_number];
        // A self-pickup order has its own words: nothing is on its way to the customer.
        $body = 'notifications.customer.'.($this->order->isPickup() && trans()->has('notifications.customer.pickup.'.$this->kind) ? 'pickup' : 'order').'.'.$this->kind;
        $store = $this->order->branch?->store;
        // The restaurant's name in the language of the sentence.
        $text = fn (string $lang) => __($body, $number + ['branch' => (string) ($store?->getTranslation('name', $lang) ?? '')], $lang);

        return [
            // 2026-12-20: the arrival has its own title ("Driver Arrived" / «وصل السائق»).
            'title' => $this->both($this->kind === 'driver_arrived' ? 'notifications.customer.driver_arrived_title' : 'notifications.customer.order_title', $number),
            'body' => ['ar' => $text('ar'), 'en' => $text('en')],
        ];
    }

    protected function references(): array
    {
        return ['order_id' => $this->order->id, 'order_number' => $this->order->order_number, 'fulfillment_method' => (string) $this->order->fulfillment_method];
    }
}
