<?php

namespace App\Events\Realtime;

use App\Models\Order;
use App\Models\OrderFulfilment;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * WAFFRLI (2026-12-26, phase 6) — an application order changed. Sent to the
 * private channel of every account authorized for the branch at that moment
 * (store-account.{id}); identifiers, state, revision and times only. The
 * app re-reads the order; an event with an older `revision` is ignored.
 */
class StoreOrderChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /** @param list<int> $accountIds */
    public function __construct(public array $accountIds, public array $payload) {}

    /** @param array<int, int|string> $accountIds */
    public static function for(Order $order, OrderFulfilment $f, string $kind, array $accountIds): self
    {
        return new self(array_map('intval', array_values($accountIds)), [
            'kind' => $kind,
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'fulfillment_method' => (string) $order->fulfillment_method,
            'branch_id' => (int) $f->branch_id,
            'state' => $f->state->value,
            'revision' => (int) $f->revision,
            'confirmation_deadline_at' => $f->confirmation_deadline_at?->toIso8601String(),
            'expected_ready_at' => $f->current_ready_at?->toIso8601String(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function broadcastOn(): array
    {
        return array_map(fn (int $id) => new PrivateChannel('store-account.'.$id), $this->accountIds);
    }

    public function broadcastAs(): string
    {
        return 'store.order_changed';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
