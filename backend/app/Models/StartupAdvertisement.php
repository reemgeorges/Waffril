<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2026-12-16) — startup advertisement (one popup per app launch).
 * destination_type `store` or `product` with destination_id; the image is on
 * the public disk (replaced/deleted files are cleaned by BaseModel).
 * Order: smaller priority first, then id.
 */
class StartupAdvertisement extends BaseModel
{
    public const TYPE_STORE = 'store';

    public const TYPE_PRODUCT = 'product';

    public const TYPES = [self::TYPE_STORE, self::TYPE_PRODUCT];

    protected $table = 'startup_advertisements';

    protected $fillable = [
        'image', 'destination_type', 'destination_id',
        'is_active', 'starts_at', 'ends_at', 'priority',
    ];

    protected array $fileAttributes = ['image' => 'single'];

    protected $casts = [
        'destination_id' => 'integer',
        'is_active' => 'boolean',
        'priority' => 'integer',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'destination_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'destination_id');
    }

    /** Destination name for the admin panel (the right relation for the type). */
    public function destinationName(): ?string
    {
        return match ($this->destination_type) {
            self::TYPE_STORE => $this->store?->name,
            self::TYPE_PRODUCT => $this->product?->name,
            default => null,
        };
    }

    /** Enabled and inside its window at the current instant (stored in UTC, compared with now()). */
    public function scopePublished(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_active', true)
            ->whereIn('destination_type', self::TYPES)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    public function scopeInDisplayOrder(Builder $query): Builder
    {
        return $query->orderBy('priority')->orderBy('id');
    }
}
