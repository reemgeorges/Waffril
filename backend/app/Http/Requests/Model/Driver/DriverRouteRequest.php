<?php

namespace App\Http\Requests\Model\Driver;

use App\Http\Requests\Basic\BasicRequest;

/**
 * Optional current GPS fix for GET /api/v1/driver/orders/{order}/route.
 * Without it the driver's last reported position is used (if recent).
 */
class DriverRouteRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'lat' => ['nullable', 'required_with:lng,accuracy_m,recorded_at', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'required_with:lat', 'numeric', 'gt:0', 'max:10000'],
            'recorded_at' => ['nullable', 'required_with:lat', 'string', 'max:40', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?(?:Z|[+-]\d{2}:\d{2})$/'],
            'is_mocked' => ['sometimes', 'boolean'],
        ];
    }
}
