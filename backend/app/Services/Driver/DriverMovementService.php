<?php

namespace App\Services\Driver;

use App\Enums\OrderStatus;
use App\Events\Realtime\DriverLocationUpdated;
use App\Exceptions\BusinessRuleException;
use App\Models\Driver;
use App\Models\Order;
use App\Services\Realtime\Realtime;
use App\Support\Realtime\ChannelAccess;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Serializes each driver's samples, stores the tracker's last positions + additive daily totals.
 * No full GPS route is retained. No client-provided order IDs or distances are trusted.
 */
final class DriverMovementService
{
    public function record(Driver $actor, array $sample): array
    {
        return DB::transaction(function () use ($actor, $sample) {
            $driver = Driver::query()->lockForUpdate()->findOrFail($actor->id);
            if (! $driver->is_active) {
                throw new BusinessRuleException(__('messages.driver.account_inactive'), 403);
            }
            $orders = $driver->activeOrders()->get(['id', 'driver_id', 'status', 'assigned_at', 'picked_up_at']);
            // 2026-12-20: a driver returning to the office (open trip, no order) is still tracked.
            $trip = app(DriverTripService::class)->movementContext((int) $driver->id);
            if ($driver->availability !== Driver::AVAILABILITY_AVAILABLE && $orders->isEmpty() && $trip === null) {
                throw new BusinessRuleException(__('driver_movement.offline'), 409);
            }
            $now = now()->utc();
            $at = Carbon::parse($sample['recorded_at'])->utc();
            $token = $actor->currentAccessToken();
            $sourceTokenId = $token && method_exists($token, 'getKey') ? (string) $token->getKey() : null;
            $state = DB::table('driver_movement_states')->where('driver_id', $driver->id)->first();
            $reply = fn (string $status, int $meters = 0) => ['driver' => $driver->fresh(), 'tracking' => ['status' => $status, 'distance_m' => $meters]];
            if ($state && $state->sample_id === $sample['sample_id']) {
                return $reply('duplicate');
            }
            if ($state && $at->lte(Carbon::parse($state->observed_at, 'UTC'))) {
                return $reply('out_of_order');
            }
            if ($at->lt($now->copy()->subSeconds(45)) || $at->gt($now->copy()->addSeconds(5))) {
                return $reply('stale_or_future');
            }
            if ($driver->movement_epoch_at !== null && $at->lt($driver->movement_epoch_at)) {
                return $reply('before_work_session');
            }
            $lat = round((float) $sample['lat'], 7);
            $lng = round((float) $sample['lng'], 7);
            $accuracy = (float) $sample['accuracy_m'];
            $usable = $accuracy <= MovementMath::MAX_ACCURACY_M;
            $day = $at->copy()->setTimezone(PlatformSettings::timezone())->toDateString();
            // Current server order state only. Do not attach a late sample to a phase not yet begun.
            $active = [];
            foreach ($orders as $order) {
                $start = $order->status->isAfterPickup() ? $order->picked_up_at : $order->assigned_at;
                if ($start && $start->lte($at)) {
                    $active[(string) $order->id] = ['phase' => $order->status->isAfterPickup() ? OrderStatus::PickedUp->value : $order->status->value, 'assigned_at' => $order->assigned_at?->toIso8601String(), 'phase_at' => $start->toIso8601String()];
                }
            }
            $fix = ['lat' => $lat, 'lng' => $lng, 'acc' => $accuracy, 'at' => (float) $at->format('U.v'), 'trip' => $trip, 'day' => $day, 'idle' => $orders->isEmpty(), 'orders' => $active];
            // Another device or a new work session never continues the previous movement.
            $continues = $state && $state->epoch === $driver->movement_epoch && $state->source_token_id === $sourceTokenId;
            $move = MovementTracker::advance($continues ? $this->track($state, $trip, $day) : null, $fix);
            DB::table('driver_movement_states')->updateOrInsert(['driver_id' => $driver->id], [
                'epoch' => $driver->movement_epoch,
                'sample_id' => $sample['sample_id'],
                'source_token_id' => $sourceTokenId,
                'observed_at' => $at->format('Y-m-d H:i:s.v'),
                'lat' => $lat, 'lng' => $lng, 'accuracy_m' => $accuracy,
                'usable' => $usable, 'orders' => json_encode($active, JSON_THROW_ON_ERROR),
                'track' => $move['track'] === null ? null : json_encode($move['track'], JSON_THROW_ON_ERROR),
            ]);
            $key = ['driver_id' => $driver->id, 'business_date' => $day];
            // `gaps`: baseline, accuracy failure, new work session, interruption or jump. `segments`: measured pairs of readings.
            $this->increment('driver_daily_distances', $key, array_filter([
                'gaps' => (int) $move['gap'], 'segments' => (int) $move['measured'],
                'observed_seconds' => $move['measured'] && ! $move['gap'] ? (int) round($move['seconds']) : 0,
            ]));
            foreach ($move['credits'] as $credit) {
                $this->credit((int) $driver->id, $credit);
            }
            if ($usable) {
                // For the existing real-time map, preserve the live event contract.
                // Do not move the live pin backwards if a legacy client sent a newer update.
                if ($driver->last_location_at === null || $driver->last_location_at->lte($at)) {
                    Driver::query()->whereKey($driver->id)->update(['last_lat' => $lat, 'last_lng' => $lng, 'last_location_at' => $at, 'updated_at' => $now]);
                    // Admin driver map ONLY (2026-12-24: customers never receive driver coordinates;
                    // the order ids are event context, never broadcast channels).
                    $trackable = $orders->filter(fn (Order $order) => ChannelAccess::orderIsTrackable($order, $driver))->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
                    if ($orders->isNotEmpty()) {
                        Realtime::publish(new DriverLocationUpdated((int) $driver->id, $trackable, $lat, $lng, $at->toIso8601String()));
                    }
                }
            }

            return $reply(! $usable ? 'poor_accuracy' : ($move['measured'] ? 'recorded' : 'baseline'), array_sum(array_column($move['credits'], 'meters')));
        }, 3);
    }

