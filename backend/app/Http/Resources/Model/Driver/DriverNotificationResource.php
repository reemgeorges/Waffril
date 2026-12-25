<?php

namespace App\Http\Resources\Model\Driver;

use App\Http\Resources\Basic\BasicResource;
use Illuminate\Http\Request;

/** WAFFRLI driver API (2026-11-02) — a stored notification of the authenticated driver. */
class DriverNotificationResource extends BasicResource
{
    public function toArray(Request $request): array
    {
        $n = $this->resource;
        $data = (array) $n->data;
        $message = $data['message'] ?? null;

        return [
            'id' => $n->id,
            'type' => $n->type,
            'event' => $data['event'] ?? null,
            'order_id' => $data['order_id'] ?? null,
            'order_number' => $data['order_number'] ?? null,
            // 2026-12-24 (phase 5, additive): the trip of a trip notification (driver.trip_return_requested,
            // driver.trip_closed), from the stored payload; null for other and older notifications.
            'trip_id' => isset($data['trip_id']) && is_numeric($data['trip_id']) ? (int) $data['trip_id'] : null,
            // Driver phase 7.1 (additive): the claim of a restaurant payment decision; null for all others.
            'claim_id' => isset($data['claim_id']) && is_numeric($data['claim_id']) ? (int) $data['claim_id'] : null,
            'message' => is_array($message) ? ($message[app()->getLocale()] ?? reset($message)) : $message,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }
}
