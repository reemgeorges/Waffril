<?php

namespace App\Models;

use App\Models\Concerns\HasSearchText;
use App\Services\StoreApp\BranchPauseService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * WAFFRLI (2026-10-31). A store branch in one city. Delivery fees and
 * coverage are platform-wide rules, never branch settings.
 */
class Branch extends BaseModel
{
    use HasSearchText;

    protected $fillable = [
        'store_id' => 'store_id',
        'city_id' => 'city_id',
        'name' => 'name',
        'address' => 'address',
        'lat' => 'lat',
        'lng' => 'lng',
        'phone' => 'phone',
        'min_order_amount' => 'min_order_amount',
        'is_active' => 'is_active',
        'is_accepting_orders' => 'is_accepting_orders',
        // 2027-01-02: how the branch hands orders over; pickup is off until an administrator turns it on.
        'delivery_enabled' => 'delivery_enabled',
        'pickup_enabled' => 'pickup_enabled',
        'default_preparation_minutes' => 'default_preparation_minutes',
    ];

    protected $translatable = ['name', 'address'];

    protected $casts = [
        'lat' => 'decimal:7',
        'lng' => 'decimal:7',
        'min_order_amount' => 'decimal:4',
        'is_active' => 'boolean',
        'is_accepting_orders' => 'boolean',
        'delivery_enabled' => 'boolean',
        'pickup_enabled' => 'boolean',
        // 2026-12-26 (phase 6): written by StoreAccountService::configure() only.
        'store_app_enabled' => 'boolean',
        'default_preparation_minutes' => 'integer',
    ];

    protected static function booted(): void
    {
        // 2026-12-26 (phase 6): the store's own pause is written without model events
        // (BranchPauseService); any other change of the flag is an administrator's decision, which
        // replaces an open store pause and is shown in the store app at once.
        static::updated(function (self $branch) {
            if ($branch->wasChanged(['is_accepting_orders', 'is_active'])) {
                $pauses = app(BranchPauseService::class);
                if ($branch->wasChanged('is_accepting_orders')) {
                    $pauses->endByAdmin((int) $branch->id, auth('admin_web')->id());
                }
                $pauses->announce($branch);
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** The store as an existing order shows it: still named after it was removed from the catalog. */
    public function storeOfRecord(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id')->withTrashed();
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function openingHours(): HasMany
    {
        return $this->hasMany(BranchOpeningHour::class)->orderBy('day_of_week')->orderBy('opens_at');
    }

    public function hourExceptions(): HasMany
    {
        return $this->hasMany(BranchHourException::class)->orderByDesc('starts_at');
    }

    public function branchProducts(): HasMany
    {
        return $this->hasMany(BranchProduct::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'branch_products')
            ->withPivot(['id', 'price', 'is_available'])->withTimestamps();
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** 2026-12-26 (phase 6): the store employee's pause in force, if any. */
    public function activePause(): HasOne
    {
        return $this->hasOne(BranchPause::class)->whereNotNull('open_branch_marker');
    }
}
