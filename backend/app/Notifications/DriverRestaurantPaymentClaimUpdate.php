<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\RestaurantPaymentClaim;

/**
 * WAFFRLI (driver phase 7) — the decision on a late restaurant payment for
 * the driver who stated it (approved, rejected), and `covered` for the
 * driver who has the order now: the restaurant was already paid. No amount,
 * no administrator, no other driver's name.
 */
class DriverRestaurantPaymentClaimUpdate extends AppNotification
{
    public function __construct(public string $kind, public RestaurantPaymentClaim $claim, public Order $order) {}

    public function event(): string
    {
        return 'driver.restaurant_payment_'.($this->kind === 'covered' ? 'covered' : 'claim_'.$this->kind);
    }

    protected function texts(): array
    {
        return [
            'title' => $this->both('notifications.driver.restaurant_payment_title'),
            'body' => $this->both('notifications.driver.restaurant_payment.'.$this->kind, ['number' => $this->order->order_number]),
        ];
    }

    protected function references(): array
    {
        return [
            'order_id' => (int) $this->order->id, 'order_number' => $this->order->order_number,
            'claim_id' => $this->kind === 'covered' ? null : (int) $this->claim->id,
        ];
    }
}
