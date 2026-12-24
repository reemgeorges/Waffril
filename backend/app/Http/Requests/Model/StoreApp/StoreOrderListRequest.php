<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;
use App\Services\StoreApp\StoreOrderQuery;
use Illuminate\Validation\Rule;

/** WAFFRLI Store Application (2026-12-26, phase 6) — days are in the platform timezone. */
class StoreOrderListRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', Rule::in(StoreOrderQuery::GROUPS)],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
