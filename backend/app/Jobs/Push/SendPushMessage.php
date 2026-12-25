<?php

namespace App\Jobs\Push;

use App\Contracts\Push\PushTransport;
use App\Models\DeviceToken;
use App\Services\Notifications\MarketingDeliveryStats;
use App\Services\Push\ChannelPresence;
use App\Services\Push\DeviceTokenService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WAFFRLI (2026-11-03) — one push message to one device token.
 *
 * - Retried (config waffrli.push.tries, growing backoff) on transient errors.
 * - Deduplicated per (dedupe key, token): a retry after success or a
 *   repeated dispatch never pushes twice.
 * - Skipped while the recipient's private Reverb channel is occupied (the
 *   open app already received the broadcast) when skip_when_online is on.
 * - Unregistered tokens are deactivated. Logs carry the token row id only.
 * - Time-limited messages (optional `expires_at`, e.g. delivery offers,
 *   2026-11-10) are dropped once expired, so a late retry never pushes a
 *   stale offer.
 * - Order alerts (optional `relevant_while`, 2026-12-26) are re-checked
 *   against the order's current state before sending.
 */
class SendPushMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries;

    /** @param  array{title: string, body: string, data: array<string, string>, expires_at?: string, relevant_while?: array, tag?: string, channel?: string}  $message */
    public function __construct(
        public int $deviceTokenId,
        public array $message,
        public string $dedupeKey,
        public ?string $presenceChannel = null,
    ) {
        $this->tries = max(1, (int) config('waffrli.push.tries', 3));
        $this->onQueue(config('waffrli.push.queue', 'default'));
    }

    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(PushTransport $transport, ChannelPresence $presence, DeviceTokenService $tokens): string
    {
        $result = $this->deliver($transport, $presence, $tokens);

        // 2026-11-16: marketing pushes record their real outcome. "accepted"
        // means Firebase accepted the message for that device, not that the
        // phone displayed it.
        MarketingDeliveryStats::increment(MarketingDeliveryStats::broadcastId((array) ($this->message['data'] ?? [])), match ($result) {
            PushTransport::RESULT_SENT => 'push_accepted_count',
            PushTransport::RESULT_INVALID_TOKEN => 'push_invalid_count',
            default => 'push_skipped_count',
        });

        return $result;
    }

    /** All retries used up (or the sync run threw): counted once for marketing pushes. */
    public function failed(?Throwable $e = null): void
    {
        MarketingDeliveryStats::increment(MarketingDeliveryStats::broadcastId((array) ($this->message['data'] ?? [])), 'push_failed_count');
    }

    protected function deliver(PushTransport $transport, ChannelPresence $presence, DeviceTokenService $tokens): string
    {
        $token = DeviceToken::query()->find($this->deviceTokenId);
        // Checked again here: the session may have ended while the message waited in the queue.
        if (! $token || ! DeviceToken::query()->whereKey($token->id)->deliverable($token->tokenable_type)->exists()) {
            return 'skipped_inactive';
        }
        if (isset($this->message['expires_at']) && ! now()->lessThan(Carbon::parse($this->message['expires_at']))) {
            Log::info('push.skipped_expired', ['token_id' => $token->id, 'key' => $this->dedupeKey]);

            return 'skipped_expired';
        }
        if (isset($this->message['relevant_while']) && ! $this->isRelevant($this->message['relevant_while'])) {
            Log::info('push.skipped_stale', ['token_id' => $token->id, 'key' => $this->dedupeKey]);

            return 'skipped_stale';
        }
        if ($this->presenceChannel && config('waffrli.push.skip_when_online', true) && $presence->isOccupied($this->presenceChannel)) {
            Log::info('push.skipped_online', ['token_id' => $token->id, 'key' => $this->dedupeKey]);

            return 'skipped_online';
        }

        $lock = 'waffrli:push:sent:'.hash('sha256', $this->dedupeKey.'|'.$token->id);
        if (! Cache::add($lock, 1, now()->addDay())) {
            return 'skipped_duplicate';
        }

        try {
            $result = $transport->send($token->token, array_diff_key($this->message, ['relevant_while' => null]));
        } catch (Throwable $e) {
            Cache::forget($lock); // let the retry send it
            Log::warning('push.failed', ['token_id' => $token->id, 'transport' => $transport->name(), 'attempt' => $this->attempts(), 'error' => $e->getMessage()]);
            throw $e;
        }

        if ($result === PushTransport::RESULT_INVALID_TOKEN) {
            $tokens->deactivate($token, 'invalid_token');
            Log::info('push.token_invalidated', ['token_id' => $token->id, 'transport' => $transport->name()]);

            return $result;
        }
        DeviceToken::query()->whereKey($token->id)->update(['last_seen_at' => now()]);
        Log::info('push.sent', ['token_id' => $token->id, 'transport' => $transport->name(), 'key' => $this->dedupeKey]);

        return $result;
    }

    /**
     * 2026-12-26 (phase 6): an order alert that waited in the queue is dropped
     * when the order moved on meanwhile (confirmed, cancelled, collected) or,
     * for a driver message, belongs to another driver now.
     *
     * @param  array{order_id: int, states?: ?list<string>, driver_id?: int, order_statuses?: list<string>}  $rule
     */
    protected function isRelevant(array $rule): bool
    {
        $row = DB::table('orders')->leftJoin('order_fulfilments', 'orders.id', '=', 'order_fulfilments.order_id')
            ->where('orders.id', $rule['order_id'])->first(['order_fulfilments.state', 'orders.driver_id', 'orders.status']);

        return $row !== null
            && (($rule['states'] ?? null) === null || in_array($row->state, $rule['states'], true))
            && (! isset($rule['order_statuses']) || in_array($row->status, $rule['order_statuses'], true))
            && (! isset($rule['driver_id']) || (int) $row->driver_id === (int) $rule['driver_id']);
    }
}
