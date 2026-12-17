<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Events\Realtime\DriverLocationUpdated;
use App\Filament\Pages\DriverMapPage;
use App\Models\Driver;
use App\Models\Order;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Maps\RoutePlanner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\WaffrliFixtures;

/**
 * WAFFRLI (2026-12-16) — operations map: driver states, filters, selected
 * driver routes per real order status, road routing with cache and
 * fallback, stale positions, permissions and both languages.
 */
class DriverOperationsMapTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['waffrli.routing.driver' => 'none', 'waffrli.routing.osrm_url' => null]);
    }

    protected function at(Driver $driver, float $lat, float $lng, int $minutesAgo = 0): Driver
    {
        Driver::whereKey($driver->id)->update(['last_lat' => $lat, 'last_lng' => $lng, 'last_location_at' => now()->subMinutes($minutesAgo)]);

        return $driver->fresh();
    }

    /** @return array<int, array<string, mixed>> markers keyed by driver id */
    protected function markers(array $set = []): array
    {
        $page = Livewire::test(DriverMapPage::class);
        foreach ($set as $key => $value) {
            $page->set($key, $value);
        }

        return collect($page->instance()->markers())->keyBy('id')->all();
    }

    protected function osrmOk(): void
    {
        Http::fake(['osrm.test/*' => Http::response([
            'code' => 'Ok',
            'routes' => [['distance' => 2345.6, 'duration' => 412.4, 'geometry' => ['type' => 'LineString', 'coordinates' => [[36.30, 33.50], [36.305, 33.505], [36.31, 33.51]]]]],
        ])]);
        config(['waffrli.routing.driver' => 'osrm', 'waffrli.routing.osrm_url' => 'https://osrm.test']);
    }

    public function test_marker_states_for_available_offline_to_store_to_customer_and_stale(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        $city = $this->city();
        $branch = $this->branch($this->store(), $city);
        $available = $this->at($this->driver($city), 33.50, 36.30);
        $offline = $this->at($this->driver($city, ['availability' => Driver::AVAILABILITY_OFFLINE]), 33.49, 36.29, 120);
        $toStore = $this->at($this->driver($city), 33.52, 36.32);
        $toCustomer = $this->at($this->driver($city), 33.53, 36.33);
        $stale = $this->at($this->driver($city), 33.54, 36.34, 45);
        $this->order($this->customer(), $branch, '9', ['status' => OrderStatus::Assigned, 'driver' => $toStore]);
        $this->order($this->customer(), $branch, '9', ['status' => OrderStatus::PickedUp, 'driver' => $toCustomer]);
        $this->order($this->customer(), $branch, '9', ['status' => OrderStatus::Assigned, 'driver' => $stale]);

        $default = $this->markers();
        $this->assertEqualsCanonicalizing([$toStore->id, $toCustomer->id, $stale->id], array_keys($default), 'Default view: active deliveries only, as before.');

        $all = $this->markers(['activeOnly' => false]);
        $this->assertSame(DriverMapPage::STATE_AVAILABLE, $all[$available->id]['state']);
        $this->assertSame(DriverMapPage::STATE_OFFLINE, $all[$offline->id]['state']);
        $this->assertTrue($all[$offline->id]['stale'], 'An old position is never live.');
        $this->assertSame(DriverMapPage::STATE_TO_STORE, $all[$toStore->id]['state']);
        $this->assertSame('assigned', $all[$toStore->id]['status']);
        $this->assertSame(DriverMapPage::STATE_TO_CUSTOMER, $all[$toCustomer->id]['state']);
        $this->assertSame('picked_up', $all[$toCustomer->id]['status']);
        $this->assertFalse($all[$toCustomer->id]['stale']);
        $this->assertTrue($all[$stale->id]['stale']);
        $this->assertNull($all[$available->id]['status']);
    }

    public function test_driver_city_availability_and_status_filters(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        $damascus = $this->city();
        $aleppo = $this->city(['name' => ['en' => 'Aleppo', 'ar' => 'حلب'], 'center_lat' => 36.2, 'center_lng' => 37.1]);
        $branch = $this->branch($this->store(), $damascus);
        $a = $this->at($this->driver($damascus), 33.50, 36.30);
        $b = $this->at($this->driver($aleppo), 36.20, 37.10);
        $off = $this->at($this->driver($aleppo, ['availability' => Driver::AVAILABILITY_OFFLINE]), 36.21, 37.11, 90);
        $busy = $this->at($this->driver($damascus), 33.51, 36.31);
        $this->order($this->customer(), $branch, '9', ['status' => OrderStatus::PickedUp, 'driver' => $busy]);

        $this->assertSame([$a->id], array_keys($this->markers(['activeOnly' => false, 'driverId' => $a->id])));
        $this->assertEqualsCanonicalizing([$b->id, $off->id], array_keys($this->markers(['activeOnly' => false, 'cityId' => $aleppo->id])));
        $this->assertSame([$off->id], array_keys($this->markers(['activeOnly' => false, 'cityId' => $aleppo->id, 'availability' => 'offline'])));
        $this->assertSame([$b->id], array_keys($this->markers(['activeOnly' => false, 'cityId' => $aleppo->id, 'availability' => 'online'])));
        $this->assertEqualsCanonicalizing([$a->id, $b->id, $off->id], array_keys($this->markers(['activeOnly' => false, 'status' => 'none'])));
        $this->assertSame([$busy->id], array_keys($this->markers(['activeOnly' => false, 'status' => 'picked_up'])));
        $this->assertSame([], $this->markers(['status' => 'assigned']));
    }

    public function test_route_before_pickup_goes_to_the_store_with_a_customer_preview(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        $this->osrmOk();
        $city = $this->city();
        $driver = $this->at($this->driver($city), 33.49, 36.29);
        $order = $this->order($this->customer(), $this->branch($this->store(), $city), '9', ['status' => OrderStatus::Assigned, 'driver' => $driver]);

        $route = Livewire::test(DriverMapPage::class)->instance()->route($order->id);

        $this->assertSame('assigned', $route['status']);
        $this->assertSame(['to_store', 'preview'], array_column($route['legs'], 'kind'));
        $this->assertSame('osrm', $route['legs'][0]['source']);
        $this->assertFalse($route['legs'][0]['approximate']);
        $this->assertSame(2346, $route['legs'][0]['distance_m']);
        $this->assertSame(412, $route['legs'][0]['duration_s']);
        $this->assertSame([33.5, 36.3], $route['legs'][0]['points'][0], 'OSRM lng,lat is converted to lat,lng.');

        $marker = collect(Livewire::test(DriverMapPage::class)->instance()->markers())->firstWhere('id', $driver->id);
        $this->assertSame(['lat' => 33.5, 'lng' => 36.3], $marker['orders'][0]['pickup']);
        $this->assertSame(['lat' => 33.51, 'lng' => 36.31], $marker['orders'][0]['delivery']);
        $this->assertStringContainsString('/admin/orders/'.$order->id, $marker['orders'][0]['url']);
        $this->assertNotNull($marker['url']);
    }

    public function test_route_after_pickup_goes_to_the_customer_and_ends_with_the_delivery(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        $this->osrmOk();
        $city = $this->city();
        $driver = $this->at($this->driver($city), 33.49, 36.29);
        $order = $this->order($this->customer(), $this->branch($this->store(), $city), '9', ['status' => OrderStatus::PickedUp, 'driver' => $driver]);
        $page = Livewire::test(DriverMapPage::class)->instance();

        $this->assertSame(['to_customer'], array_column($page->route($order->id)['legs'], 'kind'));

        foreach ([OrderStatus::Delivered, OrderStatus::Cancelled] as $final) {
            Order::whereKey($order->id)->update(['status' => $final->value]);
            $this->assertSame([], $page->route($order->id)['legs'], "No route once {$final->value}.");
            $this->assertNull(collect($page->markers())->firstWhere('id', $driver->id), 'Leaves the active-deliveries view.');
            $all = collect(Livewire::test(DriverMapPage::class)->set('activeOnly', false)->instance()->markers())->firstWhere('id', $driver->id);
            $this->assertSame(DriverMapPage::STATE_AVAILABLE, $all['state'], 'Marker keeps the driver availability.');
            $this->assertSame([], $all['orders']);
        }
    }

    public function test_several_active_orders_are_listed_without_an_invented_sequence(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        $city = $this->city();
        $branch = $this->branch($this->store(), $city);
        $driver = $this->at($this->driver($city), 33.49, 36.29);
        $first = $this->order($this->customer(), $branch, '9', ['status' => OrderStatus::Assigned, 'driver' => $driver]);
        $second = $this->order($this->customer(), $branch, '9', ['status' => OrderStatus::PickedUp, 'driver' => $driver]);
        Order::whereKey($first->id)->update(['assigned_at' => now()->subMinutes(10)]);
        Order::whereKey($second->id)->update(['assigned_at' => now()->subMinutes(5)]);

        $marker = collect(Livewire::test(DriverMapPage::class)->instance()->markers())->firstWhere('id', $driver->id);
        $this->assertSame([$first->id, $second->id], array_column($marker['orders'], 'id'), 'By assignment time, as stored.');
        $this->assertSame(DriverMapPage::STATE_TO_CUSTOMER, $marker['state']);
        $page = Livewire::test(DriverMapPage::class)->instance();
        $this->assertSame(['to_store', 'preview'], array_column($page->route($first->id)['legs'], 'kind'));
        $this->assertSame(['to_customer'], array_column($page->route($second->id)['legs'], 'kind'));
    }

    public function test_missing_or_stale_gps_and_missing_destinations_give_no_driver_leg(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        $city = $this->city();
        $branch = $this->branch($this->store(), $city);
        $none = $this->driver($city);
        $old = $this->at($this->driver($city), 33.49, 36.29, 60);
        $noPosition = $this->order($this->customer(), $branch, '9', ['status' => OrderStatus::PickedUp, 'driver' => $none]);
        $stale = $this->order($this->customer(), $branch, '9', ['status' => OrderStatus::Assigned, 'driver' => $old]);
        $page = Livewire::test(DriverMapPage::class)->instance();

        $this->assertSame([], $page->route($noPosition->id)['legs']);
        $this->assertSame(['preview'], array_column($page->route($stale->id)['legs'], 'kind'), 'Only the store-to-customer preview; never a leg from an old position.');
        $markers = collect($page->markers())->keyBy('id');
        $this->assertNull($markers[$none->id]['lat']);
        $this->assertTrue($markers[$none->id]['stale']);

        Order::whereKey($stale->id)->update(['delivery_lat' => null, 'delivery_lng' => null]);
        $this->at($old, 33.49, 36.29);
        $this->assertSame(['to_store'], array_column($page->route($stale->id)['legs'], 'kind'));
        $this->assertSame([], $page->route(999999)['legs']);
    }

    public function test_routing_failure_falls_back_to_a_flagged_straight_line_without_eta(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        config(['waffrli.routing.driver' => 'osrm', 'waffrli.routing.osrm_url' => 'https://osrm.test']);
        Http::fake(['osrm.test/*' => Http::response('down', 503)]);
        $city = $this->city();
        $driver = $this->at($this->driver($city), 33.49, 36.29);
        $order = $this->order($this->customer(), $this->branch($this->store(), $city), '9', ['status' => OrderStatus::PickedUp, 'driver' => $driver]);

        $leg = Livewire::test(DriverMapPage::class)->instance()->route($order->id)['legs'][0];

        $this->assertSame('straight_line', $leg['source']);
        $this->assertTrue($leg['approximate']);
        $this->assertNull($leg['duration_s'], 'No invented travel time.');
        $this->assertSame((int) round(RoutePlanner::haversine([33.49, 36.29], [33.51, 36.31])), $leg['distance_m']);
        $this->assertCount(2, $leg['points']);

        config(['waffrli.routing.driver' => 'none']);
        $this->assertTrue(app(RoutePlanner::class)->plan([33.49, 36.29], [33.51, 36.31])['approximate'], 'No provider configured: straight line.');
    }

    public function test_routes_are_cached_and_small_gps_moves_reuse_them(): void
    {
        $this->osrmOk();
        $planner = app(RoutePlanner::class);
        // Same ~11 m cell (4 decimals).
        $planner->plan([33.490001, 36.290001], [33.51, 36.31]);
        $planner->plan([33.490012, 36.290014], [33.51, 36.31]);
        Http::assertSentCount(1);
        $this->assertStringNotContainsString('osrm.test', json_encode($planner->plan([33.49, 36.29], [33.51, 36.31])), 'The provider URL is not in the result.');

        $planner->plan([33.50, 36.30], [33.51, 36.31]);
        Http::assertSentCount(2);
        $planner->plan([33.50, 36.30], [33.52, 36.32]);
        Http::assertSentCount(3);
    }

    public function test_a_gps_report_is_broadcast_to_the_map_channel(): void
    {
        Event::fake([DriverLocationUpdated::class]);
        $city = $this->city();
        $driver = $this->driver($city);
        $order = $this->order($this->customer(), $this->branch($this->store(), $city), '9', ['status' => OrderStatus::Assigned, 'driver' => $driver]);

        app(DriverDeliveryService::class)->updateLocation($driver, 33.4321, 36.1234);

        Event::assertDispatched(DriverLocationUpdated::class, fn ($e) => $e->driverId === $driver->id && $e->lat === 33.4321
            && in_array('private-admin.drivers-map', array_map(fn ($c) => $c->name, $e->broadcastOn()), true) && in_array($order->id, $e->orderIds, true));
        $this->actingAsAdmin($this->superAdmin());
        $marker = collect(Livewire::test(DriverMapPage::class)->instance()->markers())->firstWhere('id', $driver->id);
        $this->assertSame([33.4321, 36.1234, false], [$marker['lat'], $marker['lng'], $marker['stale']]);
    }

    public function test_customer_location_and_links_follow_permissions(): void
    {
        $city = $this->city();
        $driver = $this->at($this->driver($city), 33.49, 36.29);
        $order = $this->order($this->customer(), $this->branch($this->store(), $city), '9', ['status' => OrderStatus::Assigned, 'driver' => $driver]);

        $this->actingAsAdmin($this->employee(['drivers.track']));
        $marker = collect(Livewire::test(DriverMapPage::class)->instance()->markers())->firstWhere('id', $driver->id);
        $this->assertNull($marker['orders'][0]['delivery'], 'No customer location without orders.view.');
        $this->assertNull($marker['orders'][0]['url']);
        $this->assertNull($marker['url']);
        $this->assertNotNull($marker['orders'][0]['pickup']);
        $this->assertSame(['to_store'], array_column(Livewire::test(DriverMapPage::class)->instance()->route($order->id)['legs'], 'kind'), 'No preview to the hidden customer location.');
        $this->assertStringNotContainsString('33.51', json_encode(Livewire::test(DriverMapPage::class)->instance()->route($order->id)));

        $this->actingAsAdmin($this->employee(['drivers.track', 'orders.view']));
        $marker = collect(Livewire::test(DriverMapPage::class)->instance()->markers())->firstWhere('id', $driver->id);
        $this->assertSame(['lat' => 33.51, 'lng' => 36.31], $marker['orders'][0]['delivery']);

        $this->actingAsAdmin($this->employee(['orders.view']));
        Livewire::test(DriverMapPage::class)->assertForbidden();
        $this->get(DriverMapPage::getUrl())->assertForbidden();
    }

    public function test_page_renders_filters_legend_and_cars_in_both_languages(): void
    {
        $city = $this->city();
        $driver = $this->at($this->driver($city, ['name' => '<b>x</b>']), 33.49, 36.29);
        $this->order($this->customer(), $this->branch($this->store(), $city), '9', ['status' => OrderStatus::Assigned, 'driver' => $driver]);
        $admin = $this->superAdmin();
        $this->actingAsAdmin($admin);

        foreach (['en', 'ar'] as $locale) {
            $admin->forceFill(['locale' => $locale])->save();
            app()->setLocale($locale);
            $html = $this->get(DriverMapPage::getUrl())->assertOk()->getContent();
            foreach (['driver-map-driver', 'driver-map-city', 'driver-map-availability', 'driver-map-status', 'driver-map-active-only', 'driver-map-legend', 'driver-map-panel', 'waffrliOpsMap'] as $hook) {
                $this->assertStringContainsString($hook, $html, "{$locale}: {$hook}");
            }
            foreach (['available', 'to_store', 'to_customer', 'offline', 'stale'] as $state) {
                $this->assertStringContainsString(e(__('admin.driver_map.state.'.$state, [], $locale)), $html);
            }
            $this->assertStringNotContainsString('<b>x</b>', $html);
        }
        $this->assertNotSame(__('admin.driver_map.state.to_store', [], 'en'), __('admin.driver_map.state.to_store', [], 'ar'));
    }
}
