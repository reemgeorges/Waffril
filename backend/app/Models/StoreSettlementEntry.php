<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2027-01-02) — one line of the account between the platform and a
 * restaurant for orders without a driver. Append-only: only the settlement
 * that closes it is written later. `amount` is signed: positive = the
 * platform owes the restaurant, negative = the restaurant owes the platform.
 */
class StoreSettlementEntry extends Model
{
    public const TYPE_PICKUP_SALE = 'pickup_sale';

    public const TYPE_ADJUSTMENT = 'adjustment';

    protected $guarded = [];

    protected $casts = ['restaurant_payable' => 'decimal:4', 'customer_cash' => 'decimal:4', 'amount' => 'decimal:4'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(StoreSettlement::class, 'store_settlement_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id')->withTrashed();
    }
}
