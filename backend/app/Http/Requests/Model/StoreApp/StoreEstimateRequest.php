<?php

namespace App\Http\Requests\Model\StoreApp;

use App\Http\Requests\Basic\BasicRequest;
use App\Services\Fulfilment\FulfilmentService;
use Illuminate\Validation\Rule;

/**
 * WAFFRLI Store Application (2026-12-26, phase 6).
 * mode `add`: minutes later than the expected time; `remaining`: ready that many minutes from now.
 */
class StoreEstimateRequest extends BasicRequest
{
    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', Rule::in([FulfilmentService::ESTIMATE_ADD, FulfilmentService::ESTIMATE_REMAINING])],
            'minutes' => ['required', 'integer', 'min:1', 'max:600'],
            'reason' => ['nullable', 'string', 'max:500'],
            'revision' => ['nullable', 'integer', 'min:1'],
            'operation_id' => ['nullable', 'uuid'],
        ];
    }
}
