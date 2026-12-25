<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (driver phase 7) — a late restaurant payment stated by a driver,
 * waiting for or decided by an administrator. Written only by
 * App\Services\Driver\RestaurantPaymentClaimService.
 */
class RestaurantPaymentClaim extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REJECTED];

    protected $guarded = ['*'];

    protected $casts = [
        'amount' => 'decimal:4',
        'paid_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'earlier_statements' => 'array',
    ];

    /** Rejected, and $operationId is a payment nobody has decided on: not the rejected one, nor one before it. */
    public function canBeStatedAgain(string $operationId): bool
    {
        return $this->status === self::STATUS_REJECTED
            && ! in_array(strtolower($operationId), array_map('strtolower', [$this->operation_id, ...array_column($this->earlier_statements ?? [], 'operation_id')]), true);
    }

    /** What was stated and decided, kept when the claim is opened again. */
    public function statement(): array
    {
        return [
            'operation_id' => $this->operation_id, 'amount' => (string) $this->amount, 'paid_at' => $this->paid_at?->toIso8601String(), 'driver_note' => $this->driver_note,
            'submitted_at' => $this->created_at?->toIso8601String(), 'submitted_by_admin_id' => $this->submitted_by_admin_id, 'status' => $this->status,
            'reviewed_by_admin_id' => $this->reviewed_by_admin_id, 'reviewed_at' => $this->reviewed_at?->toIso8601String(), 'review_note' => $this->review_note,
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by_admin_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'submitted_by_admin_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(OrderRestaurantPayment::class, 'order_restaurant_payment_id');
    }
}
