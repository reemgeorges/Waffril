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
 *
 * 2026-12-20: Syrian mobile numbers only (09…, +963 9…, 00963 9…), one
 * canonical form "+9639XXXXXXXX". A landline, a foreign number or a
 * `country_code` other than 963 is refused here, before any OTP is sent.
 */
class CustomerPhoneRequest extends BasicRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $country = $this->filled('country_code') ? PhoneNumber::countryCode((string) $this->input('country_code')) : null;
            $normalized = $this->filled('country_code') && $country !== PhoneNumber::SYRIA
                ? null
                : PhoneNumber::syrianMobile(is_scalar($this->input('phone')) ? (string) $this->input('phone') : null);
            $this->merge(['phone' => $normalized ?? 'invalid']);
        }
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:'.PhoneNumber::SYRIAN_MOBILE],
            'country_code' => ['sometimes', 'nullable', 'string', 'max:5'],
        ];
    }

    public function messages(): array
    {
        return ['phone.regex' => __('messages.customer.syrian_mobile_only'), 'phone.required' => __('messages.customer.syrian_mobile_only')];
    }
}
