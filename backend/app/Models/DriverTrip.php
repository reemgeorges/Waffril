<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** WAFFRLI (2026-12-20) — one driver trip (see the create_driver_trips_tables migration). */
class DriverTrip extends BasePlatformModel
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_RETURNING = 'returning';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const OPEN_STATUSES = [self::STATUS_ACTIVE, self::STATUS_RETURNING];

    public const START_OFFICE = 'office';

    public const START_RECORDED = 'recorded_location';

    public const START_UNKNOWN = 'unknown';

    public const COMPLETION_RETURNED = 'returned_to_office';

    public const COMPLETION_NO_RETURN = 'ended_without_return';

    public const COMPLETION_ADMIN = 'closed_by_admin';

    public const COMPLETION_NO_ORDERS = 'no_orders';

    /** Closed by the idle sweep (no order open and no driver decision in time). */
    public const COMPLETION_AUTO = 'auto_closed';

    /**
     * 2026-12-23: completed after the driver chose "Return to office" without
     * confirming arrival (driver ended it, or the return window elapsed). The
     * locked return distance is recognized: physical arrival is not required.
     */
    public const COMPLETION_RETURN_LOCKED = 'return_locked';

    public const LOCK_LOCKED = 'locked';

    public const LOCK_PENDING = 'pending_routing';

    public const SETTLEMENT_NA = 'not_applicable';

    public const SETTLEMENT_PENDING = 'pending_review';

    public const SETTLEMENT_APPROVED = 'approved';

    public const SETTLEMENT_SETTLED = 'settled';

    protected $table = 'driver_trips';

    protected $guarded = ['id'];

    protected $casts = [
        'driver_id' => 'integer',
        'start_lat' => 'float', 'start_lng' => 'float',
        'office_lat' => 'float', 'office_lng' => 'float',
        'end_lat' => 'float', 'end_lng' => 'float',
        'started_at' => 'datetime',
        'return_required' => 'boolean',
        'return_requested_at' => 'datetime',
        'return_started_at' => 'datetime',
        'returned_at' => 'datetime',
        'completed_at' => 'datetime',
        'approved_at' => 'datetime',
        'settled_at' => 'datetime',
        'actual_distance_m' => 'integer',
        'return_actual_distance_m' => 'integer',
        'estimated_distance_m' => 'integer',
        'return_estimated_distance_m' => 'integer',
        'payable_distance_m' => 'integer',
        'return_arrival_distance_m' => 'integer',
        'return_origin_lat' => 'float', 'return_origin_lng' => 'float',
        'return_destination_lat' => 'float', 'return_destination_lng' => 'float',
        'return_origin_recorded_at' => 'datetime',
        'return_locked_distance_m' => 'integer',
        'return_locked_duration_s' => 'integer',
        'return_locked_at' => 'datetime',
        'return_lock_attempts' => 'integer',
        'return_straight_line_m' => 'integer',
        'return_lock_history' => 'array',
        'gps_segments' => 'integer',
        'stops' => 'array',
        'segments' => 'array',
        'pay_policy' => 'array',
        'earnings_breakdown' => 'array',
    ];

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN_STATUSES);
    }

    /** The locked return distance that counts (null when no return was chosen or routing is still pending). */
    public function payableReturnMeters(): ?int
    {
        return $this->return_started_at !== null && $this->return_lock_status === self::LOCK_LOCKED
            ? (int) $this->return_locked_distance_m : null;
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function tripOrders(): HasMany
    {
        return $this->hasMany(DriverTripOrder::class)->orderBy('sequence');
    }

    public function openTripOrders(): HasMany
    {
        return $this->hasMany(DriverTripOrder::class)->whereNull('outcome')->orderBy('sequence');
    }

    public function returnRequestedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'return_requested_by_admin_id')->withTrashed();
    }

    public function overrideBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'override_by_admin_id')->withTrashed();
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'approved_by_admin_id')->withTrashed();
    }

    public function settledBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'settled_by_admin_id')->withTrashed();
    }
}
