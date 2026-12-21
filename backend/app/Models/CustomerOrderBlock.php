<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2026-12-20) — a phone (and, when known, its account) blocked
 * from placing orders. Active while unblocked_at is null; rows are never
 * deleted, so they are also the block history.
 */
class CustomerOrderBlock extends BasePlatformModel
{
    protected $table = 'customer_order_blocks';

    protected $fillable = [
        'phone', 'user_id', 'reason', 'blocked_by_admin_id', 'blocked_at',
        'unblocked_at', 'unblocked_by_admin_id', 'unblock_reason',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'blocked_at' => 'datetime',
        'unblocked_at' => 'datetime',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('unblocked_at');
    }

    public function isActive(): bool
    {
        return $this->unblocked_at === null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'blocked_by_admin_id')->withTrashed();
    }

    public function unblockedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'unblocked_by_admin_id')->withTrashed();
    }
}
