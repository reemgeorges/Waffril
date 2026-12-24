<?php

namespace App\Models;

use App\Models\Concerns\HasImageThumbnails;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * WAFFRLI (2026-10-31). Store category (restaurants, supermarkets, ...).
 */
class StoreCategory extends BaseModel
{
    use HasImageThumbnails;

    protected $fillable = [
        'name' => 'name',
        'slug' => 'slug',
        'image' => 'image',
        'sort_order' => 'sort_order',
        'is_active' => 'is_active',
    ];

    protected $translatable = ['name'];

    protected array $fileAttributes = ['image' => 'single'];

    /** 2026-12-24 (phase 5): list-card thumbnail of the image (HasImageThumbnails). */
    protected array $thumbnails = ['image' => 'image_thumb'];

    protected $casts = ['is_active' => 'boolean', 'sort_order' => 'integer'];

    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'store_store_category');
    }
}
