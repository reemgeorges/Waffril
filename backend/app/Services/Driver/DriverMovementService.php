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

/** Serializes each driver's samples, stores one baseline + additive daily totals.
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
            $openTrip = DB::table('driver_trips')->where('driver_id', $driver->id)->whereIn('status', ['active', 'returning'])->exists();
            if ($driver->availability !== Driver::AVAILABILITY_AVAILABLE && $orders->isEmpty() && ! $openTrip) {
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
            $before = $state ? json_decode($state->orders, true, 512, JSON_THROW_ON_ERROR) : [];
            $distance = null;
            $seconds = 0;
            if ($usable && $state && $state->usable && $state->epoch === $driver->movement_epoch && $state->source_token_id === $sourceTokenId) {
                $seconds = (float) Carbon::parse($state->observed_at, 'UTC')->diffInSeconds($at);
                $distance = MovementMath::meters((float) $state->lat, (float) $state->lng, (float) $state->accuracy_m, $lat, $lng, $accuracy, $seconds);
            }
            DB::table('driver_movement_states')->updateOrInsert(['driver_id' => $driver->id], [
                'epoch' => $driver->movement_epoch,
                'sample_id' => $sample['sample_id'],
                'source_token_id' => $sourceTokenId,
                'observed_at' => $at->format('Y-m-d H:i:s.v'),
                'lat' => $lat, 'lng' => $lng, 'accuracy_m' => $accuracy,
                'usable' => $usable, 'orders' => json_encode($active, JSON_THROW_ON_ERROR),
            ]);
            $key = ['driver_id' => $driver->id, 'business_date' => $day];
            if ($distance === null) {
                // Baseline, accuracy failure, new work session, or a GPS gap/jump.
                $this->increment('driver_daily_distances', $key, ['gaps' => 1]);
            } else {
                // Attribute a segment to its END business date. Driver total is counted once.
                $category = $before !== [] && $active !== [] ? 'on_order_m' : ($before === [] && $active === [] && $orders->isEmpty() ? 'idle_m' : 'transition_m');
                $this->increment('driver_daily_distances', $key, ['total_m' => $distance, $category => $distance, 'observed_seconds' => (int) round($seconds), 'segments' => 1]);
                // 2026-12-20: the open trip's actual distance, once per segment.
                app(DriverTripService::class)->recordDistance((int) $driver->id, (int) $distance);
                $common = MovementMath::commonOrders($before, $active);
                foreach ($common as $orderId => $phase) {
                    $column = $phase['phase'] === OrderStatus::Assigned->value ? 'to_pickup_m' : 'to_customer_m';
                    $this->increment('driver_order_distances', $key + ['order_id' => (int) $orderId], [
                        $column => $distance, 'shared_m' => (count($before) > 1 || count($active) > 1) ? $distance : 0, 'segments' => 1,
                    ]);
                }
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

            return $reply(! $usable ? 'poor_accuracy' : ($distance === null ? 'baseline' : 'recorded'), $distance ?? 0);
        }, 3);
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
