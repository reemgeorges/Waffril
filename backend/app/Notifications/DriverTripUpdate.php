<?php

namespace App\Notifications;

use App\Models\DriverTrip;

/**
 * WAFFRLI (2026-12-20) — trip events for the driver (stored, live on
 * driver.{id}, FCM): return_requested (an admin asks the driver to return
 * to the office), trip_closed (an admin closed the trip).
 */
class DriverTripUpdate extends AppNotification
{
    public const EVENTS = ['return_requested', 'trip_closed'];

    public function __construct(public string $kind, public DriverTrip $trip) {}

    public function event(): string
    {
        return 'driver.trip_'.$this->kind;
    }

    protected function texts(): array
    {
        return [
            'title' => $this->both('notifications.driver.trip_title'),
            'body' => $this->both('notifications.driver.trip.'.$this->kind, ['office' => (string) ($this->trip->office_name ?? '')]),
        ];
    }

    protected function references(): array
    {
        return ['trip_id' => $this->trip->id];
    }
}
