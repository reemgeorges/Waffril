<?php

namespace App\Events\Realtime;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * WAFFRLI (2026-12-26, phase 6) — the account itself changed:
 * `session_revoked` (suspended, password reset, signed out by an
 * administrator: return to the login screen) or `account_changed` (role,
 * permissions or branches: reload the profile). The API enforces both at
 * once; this event only makes an open app react.
 */
class StoreAccountChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $accountId, public string $kind) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('store-account.'.$this->accountId)];
    }

    public function broadcastAs(): string
    {
        return 'store.account_changed';
    }

    public function broadcastWith(): array
    {
        return ['kind' => $this->kind, 'server_time' => now()->toIso8601String()];
    }
}
