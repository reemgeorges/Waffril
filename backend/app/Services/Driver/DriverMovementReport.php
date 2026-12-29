<?php

namespace App\Services\Driver;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DriverMovementReport
{
    public function range(string $period, ?string $from, ?string $to): array
    {
        $today = Carbon::now(PlatformSettings::timezone())->startOfDay();
        if ($period === 'custom') {
            $valid = Validator::make(['from' => $from, 'to' => $to], [
                'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            ])->validate();
            $start = Carbon::parse($valid['from'], $today->timezone)->startOfDay();
            $end = Carbon::parse($valid['to'], $today->timezone)->startOfDay();
            if ($start->diffInDays($end) > 365 || $end->gt($today)) {
                throw ValidationException::withMessages(['to' => __('driver_movement.range_error')]);
            }
        } else {
            $start = match ($period) {
                'week' => $today->copy()->startOfWeek(Carbon::MONDAY),
                'month' => $today->copy()->startOfMonth(),
                default => $today->copy(),
            };
            $end = $today;
        }

        return [$start, $end];
    }

    public function driver(int $driverId, string $period = 'today', ?string $from = null, ?string $to = null): array
    {
        [$start, $end] = $this->range($period, $from, $to);
        $dates = [$start->toDateString(), $end->toDateString()];
        $daily = DB::table('driver_daily_distances')->where('driver_id', $driverId)->whereBetween('business_date', $dates);
        $totals = (array) (clone $daily)->selectRaw('COALESCE(SUM(total_m),0) AS total_m, COALESCE(SUM(on_order_m),0) AS on_order_m, COALESCE(SUM(idle_m),0) AS idle_m, COALESCE(SUM(transition_m),0) AS transition_m, COALESCE(SUM(observed_seconds),0) AS observed_seconds, COALESCE(SUM(segments),0) AS segments, COALESCE(SUM(gaps),0) AS gaps')->first();
        $byOrder = DB::table('driver_order_distances as d')->where('d.driver_id', $driverId)->whereBetween('d.business_date', $dates)
            ->join('orders as o', 'o.id', '=', 'd.order_id')->groupBy('d.order_id', 'o.order_number')
            ->selectRaw('d.order_id, o.order_number, SUM(d.to_pickup_m) AS to_pickup_m, SUM(d.to_customer_m) AS to_customer_m, SUM(d.shared_m) AS shared_m, SUM(d.segments) AS segments');
        $rows = $byOrder->orderByDesc('d.order_id')->limit(201)->get();
        $completed = Order::query()->where('driver_id', $driverId)->where('status', OrderStatus::Delivered->value)
            ->where('delivered_at', '>=', $start->copy()->utc())->where('delivered_at', '<', $end->copy()->addDay()->utc())->count();

        return ['dates' => $dates, 'trips' => DriverDistanceTotals::for($driverId, ...$dates), 'totals' => array_map('intval', $totals), 'daily' => $daily->orderByDesc('business_date')->get(), 'orders' => $rows->take(200), 'truncated' => $rows->count() > 200, 'completed' => $completed];
    }

    /** Includes former assignees; total is observed distance, never the quote distance. */
    public function order(int $orderId): array
    {
        $rows = DB::table('driver_order_distances as d')->join('drivers as v', 'v.id', '=', 'd.driver_id')->where('d.order_id', $orderId)
            ->groupBy('d.driver_id', 'v.name')->selectRaw('d.driver_id, v.name, SUM(d.to_pickup_m) AS to_pickup_m, SUM(d.to_customer_m) AS to_customer_m, SUM(d.shared_m) AS shared_m, SUM(d.segments) AS segments')->get();

        return ['rows' => $rows, 'to_pickup_m' => (int) $rows->sum('to_pickup_m'), 'to_customer_m' => (int) $rows->sum('to_customer_m'), 'shared_m' => (int) $rows->sum('shared_m'), 'segments' => (int) $rows->sum('segments')];
    }
}
