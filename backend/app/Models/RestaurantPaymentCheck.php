<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (driver phase 7.1) — an order was taken from a driver who may
 * already have paid the restaurant. Written only by
 * App\Services\Driver\RestaurantPaymentHoldService.
 */
class RestaurantPaymentCheck extends Model
{
    /** Nobody knows yet: the next driver must not pay. */
    public const STATUS_OPEN = 'open';

    /** The operations team found that this driver did not pay. */
    public const STATUS_CLEARED = 'cleared';

    /** Answered by a claim of this driver; the claim decides from here. */
    public const STATUS_CLAIMED = 'claimed';

    protected $guarded = ['*'];

    protected $casts = ['opened_at' => 'datetime', 'cleared_at' => 'datetime'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class)->withTrashed();
    }
}
