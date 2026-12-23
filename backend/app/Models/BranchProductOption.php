<?php

namespace App\Models;

use App\Exceptions\BusinessRuleException;
use App\Support\Catalog\CatalogPrice;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2026-10-31). Per-branch price delta (>= 0, default currency)
 * and availability of a product option. No row = not offered there.
 */
class BranchProductOption extends BasePlatformModel
{
    protected $fillable = [
        'branch_product_id' => 'branch_product_id',
        'product_id' => 'product_id',
        'product_option_id' => 'product_option_id',
        'price_delta' => 'price_delta',
        'price_delta_currency' => 'price_delta_currency',
        'price_delta_amount' => 'price_delta_amount',
        'is_available' => 'is_available',
    ];

    protected $casts = [
        'price_delta' => 'decimal:4',
        'price_delta_amount' => 'decimal:4',
        'is_available' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $row) {
            if ($row->branch_product_id && ! $row->product_id) {
                $row->product_id = BranchProduct::query()->whereKey($row->branch_product_id)->value('product_id');
            }
        });
        // 2026-12-23: original-currency option price (same rules as the product price).
        static::saving(function (self $row) {
            if ($row->price_delta_currency !== null) {
                $row->price_delta_currency = strtoupper((string) $row->price_delta_currency);
                $store = Store::query()->find(BranchProduct::query()->whereKey($row->branch_product_id)->value('store_id'));
                if (! CatalogPrice::priceable($row->price_delta_currency, $store)) {
                    throw new BusinessRuleException(__('admin.pricing.store_rate_required'), 422);
                }
                $row->price_delta = CatalogPrice::baseEquivalent($row->price_delta_currency, $row->price_delta_amount ?? '0', $store);
            }
        });
    }

    public function branchProduct(): BelongsTo
    {
        return $this->belongsTo(BranchProduct::class);
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(ProductOption::class, 'product_option_id');
    }
}
