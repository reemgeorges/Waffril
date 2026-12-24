<?php

namespace App\Http\Resources\Model\StoreApp;

use App\Http\Resources\Basic\BasicResource;
use Illuminate\Http\Request;

/** WAFFRLI Store Application (2026-12-26, phase 6) — a stored notification of the signed-in account. */
class StoreNotificationResource extends BasicResource
{
    public function toArray(Request $request): array
    {
        $n = $this->resource;
        $data = (array) $n->data;
        $text = fn (string $key) => is_array($data[$key] ?? null) ? ($data[$key][app()->getLocale()] ?? reset($data[$key])) : ($data[$key] ?? null);

        return [
            'id' => $n->id,
            'event' => $data['event'] ?? null,
            'event_id' => $data['event_id'] ?? null,
            'title' => $text('title'),
            'message' => $text('message'),
            'order_id' => $data['order_id'] ?? null,
            'order_number' => $data['order_number'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }
}
