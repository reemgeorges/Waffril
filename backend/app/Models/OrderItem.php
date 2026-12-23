<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * WAFFRLI (2026-10-31). Order line snapshot (order currency).
 */
class OrderItem extends BasePlatformModel
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id' => 'order_id',
        'product_id' => 'product_id',
        'branch_product_id' => 'branch_product_id',
        'product_name' => 'product_name',
        'product_image' => 'product_image',
        'base_unit_price' => 'base_unit_price',
        'options_unit_price' => 'options_unit_price',
        'unit_price' => 'unit_price',
        'quantity' => 'quantity',
        'line_subtotal' => 'line_subtotal',
        'offer_id' => 'offer_id',
        'offer_discount_amount' => 'offer_discount_amount',
        'offer_discount_type' => 'offer_discount_type',
        'offer_discount_percent' => 'offer_discount_percent',
        'line_total' => 'line_total',
        'notes' => 'notes',
        'price_snapshot' => 'price_snapshot',
        'store_package_id' => 'store_package_id',
        'offer_funded_by' => 'offer_funded_by',
        'package_snapshot' => 'package_snapshot',
        'package_stock_deducted' => 'package_stock_deducted',
    ];

    protected $casts = [
        'product_name' => 'array',
        'price_snapshot' => 'array',
        'package_snapshot' => 'array',
        'package_stock_released_at' => 'datetime',
        'base_unit_price' => 'decimal:4',
        'options_unit_price' => 'decimal:4',
        'unit_price' => 'decimal:4',
        'quantity' => 'integer',
        'line_subtotal' => 'decimal:4',
        'offer_discount_amount' => 'decimal:4',
        'offer_discount_percent' => 'decimal:4',
        'line_total' => 'decimal:4',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** 2026-12-23: the package this line sold (null for product lines). */
    public function package(): BelongsTo
    {
        return $this->belongsTo(StorePackage::class, 'store_package_id')->withTrashed();
    }

    public function isPackage(): bool
    {
        return $this->store_package_id !== null || $this->package_snapshot !== null;
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class)->withTrashed();
    }

    public function options(): HasMany
    {
        return $this->hasMany(OrderItemOption::class);
    }
}
