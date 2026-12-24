<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;

/** WAFFRLI Store Application (2026-12-26, phase 6) — the allowed range is a platform setting (FulfilmentPolicy). */
class StoreConfirmRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'preparation_minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'operation_id' => ['nullable', 'uuid'],
        ];
    }
}
