<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2026-12-26, phase 6) — a problem an administrator must deal
 * with. Opened and resolved by App\Services\Fulfilment\FulfilmentMonitor
 * from the order's actual condition; acknowledging it (or reading the bell
 * notification) never resolves it.
 */
class OperationalAlert extends Model
{
    public const URGENT = 'urgent';

    public const WARNING = 'warning';

    /** type => severity */
    public const TYPES = [
        'confirmation_timeout' => self::URGENT,
        'store_rejected' => self::URGENT,
        'store_issue' => self::URGENT,
        'app_unavailable' => self::URGENT,
        'pickup_blocked' => self::URGENT,
        'ready_without_driver' => self::URGENT,
        'driver_required' => self::WARNING,
        'preparation_overdue' => self::WARNING,
        'driver_late' => self::WARNING,
        'driver_waiting' => self::WARNING,
        'ready_waiting' => self::WARNING,
        // Self-pickup: ready, and the customer has not come.
        'pickup_uncollected' => self::WARNING,
    ];

    protected $guarded = [];

    protected $casts = ['context' => 'array', 'opened_at' => 'datetime', 'acknowledged_at' => 'datetime', 'resolved_at' => 'datetime'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function scopeUnresolved(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }
}
