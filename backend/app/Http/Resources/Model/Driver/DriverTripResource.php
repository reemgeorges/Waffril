<?php

namespace App\Http\Resources\Model\Driver;

use App\Http\Resources\Basic\BasicResource;
use App\Models\DriverTrip;
use App\Models\DriverTripOrder;
use App\Services\Driver\DriverTripService;
use App\Services\Fulfilment\FulfilmentPresenter;
use App\Support\Localization\Label;
use App\Support\Money\Denomination;
use App\Support\Settings\PlatformSettings;
use Illuminate\Http\Request;

/**
 * WAFFRLI (2026-12-20) — a driver trip for the driver app.
 *
 * phase: delivering (open orders) | awaiting_return_decision (no open
 * order: choose return or end) | returning (destination = office) |
 * completed | cancelled. Distances are labelled by kind: `actual_m` is
 * validated GPS distance, `estimated_m` a road estimate (null until the
 * trip is finalized), `payable_m` what the pay policy approved. Amounts are
 * in the displayed denomination of the trip currency.
 */
class DriverTripResource extends BasicResource
{
    public const WITH = ['tripOrders.order.branch.store', 'tripOrders.order.fulfilment', 'currency'];

    public function toArray(Request $request): array
    {
        /** @var DriverTrip $trip */
        $trip = $this->resource;
        $trip->loadMissing(self::WITH);
        $open = $trip->tripOrders->whereNull('outcome');
        $phase = match (true) {
            $trip->status === DriverTrip::STATUS_RETURNING => 'returning',
            $trip->status === DriverTrip::STATUS_ACTIVE && $open->isNotEmpty() => 'delivering',
            $trip->status === DriverTrip::STATUS_ACTIVE => 'awaiting_return_decision',
            default => $trip->status,
        };
        $office = $trip->office_lat !== null ? ['name' => $trip->office_name, 'lat' => $trip->office_lat, 'lng' => $trip->office_lng] : null;

        return [
            'id' => $trip->id,
            'status' => $trip->status,
            'phase' => $phase,
            'phase_label' => Label::of('trip_phase', $phase),
            'started_at' => $trip->started_at?->toIso8601String(),
            'start' => ['source' => $trip->start_source, 'lat' => $trip->start_lat, 'lng' => $trip->start_lng],
            'office' => $office,
            'return' => [
                'required' => (bool) $trip->return_required,
                'requested_by_admin_at' => $trip->return_requested_at?->toIso8601String(),
                'started_at' => $trip->return_started_at?->toIso8601String(),
                'returned_at' => $trip->returned_at?->toIso8601String(),
                // gps_verified | admin_review; null when the driver never confirmed the arrival.
                'arrival_verification' => $trip->arrivalVerification(),
                'arrival_verification_label' => Label::of('trip_arrival', $trip->arrivalVerification()),
            ],
            'current_destination' => $this->destination($trip, $phase, $open),
            'orders' => $trip->tripOrders->map(fn (DriverTripOrder $row) => [
                'order_id' => $row->order_id,
                'order_number' => $row->order?->order_number,
                'sequence' => $row->sequence,
                'status' => $row->order?->status->value,
                'status_label' => $row->order?->status->publicLabel(),
                'outcome' => $row->outcome,
                'attached_at' => $row->attached_at?->toIso8601String(),
                'picked_up_at' => $row->picked_up_at?->toIso8601String(),
                'arrived_at' => $row->arrived_at?->toIso8601String(),
                'delivered_at' => $row->delivered_at?->toIso8601String(),
                // Driver phase 7 (additive): the store, and its preparation while the order is still this driver's.
                'store' => ['id' => $row->order?->branch?->store?->id, 'name' => $row->order?->branch?->store?->name],
                'preparation' => $row->order !== null && $row->outcome === null && (int) $row->order->driver_id === (int) $trip->driver_id
                    ? FulfilmentPresenter::forDriver($row->order, (bool) PlatformSettings::get('fulfilment.pickup_requires_ready')) : null,
            ])->values(),
            // 2026-12-23: the return distance is LOCKED (OSRM, driver position → office) when
            // the driver chooses to return; what happens afterwards never changes it.
            'return_lock' => $trip->return_started_at !== null ? [
                'status' => $trip->return_lock_status,
                'distance_m' => $trip->return_locked_distance_m,
                'duration_s' => $trip->return_locked_duration_s,
                'source' => $trip->return_lock_source,
                'locked_at' => $trip->return_locked_at?->toIso8601String(),
                'origin' => ['lat' => $trip->return_origin_lat, 'lng' => $trip->return_origin_lng, 'source' => $trip->return_origin_source, 'recorded_at' => $trip->return_origin_recorded_at?->toIso8601String()],
                'destination' => ['lat' => $trip->return_destination_lat, 'lng' => $trip->return_destination_lng],
                'straight_line_reference_m' => $trip->return_straight_line_m,
            ] : null,
            // Orders the driver must finish before "return to office" (all of them, not only this trip's).
            'unfinished_orders' => $trip->isOpen() ? DriverTripService::unfinishedOrders((int) $trip->driver_id) : 0,
            'distances' => [
                // 2026-12-30: the three figures to show. null = not recorded; the return is pending while routing is unavailable.
                'delivery_m' => $trip->deliveryMeters(),
                'return_m' => $trip->payableReturnMeters(),
                'total_m' => $trip->totalMeters(),
                'return_pending' => $trip->returnDistanceMissing(),
                'actual_m' => (int) $trip->actual_distance_m,
                'actual_kind' => 'gps_validated',
                'delivery_actual_m' => max(0, (int) $trip->actual_distance_m - (int) $trip->return_actual_distance_m),
                // GPS movement after choosing the return: informational, never payable.
                'return_actual_m' => (int) $trip->return_actual_distance_m,
                'post_return_actual_m' => (int) $trip->return_actual_distance_m,
                'return_locked_m' => $trip->return_started_at !== null ? $trip->return_locked_distance_m : null,
                'estimated_m' => $trip->estimated_distance_m,
                'estimated_kind' => $trip->estimate_source === 'osrm' ? 'road_estimate' : ($trip->estimate_source ? 'approximate_estimate' : null),
                'return_estimated_m' => $trip->return_estimated_distance_m,
                'payable_m' => $trip->payable_distance_m,
                'payable_basis' => $trip->distance_basis,
            ],
            'earnings' => $trip->total_amount !== null ? [
                'currency' => $trip->currency ? Denomination::currencyPayload($trip->currency) : null,
                'amount' => Denomination::presentString((string) $trip->earnings_amount, $trip->currency),
                'adjustment' => Denomination::presentString((string) $trip->adjustment_amount, $trip->currency),
                'total' => Denomination::presentString((string) $trip->total_amount, $trip->currency),
                'settlement_status' => $trip->settlement_status,
                'settlement_status_label' => Label::of('trip_settlement', $trip->settlement_status),
            ] : null,
            'completion' => $trip->completion,
            'completed_at' => $trip->completed_at?->toIso8601String(),
            'allowed_actions' => match ($phase) {
                'awaiting_return_decision' => $trip->return_required ? ['return_to_office'] : ['return_to_office', 'finish_without_return'],
                // Arrival confirmation is optional: the driver may also end the trip (locked return kept).
                'returning' => ['arrived_at_office', 'finish_trip'],
                default => [],
            },
        ];
    }

    protected function destination(DriverTrip $trip, string $phase, $open): ?array
    {
        if ($phase === 'returning') {
            return $trip->office_lat !== null ? ['kind' => 'office', 'order_id' => null, 'lat' => $trip->office_lat, 'lng' => $trip->office_lng] : null;
        }
        $next = $open->sortBy('sequence')->first(fn ($row) => $row->order !== null);
        if ($next === null) {
            return null;
        }
        $order = $next->order;
        $toStore = $order->status->value === 'assigned';

        return [
            'kind' => $toStore ? 'store' : 'customer',
            'order_id' => $order->id,
            'lat' => $toStore ? ($order->branch?->lat !== null ? (float) $order->branch->lat : null) : ($order->delivery_lat !== null ? (float) $order->delivery_lat : null),
            'lng' => $toStore ? ($order->branch?->lng !== null ? (float) $order->branch->lng : null) : ($order->delivery_lng !== null ? (float) $order->delivery_lng : null),
        ];
    }
}
