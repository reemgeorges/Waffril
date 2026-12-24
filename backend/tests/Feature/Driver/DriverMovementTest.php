<?php

namespace Tests\Feature\Driver;

use App\Enums\OrderStatus;
use App\Models\Driver;
use App\Services\Driver\DriverMovementReport;
use App\Services\Driver\DriverMovementService;
use App\Services\Order\OrderAdminService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

class DriverMovementTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private function sample(float $lat, float $accuracy = 5): array
    {
        return ['lat' => $lat, 'lng' => 36.3, 'accuracy_m' => $accuracy, 'sample_id' => (string) Str::uuid(), 'recorded_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')];
    }

    public function test_new_idle_tracking_is_opt_in_and_retries_do_not_add_distance(): void
    {
        $driver = $this->driver($this->city());
        $token = $driver->createToken('movement-test', ['driver', '*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/driver/location', ['lat' => 33.5, 'lng' => 36.3])->assertStatus(409);
        $this->withToken($token)->postJson('/api/v1/driver/location', $this->sample(33.5))->assertOk()->assertJsonPath('data.tracking.status', 'baseline');
        $this->travel(15)->seconds();
        $point = $this->sample(33.501);
        $this->withToken($token)->postJson('/api/v1/driver/location', $point)->assertOk()->assertJsonPath('data.tracking.distance_m', 111);
        $this->withToken($token)->postJson('/api/v1/driver/location', $point)->assertOk()->assertJsonPath('data.tracking.status', 'duplicate');
        $this->assertSame(111, (int) DB::table('driver_daily_distances')->where('driver_id', $driver->id)->sum('idle_m'));
        $this->travel(15)->seconds();
        $driver->refresh()->forceFill(['availability' => Driver::AVAILABILITY_OFFLINE])->save();
        $this->withToken($token)->postJson('/api/v1/driver/location', $this->sample(33.502))->assertStatus(409);
        $driver->refresh()->forceFill(['availability' => Driver::AVAILABILITY_AVAILABLE])->save();
        $this->withToken($token)->postJson('/api/v1/driver/location', $this->sample(33.502))->assertOk()->assertJsonPath('data.tracking.status', 'baseline');
        $this->assertSame(111, (int) DB::table('driver_daily_distances')->where('driver_id', $driver->id)->sum('total_m'));
    }

    public function test_order_phases_and_report_keep_quote_distance_separate(): void
    {
        $city = $this->city();
        $driver = $this->driver($city);
        $admin = $this->superAdmin();
        $order = $this->order($this->customer(), $this->branch($this->store(), $city), '9');
        $orders = app(OrderAdminService::class);
        $orders->accept($order, $admin, 20);
        $orders->assignDriver($order, $driver, $admin);
        $movement = app(DriverMovementService::class);
        $movement->record($driver, $this->sample(33.5));
        $this->travel(15)->seconds();
        $movement->record($driver, $this->sample(33.501));
        $orders->markPickedUp($order->fresh(), $driver);
        $this->travel(15)->seconds();
        $movement->record($driver, $this->sample(33.502)); // boundary not attributed to an order phase
        $this->travel(15)->seconds();
        $movement->record($driver, $this->sample(33.503));
        $report = app(DriverMovementReport::class)->order($order->id);
        $this->assertSame(111, $report['to_pickup_m']);
        $this->assertSame(111, $report['to_customer_m']);
        $this->assertSame(333, (int) DB::table('driver_daily_distances')->where('driver_id', $driver->id)->sum('total_m'));
        $this->assertSame(1.2, (float) $order->fresh()->delivery_distance_km);
        $this->assertSame(OrderStatus::PickedUp, $order->fresh()->status);
    }

    public function test_overlapping_orders_do_not_double_driver_total(): void
    {
        $city = $this->city();
        $driver = $this->driver($city);
        $branch = $this->branch($this->store(), $city);
        $one = $this->order($this->customer(), $branch, '9');
        $two = $this->order($this->customer(), $branch, '9');
        // Construct the overlapping state explicitly; dispatch policy is not under test.
        DB::table('orders')->whereIn('id', [$one->id, $two->id])->update(['driver_id' => $driver->id, 'status' => 'assigned', 'assigned_at' => now()->subMinute()]);
        $movement = app(DriverMovementService::class);
        $movement->record($driver, $this->sample(33.5));
        $this->travel(15)->seconds();
        $movement->record($driver, $this->sample(33.501));
        $this->assertSame(111, (int) DB::table('driver_daily_distances')->where('driver_id', $driver->id)->sum('total_m'));
        $this->assertSame(222, (int) DB::table('driver_order_distances')->where('driver_id', $driver->id)->sum('shared_m'));
    }
}
