<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;

/** WAFFRLI (2027-01-02) — handover of a self-pickup order to its customer. */
class StoreHandoverRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:12'],
            // Must be true when `customer_pickup.payment.collect_cash` is true: the cash was received.
            'cash_received' => ['nullable', 'boolean'],
            'operation_id' => ['nullable', 'uuid'],
        ];
    }
}
