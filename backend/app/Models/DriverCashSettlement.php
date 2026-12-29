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

    /** The driver asked, nobody owed anything: closed by the system (2027-01-01). */
    public const COMPLETION_ZERO_AUTO = 'zero_balance_auto';

    /** Nothing to hand over, closed by an administrator after a review. */
    public const COMPLETION_ZERO_REVIEWED = 'zero_balance_reviewed';

    protected $fillable = [
        'driver_id' => 'driver_id',
        'currency_id' => 'currency_id',
        'business_date' => 'business_date',
        'expected_amount' => 'expected_amount',
        'received_amount' => 'received_amount',
        'written_off_amount' => 'written_off_amount',
        'restaurant_paid_amount' => 'restaurant_paid_amount',
        'reimbursed_amount' => 'reimbursed_amount',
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
        'restaurant_paid_amount' => 'decimal:4',
        'reimbursed_amount' => 'decimal:4',
        'settled_at' => 'datetime',
        'requested_at' => 'datetime',
    ];

    /**
     * What the driver still owes: customer cash collected, minus the
     * restaurant payments the driver made for the platform (2026-12-23),
     * minus what was received or written off. Never negative.
     */
    public function getRemainingAmountAttribute(): string
    {
        $remaining = Money::of((string) $this->expected_amount)
            ->minus((string) ($this->restaurant_paid_amount ?? '0'))
            ->minus((string) ($this->received_amount ?? '0'))
            ->minus((string) ($this->written_off_amount ?? '0'));

        return Money::toStorage($remaining->isLessThan(0) ? '0' : $remaining);
    }

    /**
     * 2026-12-23: what the platform still owes the driver when the restaurant
     * payments exceed the customer cash collected (e.g. prepaid orders),
     * minus reimbursements already paid. A reimbursement of restaurant
     * payments, never a trip earning. Never negative.
     */
    public function getReimbursementDueAmountAttribute(): string
    {
        $due = Money::of((string) ($this->restaurant_paid_amount ?? '0'))
            ->minus((string) $this->expected_amount)
            ->minus((string) ($this->reimbursed_amount ?? '0'));

        return Money::toStorage($due->isLessThan(0) ? '0' : $due);
    }

    /** Neither the driver nor the platform owes anything for this day. */
    public function isBalanced(): bool
    {
        return Money::of($this->remaining_amount)->isZero() && Money::of($this->reimbursement_due_amount)->isZero();
    }

    /** The restaurant payments attached to this day. */
    public function restaurantPayments(): HasMany
    {
        return $this->hasMany(OrderRestaurantPayment::class);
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
