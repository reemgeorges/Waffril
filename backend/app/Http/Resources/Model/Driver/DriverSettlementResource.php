<?php

namespace App\Http\Resources\Model\Driver;

use App\Http\Resources\Basic\BasicResource;
use App\Support\Localization\Label;
use App\Support\Money\Denomination;
use Illuminate\Http\Request;

class DriverSettlementResource extends BasicResource
{
    public function toArray(Request $request): array
    {
        $s = $this->resource;

        return [
            'id' => $s->id,
            'business_date' => $s->business_date?->toDateString(),
            'currency' => $s->currency?->code,
            'expected_amount' => Denomination::presentString((string) $s->expected_amount, $s->currency),
            'received_amount' => Denomination::presentString((string) ($s->received_amount ?? '0'), $s->currency),
            'written_off_amount' => Denomination::presentString((string) ($s->written_off_amount ?? '0'), $s->currency),
            'remaining_amount' => Denomination::presentString($s->remaining_amount, $s->currency),
            'status' => $s->status,
            'status_label' => Label::of('settlement_status', $s->status),
            'settled_at' => $s->settled_at?->toIso8601String(),
            'note' => $s->note,
        ];
    }
}
