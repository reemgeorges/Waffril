<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;
use App\Services\StoreApp\StoreAccountService;

/** WAFFRLI Store Application (2026-12-26, phase 6). */
class StoreChangePasswordRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:'.StoreAccountService::PASSWORD_MIN, 'max:100', 'confirmed', 'different:current_password'],
        ];
    }
}
