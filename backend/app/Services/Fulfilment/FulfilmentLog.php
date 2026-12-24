<?php

namespace App\Services\Fulfilment;

use App\Enums\FulfilmentState;
use App\Models\OrderFulfilment;
use App\Models\OrderFulfilmentEvent;
use App\Support\Fulfilment\Actor;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

/**
 * WAFFRLI (2026-12-26, phase 6) — the operational audit trail: one
 * append-only row per event, written in the transaction that made the
 * change, plus a structured log line. Identifiers and a written reason
 * only; no credentials, contacts, addresses or amounts.
 */
final class FulfilmentLog
{
    /**
     * @param  array{from?: ?FulfilmentState, reason?: ?string, previous_ready_at?: mixed, new_ready_at?: mixed, driver_id?: ?int, operation_id?: ?string, meta?: ?array}  $details
     */
    public static function record(OrderFulfilment $f, string $type, Actor $actor, array $details = []): OrderFulfilmentEvent
    {
        $event = OrderFulfilmentEvent::query()->create([
            'order_id' => $f->order_id, 'store_id' => $f->store_id, 'branch_id' => $f->branch_id,
            'type' => $type,
            'from_state' => ($details['from'] ?? null)?->value,
            'to_state' => $f->state->value,
            'revision' => $f->revision,
            'actor_type' => $actor->type, 'actor_id' => $actor->id,
            'driver_id' => $details['driver_id'] ?? null,
            'reason' => isset($details['reason']) && trim((string) $details['reason']) !== '' ? mb_substr(trim((string) $details['reason']), 0, 500) : null,
            'previous_ready_at' => $details['previous_ready_at'] ?? null,
            'new_ready_at' => $details['new_ready_at'] ?? null,
            'operation_id' => $details['operation_id'] ?? null,
            'correlation_id' => self::correlationId(),
            'meta' => $details['meta'] ?? null,
        ]);
        Log::info('fulfilment.'.$type, [
            'order_id' => $f->order_id, 'store_id' => $f->store_id, 'branch_id' => $f->branch_id, 'state' => $f->state->value,
            'revision' => $f->revision, 'actor' => $actor->type.($actor->id !== null ? ':'.$actor->id : ''),
        ]);

        return $event;
    }

    private static function correlationId(): ?string
    {
        $id = Context::get('request_id') ?? request()?->headers->get('X-Request-Id');

        return is_string($id) && $id !== '' ? mb_substr($id, 0, 64) : null;
    }
}
