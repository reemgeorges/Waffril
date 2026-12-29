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

    /** The driver's position confirmed the arrival at the office. */
    public const ARRIVAL_GPS_VERIFIED = 'gps_verified';

    /** Arrival accepted without a usable position: an administrator reviews it. */
    public const ARRIVAL_ADMIN_REVIEW = 'admin_review';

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

    /**
     * 2026-12-30 — the recorded delivery distance: validated GPS metres before the return, or the road
     * estimate when the pay policy of this trip used it. Null when neither exists (nothing is invented).
     */
    public function deliveryMeters(): ?int
    {
        if ($this->distance_basis === 'estimated') {
            return $this->estimated_distance_m;
        }
        $gps = max(0, (int) $this->actual_distance_m - (int) $this->return_actual_distance_m);

        return $gps > 0 || $this->gps_segments > 0 ? $gps : null;
    }

    /** The return was chosen but its road distance is not known (routing unavailable, or a trip from before 2026-12-23). */
    public function returnDistanceMissing(): bool
    {
        return $this->return_started_at !== null && $this->return_lock_status !== self::LOCK_LOCKED;
    }

    /** Recorded delivery + locked return; null when nothing is recorded. */
    public function totalMeters(): ?int
    {
        $parts = array_filter([$this->deliveryMeters(), $this->payableReturnMeters()], fn ($m) => $m !== null);

        return $parts === [] ? null : array_sum($parts);
    }

    /**
     * How the confirmed arrival at the office was checked (null = the driver never confirmed an
     * arrival). Read from the stored arrival: the distance is saved only when a position passed the
     * radius check, so the answer is the same after an app restart and for older trips.
     */
    public function arrivalVerification(): ?string
    {
        return match (true) {
            $this->returned_at === null => null,
            $this->return_arrival_distance_m !== null => self::ARRIVAL_GPS_VERIFIED,
            default => self::ARRIVAL_ADMIN_REVIEW,
        };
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
