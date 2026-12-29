<?php

namespace App\Http\Requests\Model\Driver;

use App\Http\Requests\Basic\BasicRequest;
use App\Support\Phone\PhoneNumber;

/**
 * WAFFRLI driver API (2026-11-02).
 *
 * 2026-12-20: Syrian mobile numbers only. "09…", "+963 9…" and "00963 9…"
 * are normalized to "+9639XXXXXXXX" before validation, so a driver whose
 * account holds "+963…" can type the number the way they know it.
 */
class DriverLoginRequest extends BasicRequest
{
    /** A random id the app creates once per installation (UUID recommended); the same value as the push `device_id`. */
    public const INSTALLATION_ID = ['string', 'min:16', 'max:191', 'regex:/^[A-Za-z0-9._:\-]+$/'];

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $phone = $this->input('phone');
            $this->merge(['phone' => PhoneNumber::syrianMobile(is_scalar($phone) ? (string) $phone : null) ?? 'invalid']);
        }
    }

    public function messages(): array
    {
        return ['phone.regex' => __('messages.customer.syrian_mobile_only')];
    }

    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:'.PhoneNumber::SYRIAN_MOBILE],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:100'],
            // 2026-12-29: one device per driver. Older apps do not send it.
            'installation_id' => ['nullable', ...self::INSTALLATION_ID],
        ];
    }
}
