<?php

namespace App\Http\Requests\Model\Customer;

use App\Http\Requests\Basic\BasicRequest;

/**
 * WAFFRLI customer API (2026-11-03). The city is derived from (and checked against) the coordinates.
 *
 * 2026-12-23: `address_line` («المنطقة والشارع», area and street) is optional
 * on create and update; missing, null, empty and blank all mean "none". The
 * map pin (lat/lng) stays required and still decides the city and delivery zone.
 */
class CustomerAddressRequest extends BasicRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['address_line', 'details', 'label'] as $field) {
            if ($this->has($field) && is_string($this->input($field)) && trim($this->input($field)) === '') {
                $this->merge([$field => null]);
            }
        }
    }

    public function rules(): array
    {
        $create = $this->isMethod('post');

        return [
            'label' => ['nullable', 'string', 'max:60'],
            'address_line' => ['sometimes', 'nullable', 'string', 'max:255'],
            'details' => ['nullable', 'string', 'max:500'],
            'lat' => [$create ? 'required' : 'sometimes', 'numeric', 'between:-90,90'],
            'lng' => [$create ? 'required' : 'sometimes', 'numeric', 'between:-180,180'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'is_default' => ['nullable', 'boolean'],
        ];
    }
}
