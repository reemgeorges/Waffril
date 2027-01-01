<?php

namespace App\Events\Realtime;

use App\Models\Order;
use App\Models\OrderFulfilment;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * WAFFRLI (2027-01-04) — packing marks of an order changed. Same audience as
 * StoreOrderChanged; identifiers and marks only. `version` grows by one per
 * event: a gap means a missed event, so the app reads the order again.
 *
 * The connection named in the request's X-Socket-ID does not get its own
 * change back. A malformed id is ignored: the broadcaster would refuse it and
 * the other devices would then miss the change.
 */
class StoreOrderPacked implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /** @param list<int> $accountIds */
    public function __construct(public array $accountIds, public array $payload)
    {
        $this->socket = preg_match('/\A\d+\.\d+\z/', (string) request()?->header('X-Socket-ID')) === 1 ? request()->header('X-Socket-ID') : null;
    }

    /**
     * @param  array<int, int|string>  $accountIds
     * @param  list<array{item_id: int, index: ?int, packed: bool}>  $lines  the changed lines only
     */
    public static function for(Order $order, OrderFulfilment $f, array $lines, array $accountIds): self
    {
        return new self(array_map('intval', array_values($accountIds)), [
            'order_id' => (int) $order->id,
            'branch_id' => (int) $f->branch_id,
            'version' => (int) $f->packing_version,
            'lines' => $lines,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    public function broadcastOn(): array
    {
        return array_map(fn (int $id) => new PrivateChannel('store-account.'.$id), $this->accountIds);
    }

    public function broadcastAs(): string
    {
        return 'store.order_packed';
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
