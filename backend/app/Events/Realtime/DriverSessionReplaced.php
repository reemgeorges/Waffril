<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * WAFFRLI (2026-12-29) — tells the device that was signed out to return to the
 * login screen. Sent to the channels of the ENDED sessions only; the API
 * refuses that device whether or not this arrives.
 */
class DriverSessionReplaced implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /** @param  list<string>  $channels */
    public function __construct(public array $channels) {}

    public function broadcastOn(): array
    {
        return array_map(fn (string $name) => new PrivateChannel($name), $this->channels);
    }

    public function broadcastAs(): string
    {
        return 'driver.session_replaced';
    }

    public function broadcastWith(): array
    {
        return ['error_code' => 'driver_session_replaced', 'server_time' => now()->toIso8601String()];
    }
}
