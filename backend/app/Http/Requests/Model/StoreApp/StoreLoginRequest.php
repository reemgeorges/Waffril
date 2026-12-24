<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;

/** WAFFRLI Store Application (2026-12-26, phase 6). */
class StoreLoginRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:100'],
            // The same id the app sends with its FCM token; ties the session to that device.
            'device_id' => ['nullable', 'string', 'max:191'],
        ];
    }
}
