<?php

namespace App\Models;

use App\Exceptions\BusinessRuleException;
use App\Services\Catalog\ProductAddonService;
use App\Support\Catalog\CatalogPrice;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * WAFFRLI (2026-10-31). Per-branch price (default currency) and
 * availability of a product. `store_id` is filled from the branch and
 * the composite FKs reject any product from another store.
 */
class BranchProduct extends BasePlatformModel
{
    protected $fillable = [
        'branch_id' => 'branch_id',
        'product_id' => 'product_id',
        'store_id' => 'store_id',
        'price' => 'price',
        'price_currency' => 'price_currency',
        'price_amount' => 'price_amount',
        'is_available' => 'is_available',
    ];

    protected $casts = [
        'price' => 'decimal:4',
        'price_amount' => 'decimal:4',
        'is_available' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $row) {
            if ($row->branch_id && ! $row->store_id) {
                $row->store_id = Branch::withTrashed()->whereKey($row->branch_id)->value('store_id');
            }
        });
        // 2026-12-23: an original-currency price keeps the legacy base `price` in step
        // (informational); customers are always priced from the original currency.
        static::saving(function (self $row) {
            if ($row->price_currency !== null) {
                $row->price_currency = strtoupper((string) $row->price_currency);
                $store = Store::query()->find($row->store_id ?: Branch::withTrashed()->whereKey($row->branch_id)->value('store_id'));
                if (! CatalogPrice::priceable($row->price_currency, $store)) {
                    throw new BusinessRuleException(__('admin.pricing.store_rate_required'), 422);
                }
                $row->price = CatalogPrice::baseEquivalent($row->price_currency, $row->price_amount ?? '0', $store);
            }
        });
        // 2027-01-05: a branch that starts selling the product offers its library add-ons at their starting price.
        static::created(fn (self $row) => app(ProductAddonService::class)->price($row));
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(BranchProductOption::class);
    }
}
