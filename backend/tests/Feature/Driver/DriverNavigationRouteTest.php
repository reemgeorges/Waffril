<?php

namespace Tests\Feature\Driver;

use App\Enums\OrderStatus;
use App\Filament\Pages\DriverMapPage;
use App\Models\Driver;
use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

/**
 * WAFFRLI (2026-12-17) — driver navigation route: legs from the real order
 * status, ownership, GPS fix quality, OSRM road data with steps and
 * annotations, cache, failures, rate limit, and consistency with the admin
 * operations map.
 */
class DriverNavigationRouteTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('driver-route');
        config(['waffrli.routing.driver' => 'osrm', 'waffrli.routing.osrm_url' => 'http://waffrli-osrm:5000']);
    }

    protected function osrm(): void
    {
        Http::fake(['waffrli-osrm:5000/*' => Http::response([
            'code' => 'Ok',
            'routes' => [[
                'distance' => 2345.6, 'duration' => 412.4,
                'geometry' => ['type' => 'LineString', 'coordinates' => [[36.29, 33.49], [36.30, 33.50], [36.31, 33.51]]],
                'legs' => [[
                    'annotation' => ['distance' => [1200.1, 1145.5], 'duration' => [200.2, 212.2]],
                    'steps' => [
                        ['name' => 'Baghdad Street', 'distance' => 1200.1, 'duration' => 200.2, 'maneuver' => ['type' => 'depart', 'bearing_after' => 45, 'location' => [36.29, 33.49]]],
                        ['name' => '', 'distance' => 1145.5, 'duration' => 212.2, 'maneuver' => ['type' => 'turn', 'modifier' => 'left', 'location' => [36.30, 33.50]]],
                        ['name' => '', 'distance' => 0, 'duration' => 0, 'maneuver' => ['type' => 'arrive', 'location' => [36.31, 33.51]]],
                    ],
                ]],
            ]],
        ])]);
    }

    protected function tokenFor(Driver $driver): string
    {
        $driver->forceFill(['password' => 'test-only-password-1'])->save();

        return $this->postJson('/api/v1/driver/login', ['phone' => $driver->phone, 'password' => 'test-only-password-1'])->assertOk()->json('data.token');
    }

    protected function api(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    protected function fix(array $override = []): array
    {
        return array_merge(['lat' => 33.49, 'lng' => 36.29, 'accuracy_m' => 8, 'recorded_at' => now()->toIso8601String()], $override);
    }

    /** @return array{0: Driver, 1: Order, 2: string} */
    protected function delivery(OrderStatus $status = OrderStatus::Assigned): array
    {
        $city = $this->city();
        $driver = $this->driver($city);
        $order = $this->order($this->customer(), $this->branch($this->store(), $city), '9', ['status' => $status, 'driver' => $driver]);

        return [$driver, $order, $this->tokenFor($driver)];
    }

    protected function route(string $token, Order $order, array $query = [])
    {
        return $this->api($token)->getJson("/api/v1/driver/orders/{$order->id}/route".($query ? '?'.http_build_query($query) : ''));
    }

    public function test_assigned_order_routes_to_the_store_on_roads_with_steps_and_annotations(): void
    {
        $this->osrm();
        [, $order, $token] = $this->delivery();

        $route = $this->route($token, $order, $this->fix())->assertOk()->json('data.route');

        $this->assertTrue($route['available']);
        $this->assertSame(['to_store', 'assigned', 'osrm', 'estimated_without_traffic'], [$route['leg'], $route['order_status'], $route['source'], $route['eta_kind']]);
        $this->assertSame(['lat' => 33.5, 'lng' => 36.3, 'kind' => 'store_branch'], $route['destination']);
        $this->assertSame('device', $route['origin']['source']);
        $this->assertSame([2346, 412], [$route['distance_m'], $route['duration_s']]);
        $this->assertSame([[33.49, 36.29], [33.5, 36.3], [33.51, 36.31]], $route['geometry']);
        $this->assertSame([1200.1, 1145.5], $route['annotations']['distance']);
        $this->assertSame([200.2, 212.2], $route['annotations']['duration']);
        $this->assertSame(['depart', 'turn', 'arrive'], array_column($route['steps'], 'type'));
        $this->assertSame(['left', 'Baghdad Street'], [$route['steps'][1]['modifier'], $route['steps'][0]['name']]);
        $this->assertNull($route['straight_line_distance_m']);
        $this->assertNotNull($route['eta_at']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/route/v1/driving/36.290000,33.490000;36.300000,33.500000') && str_contains($r->url(), 'steps=true') && str_contains($r->url(), 'annotations=distance%2Cduration'));
    }

    public function test_after_pickup_the_route_goes_to_the_customer_and_ends_with_the_delivery(): void
    {
        $this->osrm();
        [, $order, $token] = $this->delivery(OrderStatus::PickedUp);

        $route = $this->route($token, $order, $this->fix())->assertOk()->json('data.route');
        $this->assertSame(['to_customer', 'customer'], [$route['leg'], $route['destination']['kind']]);
        $this->assertSame([33.51, 36.31], [$route['destination']['lat'], $route['destination']['lng']]);

        foreach ([OrderStatus::Delivered, OrderStatus::Cancelled] as $final) {
            Order::whereKey($order->id)->update(['status' => $final->value]);
            $this->route($token, $order, $this->fix())->assertStatus(409)->assertJsonPath('error', __('messages.driver.navigation_ended'));
        }
    }

    public function test_ownership_and_authentication(): void
    {
        $this->osrm();
        [, $order] = $this->delivery();
        [, , $otherToken] = $this->delivery();
        $this->route($otherToken, $order, $this->fix())->assertStatus(404);
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->getJson("/api/v1/driver/orders/{$order->id}/route")->assertStatus(401);
        Http::assertNothingSent();
    }

    public function test_gps_fix_quality_is_enforced(): void
    {
        $this->osrm();
        [$driver, $order, $token] = $this->delivery();

        $reason = fn (array $q) => $this->route($token, $order, $q)->assertOk()->json('data.route.reason');
        $this->assertSame('mocked_location', $reason($this->fix(['is_mocked' => 1])));
        $this->assertSame('stale_fix', $reason($this->fix(['recorded_at' => now()->subSeconds(31)->toIso8601String()])));
        $this->assertSame('inaccurate_fix', $reason($this->fix(['accuracy_m' => 51])));
        $this->assertSame('invalid_coordinates', $reason($this->fix(['lat' => 0, 'lng' => 0])));

        // No fix sent: the last reported position, only while recent.
        Driver::whereKey($driver->id)->update(['last_lat' => 33.49, 'last_lng' => 36.29, 'last_location_at' => now()->subSeconds(60)]);
        $this->assertSame('no_recent_fix', $reason([]));
        Driver::whereKey($driver->id)->update(['last_location_at' => now()->subSeconds(5)]);
        $route = $this->route($token, $order)->assertOk()->json('data.route');
        $this->assertTrue($route['available']);
        $this->assertSame('last_reported', $route['origin']['source']);

        $this->route($token, $order, ['lat' => 95, 'lng' => 36.29, 'accuracy_m' => 5, 'recorded_at' => now()->toIso8601String()])->assertStatus(400);
        $this->route($token, $order, ['lat' => 33.49])->assertStatus(400);
        Http::assertSentCount(1);
    }

    public function test_router_failure_never_returns_a_straight_line_as_a_road(): void
    {
        [, $order, $token] = $this->delivery();
        foreach ([Http::response('down', 503), Http::response(['code' => 'NoRoute']), Http::response(['code' => 'Ok', 'routes' => [['geometry' => ['coordinates' => 'bad']]]])] as $answer) {
            Cache::flush();
            Http::fake(['waffrli-osrm:5000/*' => $answer]);
            $route = $this->route($token, $order, $this->fix())->assertOk()->json('data.route');
            $this->assertFalse($route['available']);
            $this->assertSame('routing_unavailable', $route['reason']);
            $this->assertNull($route['distance_m']);
            $this->assertNull($route['duration_s']);
            $this->assertNull($route['geometry']);
            $this->assertGreaterThan(0, $route['straight_line_distance_m'], 'Named as straight line, separately.');
        }

        config(['waffrli.routing.driver' => 'none']);
        $this->assertSame('routing_unavailable', $this->route($token, $order, $this->fix())->json('data.route.reason'));
    }

    public function test_routes_are_cached(): void
    {
        $this->osrm();
        [, $order, $token] = $this->delivery();
        $this->route($token, $order, $this->fix())->assertOk();
        $this->route($token, $order, $this->fix(['lat' => 33.490004]))->assertOk();
        Http::assertSentCount(1);
    }

    public function test_route_requests_are_rate_limited_per_driver(): void
    {
        $this->osrm();
        config(['waffrli.routing.driver_requests_per_minute' => 3]);
        [, $order, $token] = $this->delivery();
        foreach (range(1, 3) as $i) {
            $this->route($token, $order, $this->fix())->assertOk();
        }
        $this->route($token, $order, $this->fix())->assertStatus(429);
    }

    public function test_dashboard_and_driver_app_get_the_same_road_route(): void
    {
        $this->osrm();
        [$driver, $order, $token] = $this->delivery();
        Driver::whereKey($driver->id)->update(['last_lat' => 33.49, 'last_lng' => 36.29, 'last_location_at' => now()]);

        $app = $this->route($token, $order)->assertOk()->json('data.route');
        $this->actingAsAdmin($this->superAdmin());
        $map = Livewire::test(DriverMapPage::class)->instance()->route($order->id)['legs'][0];

        $this->assertSame('to_store', $map['kind']);
        $this->assertSame([$app['distance_m'], $app['duration_s'], $app['geometry']], [$map['distance_m'], $map['duration_s'], $map['points']]);
    }

    public function test_distance_labels_are_additive_and_money_is_unchanged(): void
    {
        $this->osrm();
        [$driver, $order, $token] = $this->delivery();
        Driver::whereKey($driver->id)->update(['last_lat' => 33.49, 'last_lng' => 36.29, 'last_location_at' => now()]);
        $before = Order::find($order->id)->only(['total', 'delivery_fee', 'delivery_fee_original', 'subtotal', 'delivery_distance_km']);

        $data = $this->api($token)->getJson("/api/v1/driver/orders/{$order->id}")->assertOk()->json('data.order');
        $this->assertSame(1.2, $data['delivery']['distance_km'], 'Unchanged meaning and value.');
        $this->assertSame(['store_to_customer', 'straight_line'], [$data['delivery']['distance_kind'], $data['delivery']['distance_basis']]);
        $this->assertSame('straight_line', $data['branch']['driver_distance']['basis']);
        $this->assertGreaterThan(1000, $data['branch']['driver_distance']['straight_line_m']);

        $this->route($token, $order, $this->fix())->assertOk();
        $this->assertSame($before, Order::find($order->id)->only(['total', 'delivery_fee', 'delivery_fee_original', 'subtotal', 'delivery_distance_km']));
    }
}
