<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** WAFFRLI (2026-12-20) — an order carried in a driver trip; each keeps its own status and times. */
class DriverTripOrder extends BasePlatformModel
{
    public const OUTCOME_DELIVERED = 'delivered';

    public const OUTCOME_CANCELLED = 'cancelled';

    public const OUTCOME_REASSIGNED = 'reassigned';

    protected $table = 'driver_trip_orders';

    protected $guarded = ['id'];

    protected $casts = [
        'driver_trip_id' => 'integer',
        'order_id' => 'integer',
        'sequence' => 'integer',
        'attached_at' => 'datetime',
        'picked_up_at' => 'datetime',
        'arrived_at' => 'datetime',
        'delivered_at' => 'datetime',
        'detached_at' => 'datetime',
    ];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(DriverTrip::class, 'driver_trip_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
