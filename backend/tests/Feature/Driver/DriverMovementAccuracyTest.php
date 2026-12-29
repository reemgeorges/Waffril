<?php

namespace Tests\Feature\Driver;

use App\Models\Driver;
use App\Models\DriverTrip;
use App\Services\Driver\DriverMovementService;
use App\Services\Driver\DriverTripService;
use App\Services\Order\OrderAdminService;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\GpsSimulation;
use Tests\Support\WaffrliFixtures;

/** WAFFRLI phase 6 — the movement tracker through the real service and database (synthetic drives only). */
class DriverMovementAccuracyTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private function record(Driver $driver, float $lat, float $lng, float $accuracy, ?string $id = null, ?\DateTimeInterface $at = null): array
    {
        return app(DriverMovementService::class)->record($driver, [
            'lat' => $lat, 'lng' => $lng, 'accuracy_m' => $accuracy, 'sample_id' => $id ?? (string) Str::uuid(),
            'recorded_at' => ($at ?? now())->copy()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ])['tracking'];
    }

    private function total(Driver $driver, string $column = 'total_m'): int
    {
        return (int) DB::table('driver_daily_distances')->where('driver_id', $driver->id)->sum($column);
    }

    /** Drives $steps readings of $meters each, northwards, 12 s apart. */
    private function advanceNorth(Driver $driver, float &$lat, int $steps, float $meters, float $accuracy = 8): void
    {
        for ($i = 0; $i < $steps; $i++) {
            $this->travel(12)->seconds();
            $lat += $meters / 111194.92664;
            $this->record($driver, $lat, 36.3, $accuracy);
        }
    }

    public static function drives(): array
    {
        return [
            'walk at 8 m' => ['walk 4.68 km', 8], 'walk at 25 m' => ['walk 4.68 km', 25], 'narrow streets' => ['narrow streets', 25],
            'network interruption' => ['network out 4 min', 8], 'late uploads' => ['uploads 30 s late', 15], 'out of order' => ['out of order 10%', 15],
            'duplicates' => ['duplicates 10%', 15], 'jumps' => ['jumps 2%, driving', 'varying'], 'parked' => ['parked 1 h', 25],
        ];
    }

    #[DataProvider('drives')]
    public function test_the_service_records_what_the_simulation_measures(string $scenario, int|string $accuracy): void
    {
        $this->travelTo(now()->startOfDay()->addHours(9));
        $start = now()->toImmutable();
        $driver = $this->driver($this->city());
        $drive = GpsSimulation::drive($scenario, $accuracy, 'mixed', 1);
        $ids = [];
        $reported = 0;
        foreach ($drive['readings'] as $r) {
            $this->travelTo($start->addMilliseconds((int) round($r['arrives'] * 1000)));
            $reported += $this->record($driver, $r['lat'], $r['lng'], $r['acc'], $ids[$r['id'].'|'.$r['at']] ??= (string) Str::uuid(), $start->addMilliseconds((int) round($r['at'] * 1000)))['distance_m'];
        }
        $expected = GpsSimulation::current(GpsSimulation::accepted($drive['readings']));
        $this->assertSame($expected['meters'], $this->total($driver));
        $this->assertSame($expected['meters'], $this->total($driver, 'idle_m'));
        $this->assertSame($expected['meters'], $reported);
    }

    public function test_a_slow_walk_at_25_m_accuracy_is_paid_on_the_trip_and_its_order(): void
    {
        $this->office();
        [$driver, $orders, $order, $admin] = $this->assignedOrder();
        $lat = 33.5;
        $this->record($driver, $lat, 36.3, 25);
        $orders->markPickedUp($order->fresh(), $driver);
        $this->advanceNorth($driver, $lat, 150, 15.6, 25); // 2,340 m; the previous rule recorded 0
        $orders->markDelivered($order->fresh(), $driver);
        $trip = app(DriverTripService::class)->finishWithoutReturn($driver);
        $this->assertEqualsWithDelta(2340, $trip->actual_distance_m, 100);
        $this->assertSame($trip->actual_distance_m, $trip->payable_distance_m);
        $this->assertSame('actual', $trip->distance_basis);
        $this->assertSame($trip->actual_distance_m, $this->total($driver));
        $this->assertLessThanOrEqual($trip->actual_distance_m, (int) DB::table('driver_order_distances')->where('order_id', $order->id)->sum('to_customer_m'));
        $this->assertEqualsWithDelta(2340, (int) DB::table('driver_order_distances')->where('order_id', $order->id)->sum('to_customer_m'), 100);
    }

    public function test_nothing_measured_after_the_return_was_chosen_changes_the_completed_trip(): void
    {
        $this->office();
        [$driver, $orders, $order] = $this->assignedOrder();
        $orders->markPickedUp($order->fresh(), $driver);
        $lat = 33.5;
        $this->record($driver, $lat, 36.3, 8);
        $this->advanceNorth($driver, $lat, 3, 100);
        $this->advanceNorth($driver, $lat, 2, 0); // at the customer
        $orders->markDelivered($order->fresh(), $driver);
        $this->advanceNorth($driver, $lat, 1, 100); // leaves: held until the next reading
        $this->assertSame(300, (int) $this->trip($driver)->actual_distance_m);
        $done = app(DriverTripService::class)->startReturn($driver->fresh());
        $row = fn () => collect(DB::table('driver_trips')->where('id', $done->id)->first())->except(['return_lock_attempts', 'updated_at'])->all();
        $frozen = $row();
        $this->advanceNorth($driver, $lat, 2, 100);
        app(DriverTripService::class)->finishWithoutReturn($driver->fresh()); // an older app's next step
        $this->assertEquals($frozen, $row());
        $this->assertSame(300, (int) $done->deliveryMeters());
        $this->assertSame(0, (int) $done->return_actual_distance_m);
    }

    public function test_nothing_is_added_to_a_completed_trip_nor_carried_into_the_next_one(): void
    {
        $this->office();
        [$driver, $orders, $order, $admin, $branch] = $this->assignedOrder();
        $orders->markPickedUp($order->fresh(), $driver);
        $lat = 33.5;
        $this->record($driver, $lat, 36.3, 25);
        $this->advanceNorth($driver, $lat, 4, 100, 25);
        $orders->markDelivered($order->fresh(), $driver);
        $first = app(DriverTripService::class)->finishWithoutReturn($driver);
        $frozen = DB::table('driver_trips')->where('id', $first->id)->first();
        $this->advanceNorth($driver, $lat, 4, 15, 25); // 60 m crept between the trips
        $second = $this->order($this->customer(), $branch, '9');
        $orders->accept($second, $admin, 20);
        $orders->assignDriver($second, $driver, $admin);
        $this->advanceNorth($driver, $lat, 3, 100, 25);
        $trip = $this->trip($driver);
        $this->assertNotSame($first->id, $trip->id);
        $this->assertSame(300, (int) $trip->actual_distance_m);
        $this->assertEquals($frozen, DB::table('driver_trips')->where('id', $first->id)->first());
    }

    public function test_a_new_work_session_another_device_or_another_driver_never_continues_the_movement(): void
    {
        $driver = $this->driver($this->city());
        $other = $this->driver($this->city());
        $lat = 33.5;
        $this->record($driver, $lat, 36.3, 8);
        $this->advanceNorth($driver, $lat, 2, 100);
        $this->assertSame(200, $this->total($driver));
        $this->assertSame(0, $this->total($other));
        foreach ([Driver::AVAILABILITY_OFFLINE, Driver::AVAILABILITY_AVAILABLE] as $availability) {
            $driver->refresh()->forceFill(['availability' => $availability])->save();
        }
        $this->travel(12)->seconds();
        $lat += 0.001;
        // An unusable first reading of the new session must not revive the old reference.
        $this->assertSame('poor_accuracy', $this->record($driver, $lat, 36.3, 80)['status']);
        $this->advanceNorth($driver, $lat, 1, 100);
        $this->assertSame(200, $this->total($driver));
        $this->advanceNorth($driver, $lat, 1, 100);
        $this->assertSame(300, $this->total($driver));

        $token = $driver->createToken('second-phone', ['driver', '*'])->plainTextToken;
        $this->travel(12)->seconds();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/driver/location', ['lat' => $lat + 0.001, 'lng' => 36.3, 'accuracy_m' => 8, 'sample_id' => (string) Str::uuid(), 'recorded_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')])
            ->assertOk()->assertJsonPath('data.tracking.status', 'baseline')->assertJsonPath('data.tracking.distance_m', 0);
        $this->assertSame(300, $this->total($driver));
    }

    public function test_a_state_stored_before_this_version_continues_without_a_jump(): void
    {
        $driver = $this->driver($this->city());
        $lat = 33.5;
        $this->record($driver, $lat, 36.3, 8);
        DB::table('driver_movement_states')->where('driver_id', $driver->id)->update(['track' => null]);
        $this->advanceNorth($driver, $lat, 1, 100);
        $this->assertSame(100, $this->total($driver));
        DB::table('driver_movement_states')->where('driver_id', $driver->id)->update(['track' => null, 'usable' => false]);
        $this->advanceNorth($driver, $lat, 1, 100);
        $this->assertSame(100, $this->total($driver));
    }

    public function test_two_active_orders_share_one_slow_drive(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(9)); // distances are stored per day: 12 minutes must not cross midnight
        [$driver, $orders, $one, $admin, $branch] = $this->assignedOrder();
        $two = $this->order($this->customer(), $branch, '9');
        DB::table('orders')->whereIn('id', [$one->id, $two->id])->update(['driver_id' => $driver->id, 'status' => 'picked_up', 'assigned_at' => now()->subMinutes(5), 'picked_up_at' => now()->subMinute()]);
        $lat = 33.5;
        $this->record($driver, $lat, 36.3, 25);
        $this->advanceNorth($driver, $lat, 60, 15.6, 25);
        $total = $this->total($driver);
        $this->assertEqualsWithDelta(936, $total, 100);
        $this->assertSame($total, $this->total($driver, 'on_order_m'));
        $this->assertSame($total, (int) $this->trip($driver)->actual_distance_m);
        $this->assertSame([$total, $total], DB::table('driver_order_distances')->where('driver_id', $driver->id)->pluck('shared_m')->map(fn ($m) => (int) $m)->all());
    }

    private function office(): void
    {
        $this->usd();
        app(PlatformSettingsService::class)->save(['office.lat' => '33.60', 'office.lng' => '36.30', 'office.arrival_radius_m' => 300, 'driver_pay.enabled' => true, 'office.driver_rate_per_km' => '1000'], $this->superAdmin());
        PlatformSettings::forgetMemo();
        Http::fake(['*' => Http::response([], 503)]); // no routing in these tests: a return lock stays pending
    }

    private function trip(Driver $driver): DriverTrip
    {
        return app(DriverTripService::class)->openTrip($driver->id);
    }

    private function assignedOrder(): array
    {
        $city = $this->city();
        $driver = $this->driver($city);
        $admin = $this->superAdmin();
        $branch = $this->branch($this->store(), $city);
        $order = $this->order($this->customer(), $branch, '9');
        $orders = app(OrderAdminService::class);
        $orders->accept($order, $admin, 20);
        $orders->assignDriver($order, $driver, $admin);

        return [$driver, $orders, $order, $admin, $branch];
    }
}
