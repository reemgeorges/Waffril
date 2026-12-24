<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WAFFRLI (2026-12-26, phase 6) — a store's refusal to confirm
 * (`rejection`) or a problem reported after confirming (`issue`), resolved
 * by an administrator. It never changes the order's lines, prices or stock.
 */
class OrderIssue extends Model
{
    public const KIND_REJECTION = 'rejection';

    public const KIND_ISSUE = 'issue';

    public const REASONS = ['product_unavailable', 'package_component_unavailable', 'store_closed', 'kitchen_overloaded', 'cannot_fulfil_instructions', 'other'];

    /** Reasons about one line of the order. */
    public const ITEM_REASONS = ['product_unavailable', 'package_component_unavailable'];

    /** resolution: continued | reconfirm | confirmed | cancelled | collected */
    protected $guarded = [];

    protected $casts = ['component_index' => 'integer', 'resolved_at' => 'datetime'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }

    /**
     * Name of the affected product or package component, from the order's snapshot.
     *
     * @return array<string, string>|null {ar, en}
     */
    public function affectedName(): ?array
    {
        if ($this->item === null) {
            return null;
        }
        $name = $this->component_index !== null
            ? ($this->item->package_snapshot['contents'][$this->component_index]['name'] ?? null)
            : $this->item->product_name;

        return is_array($name) ? $name : ($name === null ? null : ['ar' => (string) $name, 'en' => (string) $name]);
    }
}
