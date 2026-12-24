<?php

namespace App\Models;

use App\Models\Concerns\HasImageThumbnails;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * WAFFRLI (2026-12-23) — a store package (bundle): the store's own products
 * sold together at the package price. See StorePackageService.
 */
class StorePackage extends BaseModel
{
    use HasImageThumbnails;

    protected $table = 'store_packages';

    protected $fillable = [
        'store_id' => 'store_id',
        'name' => 'name',
        'description' => 'description',
        'image' => 'image',
        'price_currency' => 'price_currency',
        'price_amount' => 'price_amount',
        'is_active' => 'is_active',
        'sort_order' => 'sort_order',
    ];

    protected $translatable = ['name', 'description'];

    protected array $fileAttributes = ['image' => 'single'];

    /** 2026-12-24 (phase 5): list-card thumbnail of the image (HasImageThumbnails). */
    protected array $thumbnails = ['image' => 'image_thumb'];

    protected $casts = [
        'price_amount' => 'decimal:4',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function items(): HasMany
    {
        return $this->hasMany(StorePackageItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function branches(): HasMany
    {
        return $this->hasMany(StorePackageBranch::class);
    }
}
