<?php

namespace App\Http\Requests\Model\Driver;

use App\Http\Requests\Basic\BasicRequest;

/** WAFFRLI (2026-12-20) — an optional GPS fix sent with a trip action or route request. */
class DriverTripFixRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'recorded_at' => ['nullable', 'date', 'required_with:lat'],
            'is_mocked' => ['nullable', 'boolean'],
        ];
    }
}
