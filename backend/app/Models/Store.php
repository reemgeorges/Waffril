<?php

namespace App\Models;

use App\Models\Concerns\HasImageThumbnails;
use App\Models\Concerns\HasSearchText;
use App\Services\Plus\StorePlusDiscounts;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * WAFFRLI (2026-10-31). A store owns its catalog (products) and its
 * branches. One logo (identity) and one picture (`image`, the cover), each
 * with its own file and thumbnail (2027-01-05). Store owners have no login.
 */
class Store extends BaseModel
{
    use HasImageThumbnails, HasSearchText;

    protected $fillable = [
        'name' => 'name',
        'slug' => 'slug',
        'logo' => 'logo',
        'image' => 'image',
        'description' => 'description',
        'contact_phone' => 'contact_phone',
        'contact_whatsapp' => 'contact_whatsapp',
        'is_active' => 'is_active',
        'sort_order' => 'sort_order',
        'plus_discount_percent' => 'plus_discount_percent',
        'usd_to_syp_rate' => 'usd_to_syp_rate',
        'restaurant_discount_percent' => 'restaurant_discount_percent',
    ];

    protected $translatable = ['name', 'description'];

    protected array $fileAttributes = ['logo' => 'single', 'image' => 'single'];

    /** 2026-12-24 (phase 5): list-card thumbnails (HasImageThumbnails). */
    protected array $thumbnails = ['logo' => 'logo_thumb', 'image' => 'image_thumb'];

    protected $casts = ['is_active' => 'boolean', 'sort_order' => 'integer', 'usd_to_syp_rate' => 'decimal:12', 'restaurant_discount_percent' => 'decimal:2',
        // 2026-12-26 (phase 6): written by StoreAccountService::configure() only.
        'store_app_enabled' => 'boolean', 'default_preparation_minutes' => 'integer'];

    /** A percentage assigned through `plus_discount_percent`, written to the PLUS plan row once the store is saved. */
    protected string|int|float|null $pendingPlusPercent = null;

    protected bool $hasPendingPlusPercent = false;

    protected static function booted(): void
    {
        static::saved(function (Store $store) {
            if (! $store->hasPendingPlusPercent) {
                return;
            }
            $pending = $store->pendingPlusPercent;
            $store->hasPendingPlusPercent = false;
            $store->pendingPlusPercent = null;
            $service = app(StorePlusDiscounts::class);
            // Only a real change is written: saving a form with the unchanged value never touches other rules.
            if ((float) ($service->percentFor($store->id) ?? 0) !== (float) ($pending ?? 0)) {
                $service->set($store, $pending);
            }
        });
    }

    /**
     * WAFFRLI PLUS (2026-12-11): not a column any more. Reads and writes the
     * plan's `plus_store_discounts` row — the single source of truth shared
     * with PLUS Management (see StorePlusDiscounts).
     */
    protected function plusDiscountPercent(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->exists ? (app(StorePlusDiscounts::class)->percentFor($this->id) ?? '0') : '0',
            set: function ($value) {
                $this->pendingPlusPercent = $value;
                $this->hasPendingPlusPercent = true;

                return [];
            },
        );
    }

    /** Place in the customers' lists, 1 = first; anything below is "no place chosen" (StoreDisplayOrder). */
    protected function sortOrder(): Attribute
    {
        return Attribute::make(set: fn ($value) => is_numeric($value) && (int) $value >= 1 ? (int) $value : null);
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(StoreCategory::class, 'store_store_category');
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /** 2026-12-26 (phase 6): employees' accounts of the Store Application. */
    public function accounts(): HasMany
    {
        return $this->hasMany(StoreAccount::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function plusStoreDiscounts(): HasMany
    {
        return $this->hasMany(PlusStoreDiscount::class);
    }

    /**
     * The store's general PLUS discount for display ("5", "2.5"), or null
     * when the store has none. Granted only to active PLUS members
     * (OrderPricingService); the catalog shows it as a PLUS benefit.
     */
    public function plusDiscountPercentText(): ?string
    {
        return $this->exists ? app(StorePlusDiscounts::class)->percentFor($this->id) : null;
    }
}
