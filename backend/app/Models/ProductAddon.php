<?php

namespace App\Models;

use App\Exceptions\BusinessRuleException;
use App\Support\Catalog\CatalogPrice;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * WAFFRLI (2027-01-05) — one reusable add-on of a store ("extra cheese").
 * Products use it through a linked ProductOption; the quantity limit and the
 * price here are only the values such an option starts with. Changes go
 * through ProductAddonService.
 */
class ProductAddon extends BaseModel
{
    protected $fillable = [
        'store_id' => 'store_id',
        'name' => 'name',
        'max_quantity' => 'max_quantity',
        'price_currency' => 'price_currency',
        'price_amount' => 'price_amount',
        'is_active' => 'is_active',
    ];

    protected $translatable = ['name'];

    protected $casts = [
        'max_quantity' => 'integer',
        'price_amount' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        parent::booted();

        static::saving(function (self $addon) {
            $addon->price_currency = strtoupper((string) $addon->price_currency);
            if (! CatalogPrice::priceable($addon->price_currency, Store::query()->find($addon->store_id))) {
                throw new BusinessRuleException(__('admin.pricing.store_rate_required'), 422);
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /** The product options that use it (one per product). */
    public function options(): HasMany
    {
        return $this->hasMany(ProductOption::class, 'addon_id');
    }
}
