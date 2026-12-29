<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Support\Realtime\DriverChannel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** WAFFRLI platform driver, separate authentication domain. */
class Driver extends BaseAuthModel implements HasLocalePreference
{
    public const AVAILABILITY_OFFLINE = 'offline';

    public const AVAILABILITY_AVAILABLE = 'available';

    protected $fillable = [
        'name' => 'name',
        'phone' => 'phone',
        'password' => 'password',
        'city_id' => 'city_id',
        'vehicle_type' => 'vehicle_type',
        'vehicle_plate' => 'vehicle_plate',
        'is_active' => 'is_active',
        'availability' => 'availability',
        'language' => 'language',
    ];

    protected $hidden = ['password', 'movement_epoch', 'movement_epoch_at'];

    protected $search = ['name', 'phone'];

    protected static function booted(): void
    {
        parent::booted();
        // Prevent joining GPS points across offline/online or activation transitions.
        static::saving(function (self $driver): void {
            if ($driver->isDirty(['availability', 'is_active'])) {
                $driver->movement_epoch = (string) Str::uuid();
                $driver->movement_epoch_at = now()->utc();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_lat' => 'decimal:7',
            'last_lng' => 'decimal:7',
            'last_location_at' => 'datetime',
            'movement_epoch_at' => 'datetime',
        ];
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(DriverRating::class);
    }

    /** 2026-12-20: driver trips (see App\Services\Driver\DriverTripService). */
    public function trips(): HasMany
    {
        return $this->hasMany(DriverTrip::class);
    }

    public function activeOrders(): HasMany
    {
        return $this->hasMany(Order::class)->whereIn('status', OrderStatus::onTheRoad());
    }

    public function collectedPayments(): HasMany
    {
        return $this->hasMany(OrderPayment::class, 'collected_by_driver_id');
    }

    public function cashSettlements(): HasMany
    {
        return $this->hasMany(DriverCashSettlement::class);
    }

    public function receivesBroadcastNotificationsOn(): string
    {
        return DriverChannel::name((int) $this->getKey());
    }

    public function preferredLocale(): string
    {
        return in_array($this->language, ['ar', 'en'], true) ? $this->language : config('app.locale');
    }
}
