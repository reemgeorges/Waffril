<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;
use App\Models\OrderIssue;
use Illuminate\Validation\Rule;

/** WAFFRLI Store Application (2026-12-26, phase 6) — rejection before confirmation, or a problem after it. */
class StoreIssueRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::in(OrderIssue::REASONS)],
            'note' => ['nullable', 'string', 'max:500'],
            // Required for product_unavailable and package_component_unavailable (checked against the order).
            'order_item_id' => ['nullable', 'integer', 'min:1'],
            // The `index` of the entry in the item's package_contents.
            'component_index' => ['nullable', 'integer', 'min:0'],
            'operation_id' => ['nullable', 'uuid'],
        ];
    }
}
