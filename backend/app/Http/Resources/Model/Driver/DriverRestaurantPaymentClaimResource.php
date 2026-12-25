<?php

namespace App\Http\Resources\Model\Driver;

use App\Http\Resources\Basic\BasicResource;
use App\Models\RestaurantPaymentClaim;
use App\Support\Localization\Label;
use App\Support\Money\Denomination;
use Illuminate\Http\Request;

/** WAFFRLI (driver phase 7) — the driver's own claim; never who reviewed it. */
class DriverRestaurantPaymentClaimResource extends BasicResource
{
    public function toArray(Request $request): array
    {
        /** @var RestaurantPaymentClaim $claim */
        $claim = $this->resource;

        return [
            'id' => $claim->id,
            'order_id' => $claim->order_id,
            'order_number' => $claim->order?->order_number,
            'currency' => $claim->currency ? Denomination::currencyPayload($claim->currency) : null,
            'amount' => Denomination::presentString((string) $claim->amount, $claim->currency),
            'operation_id' => $claim->operation_id,
            'paid_at' => $claim->paid_at?->toIso8601String(),
            'note' => $claim->driver_note,
            'status' => $claim->status,
            'status_label' => Label::of('request_status', $claim->status),
            'submitted_at' => $claim->created_at?->toIso8601String(),
            'reviewed_at' => $claim->reviewed_at?->toIso8601String(),
            // Phase 7.1 (additive): the operations team stated it for the driver.
            'submitted_by_operations' => $claim->submitted_by_admin_id !== null,
            'review_note' => $claim->review_note,
        ];
    }
}
