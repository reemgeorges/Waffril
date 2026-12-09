<?php

namespace App\Http\Requests\Model\Driver;

use App\Http\Requests\Basic\BasicRequest;

class DriverLocationRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180', function ($attribute, $value, $fail) {
                if ((float) $value === 0.0 && (float) $this->input('lat') === 0.0) {
                    $fail(__('validation.not_in', ['attribute' => 'lat/lng']));
                }
            }],
            'sample_id' => ['required_with:recorded_at,accuracy_m', 'uuid'],
            'recorded_at' => ['required_with:sample_id,accuracy_m', 'string', 'max:40', 'date', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?(?:Z|[+-]\d{2}:\d{2})$/'],
            'accuracy_m' => ['required_with:sample_id,recorded_at', 'numeric', 'gt:0', 'max:10000'],
        ];
    }
}
