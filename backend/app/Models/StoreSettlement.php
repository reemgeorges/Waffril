<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** WAFFRLI (2027-01-02) — a closed account with a restaurant: the entries it covers and the amount that changed hands. */
class StoreSettlement extends Model
{
    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:4', 'entries_count' => 'integer', 'settled_at' => 'datetime'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(StoreSettlementEntry::class);
    }

    public function settledBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'settled_by_admin_id')->withTrashed();
    }
}
