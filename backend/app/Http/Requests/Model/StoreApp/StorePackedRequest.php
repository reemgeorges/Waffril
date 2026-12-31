<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;

/**
 * WAFFRLI Store Application (2027-01-04) — the packing marks of an order.
 * Shape only (400 as everywhere); whether a line belongs to the order is
 * decided by OrderPacking (422 `packing_line_invalid`).
 */
class StorePackedRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'expected_version' => ['nullable', 'integer', 'min:0'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'lines.*' => ['required', 'array'],
            'lines.*.item_id' => ['required', 'integer', 'min:1'],
            'lines.*.index' => ['nullable', 'integer'],
            'lines.*.packed' => ['required', 'boolean'],
        ];
    }
}
