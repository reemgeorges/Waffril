<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;

/** WAFFRLI Store Application (2026-12-26, phase 6). */
class StoreReadyRequest extends BasicRequest
{
    public function rules(): array
    {
        return ['operation_id' => ['nullable', 'uuid']];
    }
}
