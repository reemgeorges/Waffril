<?php

namespace App\Http\Requests\Model\Driver;

use App\Http\Requests\Basic\BasicRequest;

/** WAFFRLI (driver phase 7) — a restaurant payment made while the phone was offline. */
class DriverRestaurantPaymentClaimRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'order_id' => ['required', 'integer', 'min:1'],
            // Displayed denomination of the order currency, like POST orders/{order}/restaurant-payment.
            'amount' => ['required', 'string', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
            'currency' => ['nullable', 'string', 'size:3'],
            'operation_id' => ['required', 'uuid'],
            // The phone's clock may be wrong: only an impossible time is refused; the reviewer judges the rest.
            'paid_at' => ['nullable', 'date', 'after:2026-01-01', 'before_or_equal:+1 day'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
