<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product included in a store package (same store), with a fixed option configuration. */
class StorePackageItem extends Model
{
    protected $fillable = ['store_package_id', 'product_id', 'quantity', 'is_free', 'options', 'sort_order'];

    protected $casts = ['quantity' => 'integer', 'is_free' => 'boolean', 'options' => 'array', 'sort_order' => 'integer'];

    public function package(): BelongsTo
    {
        return $this->belongsTo(StorePackage::class, 'store_package_id')->withTrashed();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** @return array<int, int> product_option_id => quantity */
    public function optionMap(): array
    {
        $map = [];
        foreach ((array) ($this->options ?? []) as $key => $value) {
            // Stored either as {id: qty} or as [{id, quantity}] (Filament repeater).
            if (is_array($value)) {
                if (isset($value['id'])) {
                    $map[(int) $value['id']] = max(1, (int) ($value['quantity'] ?? 1));
                }
            } else {
                $map[(int) $key] = max(1, (int) $value);
            }
        }

        return $map;
    }
}
