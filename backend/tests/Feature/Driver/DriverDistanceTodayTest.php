<?php

namespace Tests\Feature\Driver;

use App\Models\Driver;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

class DriverDistanceTodayTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private const URI = '/api/v1/driver/distance/today';

    private function token(Driver $driver): string
    {
        return $driver->createToken('distance-test', ['driver', '*'])->plainTextToken;
    }

    private function api(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_today_is_platform_date_and_only_authenticated_driver_totals_are_returned(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 22:30:00', 'UTC'));
        $this->assertSame('Asia/Damascus', PlatformSettings::timezone());
        $city = $this->city();
        $one = $this->driver($city, ['availability' => Driver::AVAILABILITY_OFFLINE]);
        $two = $this->driver($city);
        DB::table('driver_daily_distances')->insert([
            ['driver_id' => $one->id, 'business_date' => '2026-12-10', 'total_m' => 24500, 'on_order_m' => 18000, 'idle_m' => 6000, 'transition_m' => 500, 'segments' => 145],
            ['driver_id' => $one->id, 'business_date' => '2026-12-09', 'total_m' => 900, 'on_order_m' => 900, 'idle_m' => 0, 'transition_m' => 0, 'segments' => 1],
            ['driver_id' => $two->id, 'business_date' => '2026-12-10', 'total_m' => 1234, 'on_order_m' => 0, 'idle_m' => 1234, 'transition_m' => 0, 'segments' => 2],
        ]);
        $this->api($this->token($one))->getJson(self::URI.'?driver_id='.$two->id.'&date=2026-12-09')
            ->assertOk()->assertExactJson([
                'data' => ['date' => '2026-12-10', 'timezone' => 'Asia/Damascus', 'total_m' => 24500, 'on_order_m' => 18000, 'idle_m' => 6000, 'transition_m' => 500, 'segments' => 145],
                'status' => true, 'error' => null, 'statusCode' => 200,
            ]);
        $this->api($this->token($two))->getJson(self::URI)->assertOk()->assertJsonPath('data.total_m', 1234);
        $this->assertSame(3, DB::table('driver_daily_distances')->count());
    }

    public function test_missing_daily_row_returns_zero_and_does_not_create_a_row(): void
    {
        $driver = $this->driver($this->city());
        $this->api($this->token($driver))->getJson(self::URI)->assertOk()
            ->assertJsonPath('data.total_m', 0)->assertJsonPath('data.on_order_m', 0)
            ->assertJsonPath('data.idle_m', 0)->assertJsonPath('data.transition_m', 0)
            ->assertJsonPath('data.segments', 0);
        $this->assertSame(0, DB::table('driver_daily_distances')->count());
    }

    public function test_guard_isolation_and_inactive_driver(): void
    {
        $this->getJson(self::URI)->assertStatus(401);
        $customer = $this->customer();
        $this->api($customer->createToken('t', ['user', '*'])->plainTextToken)->getJson(self::URI)->assertStatus(401);
        $admin = $this->superAdmin();
        $this->api($admin->createToken('t', ['admin', '*'])->plainTextToken)->getJson(self::URI)->assertStatus(401);
        $driver = $this->driver($this->city(), ['is_active' => false]);
        $this->api($this->token($driver))->getJson(self::URI)->assertStatus(403);
    }
}
