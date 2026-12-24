<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;
use App\Notifications\StoreOrderUpdate;
use Illuminate\Validation\Rule;

/** WAFFRLI Store Application (2026-12-26, phase 6) — the only fields an employee may change on the account. */
class StoreProfileUpdateRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'language' => ['sometimes', 'string', Rule::in(['ar', 'en'])],
            'muted_notifications' => ['sometimes', 'array'],
            'muted_notifications.*' => ['string', 'distinct', Rule::in(StoreOrderUpdate::OPTIONAL)],
        ];
    }
}
