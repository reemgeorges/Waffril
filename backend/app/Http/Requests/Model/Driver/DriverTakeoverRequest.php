<?php

namespace App\Http\Requests\Model\Driver;

use App\Http\Requests\Basic\BasicRequest;

/** WAFFRLI (2026-12-29) — Confirms the takeover offered by the 409 of login. */
class DriverTakeoverRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'takeover_token' => ['required', 'string', 'size:64'],
            'installation_id' => ['required', ...DriverLoginRequest::INSTALLATION_ID],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
