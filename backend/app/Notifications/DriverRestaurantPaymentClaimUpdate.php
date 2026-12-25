<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\RestaurantPaymentClaim;

/**
 * WAFFRLI (driver phase 7) — the decision on a late restaurant payment for
 * the driver who stated it (approved, rejected), and `covered` for the
 * driver who has the order now: the restaurant was already paid. Phase 7.1:
 * `on_hold` and `released` for that driver too: do not pay now / the payment
 * is possible again. No amount, no administrator, no other driver's name.
 */
class DriverRestaurantPaymentClaimUpdate extends AppNotification
{
    public function __construct(public string $kind, public ?RestaurantPaymentClaim $claim, public Order $order) {}

    public function event(): string
    {
        return 'driver.restaurant_payment_'.($this->aboutOwnClaim() ? 'claim_'.$this->kind : $this->kind);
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
            'claim_id' => $this->aboutOwnClaim() ? (int) $this->claim?->id : null,
        ];
    }

    protected function aboutOwnClaim(): bool
    {
        return ! in_array($this->kind, ['covered', 'on_hold', 'released'], true);
    }
}
