<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2026-12-26, phase 6) — append-only operational timeline of an
 * order (App\Services\Fulfilment\FulfilmentLog). Identifiers, times and a
 * written reason only: never credentials, contacts or addresses.
 */
class OrderFulfilmentEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'meta' => 'array',
        'revision' => 'integer',
        'previous_ready_at' => 'datetime',
        'new_ready_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Fulfilment events are append-only.'));
        static::deleting(fn () => throw new \LogicException('Fulfilment events are append-only.'));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
