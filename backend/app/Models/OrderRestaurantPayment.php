<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2026-12-23) — the driver's explicit confirmation that the
 * restaurant was paid the order's restaurant payable at pickup. One per
 * order (uq_orp_order); immutable once written; attached to the driver's
 * cash settlement day like customer cash, but accounted separately.
 */
class OrderRestaurantPayment extends Model
{
    protected $fillable = [
        'order_id', 'driver_id', 'store_id', 'branch_id', 'currency_id',
        'amount', 'operation_id', 'confirmed_at', 'driver_cash_settlement_id',
    ];

    protected $casts = [
        'amount' => 'decimal:4',
        'confirmed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(DriverCashSettlement::class, 'driver_cash_settlement_id');
    }
}