    /** The stored tracker state; a row written before phase 6 continues from its own reading. */
    private function track(object $state, ?string $trip, string $day): ?array
    {
        if ($state->track !== null) {
            return json_decode($state->track, true, 512, JSON_THROW_ON_ERROR);
        }
        if (! $state->usable) {
            return null;
        }
        $orders = json_decode($state->orders, true, 512, JSON_THROW_ON_ERROR);

        return MovementTracker::baseline([
            'lat' => (float) $state->lat, 'lng' => (float) $state->lng, 'acc' => (float) $state->accuracy_m,
            'at' => (float) Carbon::parse($state->observed_at, 'UTC')->format('U.v'),
            'trip' => $trip, 'day' => $day, 'idle' => $orders === [], 'orders' => $orders,
        ]);
    }

    /**
     * Adds one measured movement to the day, the trip and the orders it belongs to: those of the reading
     * where it ENDED, so a step confirmed one reading later is never moved to another trip or day.
     */
    private function credit(int $driverId, array $credit): void
    {
        ['meters' => $meters, 'from' => $from, 'to' => $to] = $credit;
        [$before, $after] = [$from['orders'], $to['orders']];
        $key = ['driver_id' => $driverId, 'business_date' => $to['day']];
        // The driver total is counted once, whatever the number of orders.
        $category = $before !== [] && $after !== [] ? 'on_order_m' : ($before === [] && $after === [] && $to['idle'] ? 'idle_m' : 'transition_m');
        $this->increment('driver_daily_distances', $key, ['total_m' => $meters, $category => $meters]);
        app(DriverTripService::class)->recordDistance($driverId, $meters, $to['trip']);
        foreach (MovementMath::commonOrders($before, $after) as $orderId => $phase) {
            $column = $phase['phase'] === OrderStatus::Assigned->value ? 'to_pickup_m' : 'to_customer_m';
            $this->increment('driver_order_distances', $key + ['order_id' => (int) $orderId], [
                $column => $meters, 'shared_m' => (count($before) > 1 || count($after) > 1) ? $meters : 0, 'segments' => 1,
            ]);
        }
    }

    /** Called only under the driver's row lock; all totals commit atomically. */
    private function increment(string $table, array $key, array $increments): void
    {
        DB::table($table)->insertOrIgnore($key);
        $updates = [];
        foreach ($increments as $column => $amount) {
            $updates[$column] = DB::raw($column.' + '.(int) $amount);
        }
        DB::table($table)->where($key)->update($updates);
    }
}
