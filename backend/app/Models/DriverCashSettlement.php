<?php

namespace App\Models;

use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Daily driver cash reconciliation, one currency and business day per row. */
class DriverCashSettlement extends BasePlatformModel
{
    public const STATUS_OPEN = 'open';
    public const STATUS_SETTLED = 'settled';
    public const STATUS_DISPUTED = 'disputed'; // Historical records only.

    protected $fillable = [
        'driver_id' => 'driver_id',
        'currency_id' => 'currency_id',
        'business_date' => 'business_date',
        'expected_amount' => 'expected_amount',
        'received_amount' => 'received_amount',
        'written_off_amount' => 'written_off_amount',
        'status' => 'status',
        'settled_by_admin_id' => 'settled_by_admin_id',
        'settled_at' => 'settled_at',
        'note' => 'note',
    ];

    protected $casts = [
        'business_date' => 'date',
        'expected_amount' => 'decimal:4',
        'received_amount' => 'decimal:4',
        'written_off_amount' => 'decimal:4',
        'settled_at' => 'datetime',
    ];

    public function getRemainingAmountAttribute(): string
    {
        $remaining = Money::of((string) $this->expected_amount)
            ->minus((string) ($this->received_amount ?? '0'))
            ->minus((string) ($this->written_off_amount ?? '0'));

        return Money::toStorage($remaining->isLessThan(0) ? '0' : $remaining);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /** The underlying cash collected from customers, not remittances. */
    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(DriverCashSettlementReceipt::class);
    }

    public function settledBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'settled_by_admin_id');
    }
}
