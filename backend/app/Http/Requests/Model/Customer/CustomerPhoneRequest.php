<?php

namespace App\Http\Requests\Model\Customer;

use App\Http\Requests\Basic\BasicRequest;
use App\Support\Phone\PhoneNumber;

/**
 * WAFFRLI customer API (2026-11-03). Normalizes `phone` to E.164 before
 * validation; base for every phone-based customer request.
 *
 * 2026-12-05: optional `country_code` ("963", "+963") says which country a
 * national number belongs to (default: WAFFRLI_DEFAULT_COUNTRY_CODE = 963).
 * Existing clients that send only `phone` behave as before.
 */
class CustomerPhoneRequest extends BasicRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $country = $this->filled('country_code') ? PhoneNumber::countryCode((string) $this->input('country_code')) : null;
            $normalized = $this->filled('country_code') && $country === null
                ? null
                : PhoneNumber::normalize((string) $this->input('phone'), $country);
            $this->merge(['phone' => $normalized ?? 'invalid']);
        }
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
            'country_code' => ['sometimes', 'nullable', 'string', 'max:5'],
        ];
    }

    public function messages(): array
    {
        return ['phone.regex' => __('messages.customer.invalid_phone')];
    }
}
