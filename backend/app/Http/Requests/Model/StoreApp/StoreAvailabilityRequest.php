<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;

/** WAFFRLI Store Application (2026-12-26, phase 6). */
class StoreAvailabilityRequest extends BasicRequest
{
    public function rules(): array
    {
        return ['is_available' => ['required', 'boolean']];
    }
}
