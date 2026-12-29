<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2027-01-02) — the handover of one self-pickup order: its secret
 * code (encrypted at rest, shown only to the order's customer) and who
 * confirmed the handover. Written by App\Services\Order\PickupService only.
 */
class OrderPickup extends Model
{
    public const VERIFIED_BY_CODE = 'code';

    public const VERIFIED_BY_OVERRIDE = 'override';

    protected $guarded = [];

    /** Never part of an array or JSON dump of the model. */
    protected $hidden = ['code'];

    protected $casts = [
        'code' => 'encrypted',
        'failed_attempts' => 'integer',
        'locked_until' => 'datetime', 'reminded_at' => 'datetime', 'collected_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** The name of who handed the order over (dashboard only). */
    public function confirmedByName(): ?string
    {
        return match ($this->confirmed_by_type) {
            'admin' => Admin::withTrashed()->whereKey($this->confirmed_by_id)->value('name'),
            'store' => StoreAccount::query()->withoutGlobalScopes()->whereKey($this->confirmed_by_id)->value('name'),
            default => null,
        };
    }
}
