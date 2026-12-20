<?php

namespace App\Enums;

use App\Support\Localization\Label;

/**
 * WAFFRLI (2026-10-31) — order lifecycle. Allowed transitions are
 * enforced by App\Services\Order\OrderStateMachine.
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Assigned = 'assigned';
    case PickedUp = 'picked_up';
    // 2026-12-20: the driver is at the customer's address, delivery not yet confirmed.
    case DriverArrived = 'driver_arrived';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __('admin.order_status.'.$this->value);
    }

    /** The label the customer and driver APIs return (api_labels vocabulary). */
    public function publicLabel(?string $locale = null): string
    {
        return Label::text('admin.order_status.'.$this->value, [], $locale);
    }

    /** Admin-panel badge colour (display only): waiting, confirmed, on the road, done, cancelled. */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Accepted => 'info',
            self::Assigned, self::PickedUp, self::DriverArrived => 'transit',
            self::Delivered => 'success',
            self::Cancelled => 'danger',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Delivered, self::Cancelled], true);
    }

    /** Statuses in which an order is "active" (driver tracking, urgent queue). */
    public static function active(): array
    {
        return [self::Accepted->value, self::Assigned->value, self::PickedUp->value, self::DriverArrived->value];
    }

    /** A driver holds the order: assigned, picked up, or arrived at the customer (values). */
    public static function onTheRoad(): array
    {
        return [self::Assigned->value, self::PickedUp->value, self::DriverArrived->value];
    }

    /** The same, as cases. */
    public static function onTheRoadCases(): array
    {
        return [self::Assigned, self::PickedUp, self::DriverArrived];
    }

    /** After pickup: the food is with the driver (picked up or arrived). */
    public function isAfterPickup(): bool
    {
        return in_array($this, [self::PickedUp, self::DriverArrived], true);
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $s) => [$s->value => $s->label()])->all();
    }
}
