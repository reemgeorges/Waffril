<?php

namespace App\Http\Resources\Model\StoreApp;

use App\Http\Resources\Basic\BasicResource;
use App\Services\Catalog\BranchHoursService;
use App\Support\Fulfilment\FulfilmentPolicy;
use Illuminate\Http\Request;

/** WAFFRLI Store Application (2026-12-26, phase 6) — a branch of the account's scope. */
class StoreBranchResource extends BasicResource
{
    public function toArray(Request $request): array
    {
        $branch = $this->resource;
        $pause = $branch->activePause;
        $open = app(BranchHoursService::class)->isOpenAt($branch, now());

        return [
            'id' => (int) $branch->id,
            'name' => $branch->name,
            'address' => $branch->address,
            'is_open_now' => $open,
            'is_accepting_orders' => (bool) $branch->is_accepting_orders,
            // open | outside_hours | paused_by_store | closed_by_admin
            'order_intake' => match (true) {
                ! $branch->is_active || (! $branch->is_accepting_orders && $pause === null) => 'closed_by_admin',
                ! $branch->is_accepting_orders => 'paused_by_store',
                ! $open => 'outside_hours',
                default => 'open',
            },
            'pause' => $pause !== null ? [
                'reason' => $pause->reason, 'reason_label' => __('fulfilment.pause_reasons.'.$pause->reason), 'note' => $pause->note,
                'started_at' => $pause->started_at?->toIso8601String(), 'ends_at' => $pause->ends_at?->toIso8601String(),
            ] : null,
            'default_preparation_minutes' => FulfilmentPolicy::defaultMinutes($branch),
            'opening_hours' => $branch->openingHours->sortBy(['day_of_week', 'opens_at'])->map(fn ($slot) => [
                'day_of_week' => (int) $slot->day_of_week, 'opens_at' => substr((string) $slot->opens_at, 0, 5), 'closes_at' => substr((string) $slot->closes_at, 0, 5),
            ])->values(),
        ];
    }
}
