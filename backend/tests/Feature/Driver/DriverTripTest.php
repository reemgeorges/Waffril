<?php

namespace Tests\Feature\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\DriverMapPage;
use App\Filament\Resources\Drivers\Pages\ListDrivers;
use App\Filament\Resources\DriverTrips\Pages\ListDriverTrips;
use App\Filament\Resources\DriverTrips\Pages\ViewDriverTrip;
use App\Models\AdminAuditLog;
use App\Models\City;
use App\Models\Driver;
use App\Models\DriverTrip;
use App\Models\DriverTripOrder;
use App\Models\Order;
use App\Services\Driver\DriverDistanceTotals;
use App\Services\Driver\DriverMovementService;
use App\Services\Driver\DriverRecommendationService;
use App\Services\Driver\DriverTripService;
use App\Services\Order\OrderAdminService;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Settings\PlatformSettings;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

/**
 * 2026-12-20 — driver trips: multiple simultaneous orders in one trip,
 * optional return to the office, distances counted once, earnings from a
 * snapshotted admin policy and a duplicate-proof settlement.
 */
class DriverTripTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    protected City $cityModel;

    protected Driver $driverModel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cityModel = $this->city();
        $this->driverModel = $this->driver($this->cityModel);
        $this->settings(['office.name' => 'Head office', 'office.lat' => 33.5, 'office.lng' => 36.3, 'office.arrival_radius_m' => 300]);
    }

    protected function settings(array $values): void
    {
        app(PlatformSettingsService::class)->save($values, $this->superAdmin());
        PlatformSettings::forgetMemo();
    }

    protected function enablePay(array $extra = []): void
    {
        $this->usd();
        $this->settings($extra + [
            'driver_pay.enabled' => true, 'office.driver_rate_per_km' => '1000', 'driver_pay.base_per_trip' => '500',
            'driver_pay.per_delivery' => '100', 'driver_pay.pay_return_distance' => true,
        ]);
    }

    protected function sample(float $lat, float $lng = 36.3): array
    {
        return ['lat' => $lat, 'lng' => $lng, 'accuracy_m' => 5, 'sample_id' => (string) Str::uuid(), 'recorded_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')];
    }

    protected function move(float $lat): void
    {
        $this->travel(15)->seconds();
        app(DriverMovementService::class)->record($this->driverModel->fresh(), $this->sample($lat));
    }

    protected function assignedOrder(?Driver $driver = null): Order
    {
        $order = $this->order($this->customer(), $this->branch($this->store(), $this->cityModel), '9');
        $orders = app(OrderAdminService::class);
        $orders->accept($order, $this->superAdmin(), 20);
        $orders->assignDriver($order->fresh(), $driver ?? $this->driverModel, $this->superAdmin());

        return $order->fresh();
    }

    protected function deliver(Order $order): void
    {
        $orders = app(OrderAdminService::class);
        $orders->markPickedUp($order->fresh(), $this->driverModel);
        $orders->markDelivered($order->fresh(), $this->driverModel);
    }

    protected function token(): string
    {
        $token = $this->driverModel->createToken('trip-test', ['driver', '*'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $token;
    }

    public function test_multiple_orders_share_one_trip_and_shared_distance_counts_once(): void
    {
        app(DriverMovementService::class)->record($this->driverModel, $this->sample(33.5)); // at the office
        $first = $this->assignedOrder();
        $second = $this->assignedOrder(); // the busy driver is still eligible

        $trip = DriverTrip::query()->sole();
        $this->assertSame(DriverTrip::START_OFFICE, $trip->start_source);
        $this->assertSame([$first->id, $second->id], $trip->tripOrders()->pluck('order_id')->all());
        $this->assertSame([1, 2], $trip->tripOrders()->pluck('sequence')->all());

        $this->move(33.501);
        $this->move(33.502);
        $this->assertSame(222, $trip->fresh()->actual_distance_m, 'Two orders on board: the shared segment is counted once.');
        $this->assertSame(222, (int) DB::table('driver_daily_distances')->where('driver_id', $this->driverModel->id)->sum('total_m'));

        $this->deliver($first);
        $this->assertSame(DriverTrip::STATUS_ACTIVE, $trip->fresh()->status, 'Delivering an order never completes the trip.');
        $token = $this->token();
        $this->withToken($token)->getJson('/api/v1/driver/trip')->assertOk()
            ->assertJsonPath('data.trip.phase', 'delivering')
            ->assertJsonPath('data.trip.current_destination.order_id', $second->id)
            ->assertJsonPath('data.trip.orders.0.outcome', 'delivered')
            ->assertJsonPath('data.trip.distances.actual_kind', 'gps_validated');

        $this->deliver($second);
        $this->withToken($token)->getJson('/api/v1/driver/trip')->assertOk()
            ->assertJsonPath('data.trip.phase', 'awaiting_return_decision')
            ->assertJsonPath('data.trip.allowed_actions', ['return_to_office', 'finish_without_return']);
    }

    protected float $osrmMeters = 2345.6;

    protected int $osrmCalls = 0;

    protected bool $osrmFaked = false;

    /** OSRM answering $meters / 412.4 s for every route (2026-12-23 locked return); the answer can change. */
    protected function osrm(float $meters = 2345.6): void
    {
        config(['waffrli.routing.driver' => 'osrm', 'waffrli.routing.osrm_url' => 'http://waffrli-osrm:5000']);
        $this->osrmMeters = $meters;
        cache()->flush(); // RoutePlanner caches routes; each scenario starts clean
        if ($this->osrmFaked) {
            return;
        }
        $this->osrmFaked = true;
        Http::fake(['waffrli-osrm:5000/*' => function () {
            $this->osrmCalls++;

            return Http::response([
                'code' => 'Ok',
                'routes' => [['distance' => $this->osrmMeters, 'duration' => 412.4,
                    'geometry' => ['type' => 'LineString', 'coordinates' => [[36.3, 33.502], [36.3, 33.501], [36.3, 33.5]]]]],
            ]);
        }]);
    }

    /** Delivers two orders with 222 m of validated GPS, leaving the trip awaiting the return decision. */
    protected function deliveredTrip(): DriverTrip
    {
        app(DriverMovementService::class)->record($this->driverModel, $this->sample(33.5));
        $a = $this->assignedOrder();
        $b = $this->assignedOrder();
        $this->move(33.501);  // 111 m out
        $this->move(33.502);  // 111 m
        $this->deliver($a);
        $this->deliver($b);

        return DriverTrip::query()->sole();
    }

    /** A return chosen before 2026-12-30: locked, but the trip still open until the driver arrives or ends it. */
    protected function returningFromAnOlderVersion(array $fix): DriverTrip
    {
        $trip = app(DriverTripService::class)->startReturn($this->driverModel, $fix);
        DriverTrip::query()->whereKey($trip->id)->update([
            'status' => DriverTrip::STATUS_RETURNING, 'completion' => null, 'completed_at' => null, 'end_lat' => null, 'end_lng' => null,
            'pay_policy' => null, 'payable_distance_m' => null, 'distance_basis' => null, 'earnings_breakdown' => null,
            'earnings_amount' => null, 'total_amount' => null, 'settlement_status' => DriverTrip::SETTLEMENT_NA,
        ]);

        return $trip->refresh();
    }

    protected function fix(float $lat = 33.502, float $lng = 36.3): array
    {
        return ['lat' => $lat, 'lng' => $lng, 'accuracy_m' => 8, 'recorded_at' => now()->toIso8601String()];
    }

    public function test_return_locks_the_osrm_distance_immediately_and_pays_it_on_direct_return(): void
    {
        $this->enablePay();
        $this->osrm();
        $this->deliveredTrip();

        $token = $this->token();
        $this->withToken($token)->postJson('/api/v1/driver/trip/return', $this->fix())->assertOk()
            ->assertJsonPath('data.message', __('messages.driver.trip.return_recorded'))
            ->assertJsonPath('data.trip.status', 'completed')
            ->assertJsonPath('data.trip.completion', 'return_locked')
            ->assertJsonPath('data.trip.current_destination', null)
            ->assertJsonPath('data.trip.return_lock.status', 'locked')
            ->assertJsonPath('data.trip.return_lock.distance_m', 2346)
            ->assertJsonPath('data.trip.return_lock.source', 'osrm')
            ->assertJsonPath('data.trip.return_lock.origin.lat', 33.502)
            ->assertJsonPath('data.trip.return_lock.origin.source', 'device')
            ->assertJsonPath('data.trip.distances.delivery_m', 222)
            ->assertJsonPath('data.trip.distances.return_m', 2346)
            ->assertJsonPath('data.trip.distances.total_m', 2568)
            ->assertJsonPath('data.trip.distances.return_pending', false)
            ->assertJsonPath('data.trip.distances.payable_m', 2568)
            ->assertJsonPath('data.trip.unfinished_orders', 0)
            ->assertJsonPath('data.trip.allowed_actions', []);
        $this->withToken($token)->getJson('/api/v1/driver/trip')->assertOk()->assertJsonPath('data.trip', null);

        $this->move(33.501);  // driving on afterwards, to the office or anywhere else
        $this->move(33.5);
        $trip = DriverTrip::query()->sole();
        // Older apps still send the next step: answered with the same completed trip.
        foreach (['arrived-office', 'finish'] as $step) {
            $this->withToken($token)->postJson('/api/v1/driver/trip/'.$step, $this->fix(33.6))->assertOk()->assertJsonPath('data.trip.id', $trip->id)->assertJsonPath('data.trip.completion', 'return_locked');
        }

        $trip->refresh();
        $this->assertSame(222, $trip->actual_distance_m, 'Driving after the return never counts.');
        $this->assertSame(0, $trip->return_actual_distance_m);
        $this->assertSame(2568, $trip->payable_distance_m, 'Delivery 222 m (GPS) + locked return 2346 m.');
        $this->assertSame('actual', $trip->distance_basis);
        // 500 base + 1000 × 2.568 km + 100 × 2 deliveries = 3268
        $this->assertAmount('3268', $trip->total_amount);
        $this->assertSame(2346, $trip->earnings_breakdown['return_locked_m']);
        $this->assertSame(222, $trip->earnings_breakdown['delivery_m']);

        // Policy snapshot: later changes do not alter the finalized trip.
        $this->settings(['office.driver_rate_per_km' => '5000']);
        $this->assertAmount('3268', $trip->fresh()->total_amount);
    }

    public function test_a_personal_detour_after_choosing_the_return_never_changes_the_payable_distance(): void
    {
        $this->enablePay();
        $this->osrm();
        $this->deliveredTrip();
        app(DriverTripService::class)->startReturn($this->driverModel, $this->fix());
        foreach ([33.503, 33.504, 33.505, 33.506, 33.507, 33.508] as $lat) {
            $this->move($lat); // 666 m in the wrong direction
        }
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel, $this->fix(33.508));
        $this->assertSame(DriverTrip::COMPLETION_RETURN_LOCKED, $trip->completion, 'Physical arrival is not required.');
        $this->assertSame(0, $trip->return_actual_distance_m, 'The detour belongs to no trip.');
        $this->assertSame(2568, $trip->payable_distance_m, 'Still delivery 222 m + locked 2346 m.');
        $this->assertAmount('3268', $trip->total_amount);
    }

    public function test_the_return_completes_by_itself_without_physical_arrival(): void
    {
        $this->enablePay();
        $this->osrm();
        $this->deliveredTrip();
        app(DriverTripService::class)->startReturn($this->driverModel, $this->fix());
        $this->travel(30)->minutes();
        $this->move(33.503); // GPS activity does not keep the return open forever
        $this->travel(65)->minutes();
        $this->artisan('waffrli:trips-close-idle')->assertSuccessful();

        $trip = DriverTrip::query()->sole();
        $this->assertSame(DriverTrip::COMPLETION_RETURN_LOCKED, $trip->completion);
        $this->assertSame(2568, $trip->payable_distance_m);
        // The driver is free: a new order starts a new trip.
        $this->assignedOrder();
        $this->assertSame(2, DriverTrip::query()->count());
    }

    public function test_duplicate_return_requests_lock_and_route_only_once(): void
    {
        $this->osrm();
        $this->deliveredTrip();
        $token = $this->token();
        $first = $this->withToken($token)->postJson('/api/v1/driver/trip/return', $this->fix())->assertOk()->json('data.trip.return_lock');
        $this->move(33.501);
        $this->osrm(9999.0); // a recalculation would now give another distance
        $calls = $this->osrmCalls;
        $second = $this->withToken($token)->postJson('/api/v1/driver/trip/return', $this->fix(33.501))->assertOk()->json('data.trip.return_lock');
        $this->assertSame($calls, $this->osrmCalls, 'No second routing call.');
        $this->assertSame($first, $second, 'Same origin, same distance, same time.');
        $this->assertSame(2346, DriverTrip::query()->sole()->return_locked_distance_m);
    }

    public function test_without_a_valid_position_the_return_is_refused_and_without_routing_it_waits_never_using_a_straight_line(): void
    {
        $this->enablePay();
        $this->deliveredTrip();
        $this->travel(5)->minutes(); // last reported position is now stale
        $this->withToken($this->token())->postJson('/api/v1/driver/trip/return')->assertStatus(422);
        $this->withToken($this->token())->postJson('/api/v1/driver/trip/return', ['lat' => 33.502, 'lng' => 36.3, 'accuracy_m' => 400, 'recorded_at' => now()->toIso8601String()])->assertStatus(422);
        $this->assertSame(DriverTrip::STATUS_ACTIVE, DriverTrip::query()->sole()->status);

        // Routing off (driver none): the trip is completed, the lock and the earnings wait.
        config(['waffrli.routing.driver' => 'none']);
        $this->withToken($this->token())->postJson('/api/v1/driver/trip/return', $this->fix())->assertOk()
            ->assertJsonPath('data.trip.return_lock.status', 'pending_routing')
            ->assertJsonPath('data.message', __('messages.driver.trip.return_pending'))
            ->assertJsonPath('data.trip.return_lock.distance_m', null)->assertJsonPath('data.trip.distances.return_m', null)
            ->assertJsonPath('data.trip.distances.return_pending', true)->assertJsonPath('data.trip.earnings', null);
        $trip = DriverTrip::query()->sole();
        $this->assertSame(DriverTrip::STATUS_COMPLETED, $trip->status);
        // The driver works on; a later order and a later position never touch the waiting return.
        $this->move(33.51);
        $this->assignedOrder();
        $this->assertSame(2, DriverTrip::query()->count());
        $this->assertGreaterThan(0, $trip->return_straight_line_m, 'Straight line kept as a labelled reference only.');

        // Routing comes back: the scheduled sweep locks it from the SAME stored origin.
        $this->osrm();
        $this->artisan('waffrli:trips-close-idle')->assertSuccessful();
        $trip->refresh();
        $this->assertSame(DriverTrip::LOCK_LOCKED, $trip->return_lock_status);
        $this->assertSame(2346, $trip->return_locked_distance_m);
        $this->assertSame(33.502, $trip->return_origin_lat);
        $this->assertSame(2568, $trip->payable_distance_m);
        $this->assertAmount('3268', $trip->total_amount);
        $calls = $this->osrmCalls;
        $this->artisan('waffrli:trips-close-idle')->assertSuccessful();
        $this->assertSame($calls, $this->osrmCalls, 'Recorded once.');
    }

    public function test_disabled_return_compensation_records_the_lock_but_pays_delivery_only(): void
    {
        $this->enablePay(['driver_pay.pay_return_distance' => false]);
        $this->osrm();
        $this->deliveredTrip();
        $this->returningFromAnOlderVersion($this->fix());
        $trip = app(DriverTripService::class)->arriveAtOffice($this->driverModel, ['lat' => 33.5001, 'lng' => 36.3, 'accuracy_m' => 5, 'recorded_at' => now()->toIso8601String()]);
        $this->assertSame(2346, $trip->return_locked_distance_m);
        $this->assertSame(222, $trip->payable_distance_m);
        // 500 + 1000 × 0.222 + 100 × 2 = 922
        $this->assertAmount('922', $trip->total_amount);
    }

    public function test_finishing_without_returning_pays_delivery_only(): void
    {
        $this->enablePay();
        $this->osrm();
        $this->deliveredTrip();
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel, $this->fix());
        $this->assertSame(DriverTrip::COMPLETION_NO_RETURN, $trip->completion);
        $this->assertNull($trip->return_locked_distance_m);
        $this->assertSame(222, $trip->payable_distance_m);
    }

    public function test_ending_without_return_has_no_return_distance_and_return_not_paid_when_disabled(): void
    {
        $this->enablePay(['driver_pay.pay_return_distance' => false]);
        app(DriverMovementService::class)->record($this->driverModel, $this->sample(33.5));
        $order = $this->assignedOrder();
        $this->move(33.501);
        $this->deliver($order);

        $this->withToken($this->token())->postJson('/api/v1/driver/trip/finish', ['lat' => 33.501, 'lng' => 36.3, 'accuracy_m' => 5, 'recorded_at' => now()->toIso8601String()])
            ->assertOk()->assertJsonPath('data.trip.completion', 'ended_without_return')->assertJsonPath('data.trip.distances.return_actual_m', 0);
        $trip = DriverTrip::query()->sole();
        $this->assertNull($trip->return_estimated_distance_m);
        $this->assertSame(111, $trip->payable_distance_m);
        $this->assertSame('end', collect($trip->stops)->last()['type']);
    }

    public function test_a_required_return_cannot_be_bypassed_and_an_override_is_recorded(): void
    {
        $order = $this->assignedOrder();
        $trip = DriverTrip::query()->sole();
        $admin = $this->superAdmin();
        app(DriverTripService::class)->requestReturn($trip, $admin);
        $this->assertTrue($trip->fresh()->return_required);
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $this->driverModel->id)->where('data', 'like', '%driver.trip_return_requested%')->count());

        $this->deliver($order);
        $token = $this->token();
        $this->withToken($token)->getJson('/api/v1/driver/trip')->assertJsonPath('data.trip.allowed_actions', ['return_to_office']);
        $this->withToken($token)->postJson('/api/v1/driver/trip/finish')->assertStatus(409);

        app(DriverTripService::class)->closeByAdmin($trip, $admin, 'Car broke down');
        $trip->refresh();
        $this->assertSame(DriverTrip::COMPLETION_ADMIN, $trip->completion);
        $this->assertSame('Car broke down', $trip->override_reason);
        $this->assertSame($admin->id, $trip->override_by_admin_id);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'trip.closed_by_admin')->count());
    }

    public function test_an_admin_requested_return_is_locked_and_recognized_without_arrival(): void
    {
        $this->enablePay();
        $this->osrm();
        $trip = $this->deliveredTrip();
        app(DriverTripService::class)->requestReturn($trip, $this->superAdmin());
        $token = $this->token();
        $this->withToken($token)->postJson('/api/v1/driver/trip/finish', $this->fix())->assertStatus(409);
        $this->withToken($token)->postJson('/api/v1/driver/trip/return', $this->fix())->assertOk()->assertJsonPath('data.trip.return_lock.distance_m', 2346);
        // Once the return is chosen (and locked), ending the trip anywhere is allowed and the return is paid.
        $this->withToken($token)->postJson('/api/v1/driver/trip/finish', $this->fix(33.52))->assertOk()
            ->assertJsonPath('data.trip.completion', 'return_locked')->assertJsonPath('data.trip.distances.payable_m', 2568);
    }

    public function test_a_new_order_after_the_return_starts_the_next_trip_and_keeps_the_recorded_return(): void
    {
        $this->enablePay();
        $this->osrm();
        app(DriverMovementService::class)->record($this->driverModel, $this->sample(33.5));
        $first = $this->assignedOrder();
        $this->move(33.501);
        $this->deliver($first);
        $done = app(DriverTripService::class)->startReturn($this->driverModel, $this->fix(33.501));
        $before = $done->fresh()->getAttributes();

        $second = $this->assignedOrder();
        $trips = DriverTrip::query()->orderBy('id')->get();
        $this->assertCount(2, $trips);
        $this->assertSame($before, $trips[0]->getAttributes(), 'The finished trip, its return and its earnings are untouched.');
        $this->assertSame([$second->id], $trips[1]->tripOrders()->pluck('order_id')->all());
        $this->assertNull($trips[1]->return_locked_distance_m);

        $this->withToken($this->token())->postJson('/api/v1/driver/trip/return', $this->fix(33.501))->assertStatus(409)->assertJsonPath('error_code', 'orders_open');
        $this->deliver($second);
        $this->osrm(1000.0);
        $this->assertSame(1000, app(DriverTripService::class)->startReturn($this->driverModel, $this->fix(33.501))->return_locked_distance_m);
        $this->assertSame(3346, (int) DriverTrip::query()->sum('return_locked_distance_m'), 'One return per trip.');
    }

    public function test_an_order_during_a_return_from_an_older_version_closes_that_trip_with_its_return(): void
    {
        $this->enablePay();
        $this->osrm();
        $this->deliveredTrip();
        $old = $this->returningFromAnOlderVersion($this->fix());
        $this->assignedOrder();
        $old->refresh();
        $this->assertSame(DriverTrip::STATUS_COMPLETED, $old->status);
        $this->assertSame(DriverTrip::COMPLETION_RETURN_LOCKED, $old->completion);
        $this->assertSame(2346, $old->return_locked_distance_m);
        $this->artisan('waffrli:trips-close-idle')->assertSuccessful();
        $this->assertSame(2568, $old->fresh()->payable_distance_m);
        $this->assertSame(1, DriverTrip::query()->open()->count());
    }

    public function test_the_return_is_refused_while_any_order_is_unfinished(): void
    {
        $this->osrm();
        app(DriverMovementService::class)->record($this->driverModel, $this->sample(33.5));
        $orders = app(OrderAdminService::class);
        [$first, $second, $third] = [$this->assignedOrder(), $this->assignedOrder(), $this->assignedOrder()];
        $token = $this->token();
        $refused = fn (int $count) => $this->withToken($token)->withHeaders(['Accept-Language' => 'ar'])->postJson('/api/v1/driver/trip/return', $this->fix(33.5))
            ->assertStatus(409)->assertJsonPath('error_code', 'orders_open')->assertJsonPath('data.unfinished_orders', $count)
            ->assertJsonPath('error', 'لديك طلبات لم يتم إكمالها بعد. يرجى إكمال جميع طلباتك قبل العودة إلى المكتب.');
        $calls = $this->osrmCalls;
        $refused(3);
        $this->deliver($first);
        $refused(2);
        $orders->assignDriver($second->fresh(), $this->driver($this->cityModel), $this->superAdmin());   // reassigned: no longer this driver's
        $orders->markPickedUp($third->fresh(), $this->driverModel);
        $refused(1);
        $orders->markArrived($third->fresh(), $this->driverModel);
        $refused(1);
        // An active order whose trip link was lost still counts.
        DriverTripOrder::query()->where('order_id', $third->id)->update(['outcome' => 'delivered']);
        $refused(1);
        $this->assertSame($calls, $this->osrmCalls, 'A refused return never asks for a route.');
        $orders->markDelivered($third->fresh(), $this->driverModel);

        // Cancelled orders do not block, and neither does an offer nobody accepted yet.
        $cancelled = $this->assignedOrder();
        $orders->cancelByAdmin($cancelled->fresh(), $this->superAdmin(), ['reason_code' => 'customer_request']);
        $this->withToken($token)->withHeaders(['Accept-Language' => 'en'])->postJson('/api/v1/driver/trip/return', $this->fix(33.5))->assertOk()
            ->assertJsonPath('data.trip.status', 'completed')->assertJsonPath('data.trip.return_lock.distance_m', 2346);
    }

    public function test_the_drivers_and_trips_screens_show_delivery_return_and_total_apart(): void
    {
        $this->enablePay();
        $this->osrm();
        $this->deliveredTrip();
        $trip = app(DriverTripService::class)->startReturn($this->driverModel, $this->fix());
        $idle = $this->driver($this->cityModel);
        config(['waffrli.routing.driver' => 'none']);
        $this->travel(2)->days();
        $this->deliver($this->assignedOrder());
        $pending = app(DriverTripService::class)->startReturn($this->driverModel, $this->fix());

        $this->actingAsAdmin($this->employee(['drivers.view', 'trips.view']));
        app()->setLocale('en');
        $list = Livewire::test(ListDrivers::class)->assertSee(['Total delivery distance', 'Total return distance'])
            ->assertTableColumnFormattedStateSet('delivery_total_m', '0.22 km', $this->driverModel)->assertTableColumnFormattedStateSet('return_total_m', '2.35 km', $this->driverModel)
            ->assertTableColumnFormattedStateSet('distance_total_m', '2.57 km', $this->driverModel)->assertTableColumnFormattedStateSet('distance_total_m', '0.00 km', $idle)
            ->assertSee(__('admin.drivers.distance_incomplete', ['count' => 1]));
        $today = now(PlatformSettings::timezone())->toDateString();
        $list->filterTable('distance_period', ['from' => $today, 'until' => $today])->assertTableColumnFormattedStateSet('distance_total_m', '0.00 km', $this->driverModel);

        Livewire::test(ListDriverTrips::class)->set('activeTab', 'all')->assertCanSeeTableRecords([$trip, $pending])
            ->assertTableColumnStateSet('delivery_distance', '0.22 km', $trip)->assertTableColumnStateSet('return_distance', '2.35 km', $trip)->assertTableColumnStateSet('total_distance', '2.57 km', $trip)
            ->assertTableColumnStateSet('return_distance', null, $pending)->assertSee(__('admin.trips.return_pending'))
            ->assertDontSee('33.502');
        // Positions and routing details only for whoever handles returns or earnings.
        Livewire::test(ViewDriverTrip::class, ['record' => $trip->getRouteKey()])->assertSee(['0.22 km', '2.35 km', '2.57 km'])->assertDontSee('33.502, 36.3')->assertDontSee(__('admin.trips.advanced'));
        $this->actingAsAdmin($this->employee(['trips.view', 'trips.manage']));
        Livewire::test(ViewDriverTrip::class, ['record' => $trip->getRouteKey()])->assertSee(__('admin.trips.advanced'))->assertSee('33.502, 36.3');
    }

    public function test_the_trips_list_carries_the_same_totals_as_the_dashboard(): void
    {
        $this->osrm();
        $this->deliveredTrip();
        app(DriverTripService::class)->startReturn($this->driverModel, $this->fix());
        // From before the return lock existed: the return distance is unknown, and it is said so.
        DriverTrip::query()->create(['driver_id' => $this->driverModel->id, 'status' => 'completed', 'start_source' => 'office', 'started_at' => now()->subDays(3),
            'completed_at' => now()->subDays(3), 'return_started_at' => now()->subDays(3), 'actual_distance_m' => 1500, 'return_actual_distance_m' => 500, 'gps_segments' => 9]);
        DriverTrip::query()->create(['driver_id' => $this->driverModel->id, 'status' => 'cancelled', 'start_source' => 'office', 'started_at' => now(), 'completed_at' => now(), 'actual_distance_m' => 7000, 'gps_segments' => 4]);

        $all = ['trips' => 2, 'delivery_m' => 1222, 'return_m' => 2346, 'total_m' => 3568, 'incomplete_trips' => 1];
        $this->assertSame($all, $this->withToken($this->token())->getJson('/api/v1/driver/trips')->assertOk()->json('data.totals'));
        $row = DriverDistanceTotals::addTo(Driver::query())->findOrFail($this->driverModel->id);
        $this->assertSame([1222, 2346, 3568, 1], [(int) $row->delivery_total_m, (int) $row->return_total_m, (int) $row->distance_total_m, (int) $row->distance_incomplete]);

        $today = now(PlatformSettings::timezone())->toDateString();
        $response = $this->withToken($this->token())->getJson("/api/v1/driver/trips?from={$today}&until={$today}")->assertOk();
        $this->assertSame(['trips' => 1, 'delivery_m' => 222, 'return_m' => 2346, 'total_m' => 2568, 'incomplete_trips' => 0], $response->json('data.totals'));
        $this->assertSame(1, $response->json('data.pagination.total'));
    }

    public function test_settlement_is_reviewed_approved_settled_once_and_adjustments_are_audited(): void
    {
        $this->enablePay();
        $order = $this->assignedOrder();
        $this->deliver($order);
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel);
        $this->assertAmount('600', $trip->total_amount, 'No GPS and estimates not allowed: base + one delivery, no distance.');
        $this->assertSame('none', $trip->distance_basis);

        $admin = $this->superAdmin();
        $service = app(DriverTripService::class);
        $service->adjust($trip, $admin, '-50', 'Late arrival');
        $this->assertAmount('550', $trip->fresh()->total_amount);
        $this->expectExceptionOnce(fn () => $service->adjust($trip->fresh(), $admin, '-10000', 'Too much'));
        $service->approve($trip->fresh(), $admin);
        $service->settle($trip->fresh(), $admin, 'CASH-001');
        $this->assertSame(DriverTrip::SETTLEMENT_SETTLED, $trip->fresh()->settlement_status);
        $this->expectExceptionOnce(fn () => $service->settle($trip->fresh(), $admin, 'CASH-002'));
        $this->expectExceptionOnce(fn () => $service->adjust($trip->fresh(), $admin, '10', 'After payment'));
        $this->expectExceptionOnce(fn () => $service->recalculate($trip->fresh(), $admin));
        $this->assertSame('CASH-001', $trip->fresh()->settlement_reference);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'trip.earnings_settled')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'trip.earnings_adjusted')->count());
    }

    public function test_estimates_are_used_only_when_allowed_and_no_earnings_without_admin_configuration(): void
    {
        $order = $this->assignedOrder();
        $this->deliver($order);
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel, ['lat' => 33.52, 'lng' => 36.3, 'accuracy_m' => 5]);
        $this->assertSame(DriverTrip::SETTLEMENT_NA, $trip->settlement_status, 'Pay disabled by default: nothing computed.');
        $this->assertNull($trip->total_amount);

        $this->enablePay(['driver_pay.allow_estimated_distance' => true]);
        $other = $this->assignedOrder();
        $this->deliver($other);
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel, ['lat' => 33.52, 'lng' => 36.3, 'accuracy_m' => 5]);
        $this->assertSame('estimated', $trip->distance_basis);
        $this->assertSame($trip->estimated_distance_m, $trip->payable_distance_m);
        $this->assertGreaterThan(0, $trip->payable_distance_m);
    }

    public function test_reassignment_moves_the_order_and_a_trip_that_carried_nothing_is_cancelled(): void
    {
        $order = $this->assignedOrder();
        $other = $this->driver($this->cityModel);
        app(OrderAdminService::class)->assignDriver($order->fresh(), $other, $this->superAdmin());

        $first = DriverTrip::query()->where('driver_id', $this->driverModel->id)->sole();
        $this->assertSame(DriverTrip::STATUS_CANCELLED, $first->status);
        $this->assertSame('reassigned', $first->tripOrders()->sole()->outcome);
        $this->assertSame($order->id, DriverTrip::query()->where('driver_id', $other->id)->sole()->openTripOrders()->sole()->order_id);
    }

    public function test_busy_drivers_stay_eligible_and_rank_after_free_ones(): void
    {
        $this->assignedOrder();
        $free = $this->driver($this->cityModel);
        $order = $this->order($this->customer(), $this->branch($this->store(), $this->cityModel), '9', ['status' => OrderStatus::Accepted]);
        $recommendations = app(DriverRecommendationService::class);
        $this->assertTrue($recommendations->isEligible($this->driverModel, $order));
        $this->assertSame([$free->id, $this->driverModel->id], $recommendations->recommend($order, 10)->map(fn ($r) => $r['driver']->id)->all());
    }

    public function test_admin_pages_render_and_actions_follow_permissions(): void
    {
        $this->enablePay();
        $order = $this->assignedOrder();
        $this->deliver($order);
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel);

        $this->actingAsAdmin($this->employee(['trips.view', 'trips.settle']));
        Livewire::test(ListDriverTrips::class)->set('activeTab', 'all')->assertCanSeeTableRecords([$trip])
            ->filterTable('settlement_status', 'pending_review')->assertCanSeeTableRecords([$trip]);
        Livewire::test(ViewDriverTrip::class, ['record' => $trip->getRouteKey()])
            ->assertSee($order->order_number)
            ->assertActionVisible('approve')->assertActionHidden('requestReturn')
            ->callAction('approve')->assertHasNoErrors();
        $this->assertSame(DriverTrip::SETTLEMENT_APPROVED, $trip->fresh()->settlement_status);

        $this->actingAsAdmin($this->employee(['drivers.view']));
        $this->get(ListDriverTrips::getUrl())->assertForbidden();
    }

    public function test_trips_left_open_by_older_apps_close_after_the_idle_time_and_never_absorb_later_orders(): void
    {
        $first = $this->assignedOrder();
        $this->deliver($first);
        $this->travel(30)->minutes();
        $this->assertSame(0, app(DriverTripService::class)->closeIdleTrips(), 'Not idle long enough.');

        // A later order after the idle time starts a NEW trip; the old one is closed automatically.
        $this->travel(3)->hours();
        $second = $this->assignedOrder();
        $trips = DriverTrip::query()->orderBy('id')->get();
        $this->assertCount(2, $trips);
        $this->assertSame(DriverTrip::COMPLETION_AUTO, $trips[0]->completion);
        $this->assertSame([$second->id], $trips[1]->tripOrders()->pluck('order_id')->all());

        // The scheduled sweep closes an idle trip without any new order.
        $this->deliver($second);
        $this->travel(3)->hours();
        $this->artisan('waffrli:trips-close-idle')->assertSuccessful();
        $this->assertSame(DriverTrip::COMPLETION_AUTO, $trips[1]->fresh()->completion);
        $this->assertSame(0, $trips[1]->fresh()->return_actual_distance_m, 'No return is counted for an automatic closure.');
    }

    public function test_the_operations_map_shows_a_returning_driver_and_the_office_route(): void
    {
        app(DriverMovementService::class)->record($this->driverModel, $this->sample(33.5));
        $order = $this->assignedOrder();
        $this->move(33.501);
        $this->deliver($order);
        $this->returningFromAnOlderVersion([]);

        $this->actingAsAdmin($this->employee(['drivers.track', 'trips.view']));
        $page = Livewire::test(DriverMapPage::class)->assertOk()->assertSee(__('admin.driver_map.route_to_office'));
        $marker = collect($page->instance()->markers())->firstWhere('id', $this->driverModel->id);
        $this->assertSame('returning', $marker['state']);
        $this->assertSame('office', $marker['current_destination']['kind']);
        $route = $page->instance()->officeRoute($this->driverModel->id);
        $this->assertSame('to_office', $route['legs'][0]['kind']);
        $this->assertTrue($route['legs'][0]['approximate'], 'Without OSRM the leg is flagged approximate.');

        // A stale position is not live: no driver leg.
        $this->travel(30)->minutes();
        $this->assertSame([], $page->instance()->officeRoute($this->driverModel->id)['legs']);
    }

    protected function assertAmount(string $expected, mixed $actual, string $message = ''): void
    {
        $this->assertTrue(BigDecimal::of($expected)->isEqualTo((string) $actual), $message.' expected '.$expected.', got '.var_export($actual, true));
    }

    protected function expectExceptionOnce(\Closure $callback): void
    {
        try {
            $callback();
            $this->fail('Expected a refused operation.');
        } catch (BusinessRuleException) {
            $this->addToAssertionCount(1);
        }
    }

    /* 2026-12-24 (phase 5): trip consistency, fix validation, notification trip_id, history filter. */

    protected function failingTrips(): void
    {
        $this->mock(DriverTripService::class, fn ($mock) => $mock->shouldReceive('onTransition')->andThrow(new \RuntimeException('trip storage failed')));
    }

    public function test_an_assignment_is_refused_when_its_trip_cannot_be_created(): void
    {
        $order = $this->order($this->customer(), $this->branch($this->store(), $this->cityModel), '9');
        $orders = app(OrderAdminService::class);
        $orders->accept($order, $this->superAdmin(), 20);
        $this->failingTrips();

        try {
            app(OrderAdminService::class)->assignDriver($order->fresh(), $this->driverModel, $this->superAdmin());
            $this->fail('The assignment must not survive a failed trip association.');
        } catch (BusinessRuleException $e) {
            $this->assertSame('trip_assignment_failed', $e->errorCode);
            $this->assertSame(409, $e->getStatus());
        }
        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Accepted, $fresh->status, 'Rolled back: still waiting for a driver.');
        $this->assertNull($fresh->driver_id);
        $this->assertSame(0, DriverTrip::query()->count());
        $this->assertSame(0, DriverTripOrder::query()->count());
        $this->assertFalse(DB::table('order_status_histories')->where('order_id', $order->id)->where('to_status', 'assigned')->exists());
    }

    public function test_a_failure_after_assignment_never_blocks_the_customer_and_alerts_admins(): void
    {
        $order = $this->assignedOrder();
        $this->assertTrue(app(DriverTripService::class)->isLinked($order));
        $this->failingTrips();

        app(OrderAdminService::class)->markPickedUp($order->fresh(), $this->driverModel);
        $this->assertSame(OrderStatus::PickedUp, $order->fresh()->status, 'The delivery goes on.');
        $alert = DB::table('notifications')->where('data', 'like', '%trip.inconsistent%')->first();
        $this->assertNotNull($alert, 'Administrators are alerted.');
    }

    public function test_the_reconciliation_command_reports_and_reattaches_only_active_orders(): void
    {
        $active = $this->assignedOrder();
        DriverTripOrder::query()->where('order_id', $active->id)->delete();   // simulate a lost link
        $this->assertFalse(app(DriverTripService::class)->isLinked($active->fresh()));

        $this->artisan('waffrli:trips-reconcile')->expectsOutputToContain('Active orders without an open trip link: 1')
            ->expectsOutputToContain('Report only')->assertSuccessful();
        $this->assertFalse(app(DriverTripService::class)->isLinked($active->fresh()), 'Report only changes nothing.');

        $before = DriverTrip::query()->get(['id', 'actual_distance_m', 'payable_distance_m', 'total_amount'])->toArray();
        $this->artisan('waffrli:trips-reconcile', ['--apply' => true])->expectsOutputToContain('Re-attached 1 active order')->assertSuccessful();
        $this->assertTrue(app(DriverTripService::class)->isLinked($active->fresh()));
        $this->assertSame($before, DriverTrip::query()->whereIn('id', array_column($before, 'id'))->get(['id', 'actual_distance_m', 'payable_distance_m', 'total_amount'])->toArray(), 'No distance or earnings rewritten.');
        $this->assertSame(1, DriverTrip::query()->whereIn('status', DriverTrip::OPEN_STATUSES)->where('driver_id', $this->driverModel->id)->count(), 'Still one open trip per driver.');
    }

    public function test_arrival_refuses_mocked_or_stale_fixes_but_keeps_the_no_fix_review_path(): void
    {
        $this->enablePay();
        $this->osrm();
        $this->deliveredTrip();
        $token = $this->token();
        $this->returningFromAnOlderVersion($this->fix());

        $atOffice = ['lat' => 33.5001, 'lng' => 36.3, 'accuracy_m' => 5, 'recorded_at' => now()->toIso8601String()];
        $this->withToken($token)->postJson('/api/v1/driver/trip/arrived-office', $atOffice + ['is_mocked' => true])
            ->assertStatus(422)->assertJsonPath('error_code', 'location_mocked_location');
        $this->withToken($token)->postJson('/api/v1/driver/trip/arrived-office', ['recorded_at' => now()->subMinutes(10)->toIso8601String()] + $atOffice)
            ->assertStatus(422)->assertJsonPath('error_code', 'location_stale_fix');
        $this->withToken($token)->postJson('/api/v1/driver/trip/arrived-office', ['accuracy_m' => 400] + $atOffice)
            ->assertStatus(422)->assertJsonPath('error_code', 'location_inaccurate_fix');
        $this->assertSame(DriverTrip::STATUS_RETURNING, DriverTrip::query()->sole()->status);

        // No usable fix at all (weak GPS): still accepted, recorded without a distance for review.
        $this->travel(10)->minutes();
        $this->withToken($token)->postJson('/api/v1/driver/trip/arrived-office')->assertOk()->assertJsonPath('data.trip.completion', 'returned_to_office');
        $trip = DriverTrip::query()->sole();
        $this->assertNull($trip->return_arrival_distance_m);
        $this->assertSame(2346, $trip->return_locked_distance_m, 'The locked return is unchanged.');
    }

    public function test_the_arrival_verification_is_readable_after_an_app_restart(): void
    {
        $this->enablePay();
        $this->osrm();
        $token = $this->token();
        $atOffice = fn () => ['lat' => 33.5001, 'lng' => 36.3, 'accuracy_m' => 5, 'recorded_at' => now()->toIso8601String()];

        // Too far: a stable code, the trip stays open and nothing counts as verified.
        $this->deliveredTrip();
        $this->returningFromAnOlderVersion($this->fix());
        $this->withToken($token)->postJson('/api/v1/driver/trip/arrived-office', ['lat' => 33.55] + $atOffice())
            ->assertStatus(422)->assertJsonPath('error_code', 'not_at_office')->assertJsonPath('data', null);
        $this->withToken($token)->getJson('/api/v1/driver/trip')->assertOk()
            ->assertJsonPath('data.trip.status', 'returning')->assertJsonPath('data.trip.return.arrival_verification', null);

        $this->withToken($token)->postJson('/api/v1/driver/trip/arrived-office', $atOffice())->assertOk()
            ->assertJsonPath('data.trip.return.arrival_verification', 'gps_verified');

        // A second trip confirmed without any position.
        $this->travel(10)->minutes();
        $this->deliver($this->assignedOrder());
        $this->returningFromAnOlderVersion($this->fix());
        $this->travel(10)->minutes();
        $this->withToken($token)->postJson('/api/v1/driver/trip/arrived-office')->assertOk()
            ->assertJsonPath('data.trip.return.arrival_verification', 'admin_review');

        // A third one ended without confirming an arrival.
        $this->deliver($this->assignedOrder());
        $this->withToken($token)->postJson('/api/v1/driver/trip/return', $this->fix())->assertOk();
        $this->withToken($token)->postJson('/api/v1/driver/trip/finish', $this->fix())->assertOk();

        // After a restart the app has only the server's list; both languages carry the same values.
        foreach (['ar', 'en'] as $locale) {
            $returns = collect($this->withToken($token)->withHeaders(['Accept-Language' => $locale])->getJson('/api/v1/driver/trips')->assertOk()->json('data.trips'))
                ->sortBy('id')->pluck('return');
            $this->assertSame(['gps_verified', 'admin_review', null], $returns->pluck('arrival_verification')->all());
            $this->assertSame([__('admin.trips.arrival_verification.gps_verified', [], $locale), __('admin.trips.arrival_verification.admin_review', [], $locale), null],
                $returns->pluck('arrival_verification_label')->all());
        }
    }

    public function test_finishing_ignores_a_mocked_fix_and_never_credits_fabricated_distance(): void
    {
        $this->enablePay();
        $this->osrm();
        $this->deliveredTrip();
        $token = $this->token();
        $this->withToken($token)->postJson('/api/v1/driver/trip/return', $this->fix())->assertOk();
        $this->withToken($token)->postJson('/api/v1/driver/trip/finish', ['lat' => 34.9, 'lng' => 37.9, 'accuracy_m' => 5, 'recorded_at' => now()->toIso8601String(), 'is_mocked' => true])
            ->assertOk()->assertJsonPath('data.trip.completion', 'return_locked');
        $trip = DriverTrip::query()->sole();
        $this->assertNotContains(34.9, array_map(fn ($s) => (float) ($s['lat'] ?? 0), $trip->stops), 'The simulated position is never stored.');
        $this->assertSame(2568, $trip->payable_distance_m, 'Delivery 222 m + locked return 2346 m, unchanged.');
    }

    public function test_trip_notifications_carry_trip_id_and_cancelled_trips_are_opt_in(): void
    {
        $this->deliveredTrip();
        $trip = DriverTrip::query()->sole();
        app(DriverTripService::class)->requestReturn($trip, $this->superAdmin());
        // An older notification without trip_id stays readable.
        DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'driver.order_assigned', 'notifiable_type' => $this->driverModel->getMorphClass(),
            'notifiable_id' => $this->driverModel->id, 'data' => json_encode(['event' => 'driver.order_assigned', 'message' => 'Old']), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);

        $token = $this->token();
        $items = collect($this->withToken($token)->getJson('/api/v1/driver/notifications')->assertOk()->json('data.notifications'));
        $returnRequest = $items->firstWhere('event', 'driver.trip_return_requested');
        $this->assertSame($trip->id, $returnRequest['trip_id']);
        $this->assertNull($items->firstWhere('event', 'driver.order_assigned')['trip_id']);

        DriverTrip::query()->whereKey($trip->id)->update(['status' => DriverTrip::STATUS_CANCELLED, 'completion' => 'no_orders', 'completed_at' => now()]);
        $this->assertSame(0, $this->withToken($token)->getJson('/api/v1/driver/trips')->assertOk()->json('data.pagination.total'), 'Default unchanged: completed only.');
        $this->assertSame(1, $this->withToken($token)->getJson('/api/v1/driver/trips?include_cancelled=1')->assertOk()->json('data.pagination.total'));
    }
}
