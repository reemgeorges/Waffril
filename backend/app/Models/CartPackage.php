<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A package line in a customer's cart (one line per package; quantity 1..99). */
class CartPackage extends Model
{
    protected $fillable = ['cart_id', 'store_package_id', 'quantity', 'notes'];

    protected $casts = ['quantity' => 'integer'];

    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(StorePackage::class, 'store_package_id')->withTrashed();
    }
}
