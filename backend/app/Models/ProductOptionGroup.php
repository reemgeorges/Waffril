<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * WAFFRLI (2026-10-31). Option group: `size` (exactly one choice), `choice`
 * (min/max selection) or `addon`.
 *
 * 2027-01-06: `addon` groups are simple optional extras. The customer takes
 * none, some or all of them, each once per product unit; min_select and
 * max_select of such a group have no effect. Read the rule from
 * minimumChoices() and maximumChoices(), never from the columns.
 */
class ProductOptionGroup extends BaseModel
{
    public const KIND_SIZE = 'size';

    public const KIND_CHOICE = 'choice';

    public const KIND_ADDON = 'addon';

    /** Stored as max_select of add-on groups, whose customers may take everything. */
    public const NO_LIMIT = 255;

    protected $fillable = [
        'product_id' => 'product_id',
        'name' => 'name',
        'kind' => 'kind',
        'min_select' => 'min_select',
        'max_select' => 'max_select',
        'sort_order' => 'sort_order',
        'is_active' => 'is_active',
    ];

    protected $translatable = ['name'];

    protected $casts = [
        'min_select' => 'integer',
        'max_select' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    public function isAddon(): bool
    {
        return $this->kind === self::KIND_ADDON;
    }

    public function minimumChoices(): int
    {
        return $this->isAddon() ? 0 : (int) $this->min_select;
    }

    /** Null: no limit. */
    public function maximumChoices(): ?int
    {
        return $this->isAddon() ? null : (int) $this->max_select;
    }

    public function allows(int $choices): bool
    {
        return $choices >= $this->minimumChoices() && ($this->maximumChoices() === null || $choices <= $this->maximumChoices());
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(ProductOption::class, 'option_group_id')->orderBy('sort_order');
    }
}
