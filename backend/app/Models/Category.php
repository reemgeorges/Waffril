<?php

namespace App\Models;

use App\Exceptions\BusinessRuleException;
use App\Models\Concerns\HasImageThumbnails;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Global product-category tree.
 *
 * WAFFRLI (2026-10-31): name/description became translatable JSON (see
 * 2026_10_31_110200_rework_categories_for_product_catalog), image became
 * optional, parent_id/sort_order added, and products relate through the
 * product_category pivot (a product may have several categories).
 */
class Category extends BaseModel
{
    use HasImageThumbnails;

    protected $fillable = [
        'name' => 'name',
        'slug' => 'slug',
        'image' => 'image',
        'description' => 'description',
        // Phase 1 (2026-10-25): is_active added by the additive migration
        // database/migrations/2026_10_25_120000_add_lifecycle_columns_to_users_tests_categories_tables.php
        'is_active' => 'is_active',
        'parent_id' => 'parent_id',
        'sort_order' => 'sort_order',
    ];

    protected $translatable = ['name', 'description'];

    protected array $fileAttributes = ['image' => 'single'];

    /** 2026-12-24 (phase 5): list-card thumbnail of the image (HasImageThumbnails). */
    protected array $thumbnails = ['image' => 'image_thumb'];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * MySQL 8 cannot CHECK parent_id <> id (id is AUTO_INCREMENT), so the
     * tree is guarded here: a category may not be its own ancestor.
     */
    protected static function booted(): void
    {
        static::saving(function (Category $category) {
            $parentId = $category->parent_id;
            if ($parentId === null || ! $category->exists) {
                return;
            }

            $seen = [];
            while ($parentId !== null && ! isset($seen[$parentId])) {
                if ((int) $parentId === (int) $category->getKey()) {
                    throw new BusinessRuleException(__('admin.errors.category_cycle'));
                }
                $seen[$parentId] = true;
                $parentId = static::withTrashed()->whereKey($parentId)->value('parent_id');
            }
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_category');
    }
}
