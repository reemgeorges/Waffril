<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2026-12-26, phase 6) — a store employee's temporary pause of new
 * orders at one branch. While a row is open the branch's
 * `is_accepting_orders` is off because of the store; an administrator's own
 * closure has no open row, so the store can never lift it.
 */
class BranchPause extends Model
{
    public const REASONS = ['busy', 'kitchen_issue', 'staff_shortage', 'products_unavailable', 'temporarily_closed', 'other'];

    protected $fillable = [
        'branch_id', 'open_branch_marker', 'store_account_id', 'reason', 'note', 'started_at', 'ends_at', 'ended_at', 'ended_by_type', 'ended_by_id',
    ];

    protected $casts = ['started_at' => 'datetime', 'ends_at' => 'datetime', 'ended_at' => 'datetime'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(StoreAccount::class, 'store_account_id')->withTrashed();
    }
}
