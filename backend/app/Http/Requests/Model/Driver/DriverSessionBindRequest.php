<?php

namespace App\Http\Requests\Model\Driver;

use App\Http\Requests\Basic\BasicRequest;

/** WAFFRLI (2026-12-29) — Links the current session to this installation. */
class DriverSessionBindRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'installation_id' => ['required', ...DriverLoginRequest::INSTALLATION_ID],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
