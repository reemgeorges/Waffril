<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A package's availability and optional stock at one branch of its store. */
class StorePackageBranch extends Model
{
    protected $fillable = ['store_package_id', 'branch_id', 'is_available', 'stock_quantity'];

    protected $casts = ['is_available' => 'boolean', 'stock_quantity' => 'integer'];

    public function package(): BelongsTo
    {
        return $this->belongsTo(StorePackage::class, 'store_package_id')->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }
}
