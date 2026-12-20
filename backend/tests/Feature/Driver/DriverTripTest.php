<?php

namespace Tests\Feature\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\DriverMapPage;
use App\Filament\Resources\DriverTrips\Pages\ListDriverTrips;
use App\Filament\Resources\DriverTrips\Pages\ViewDriverTrip;
use App\Models\AdminAuditLog;
use App\Models\City;
use App\Models\Driver;
use App\Models\DriverTrip;
use App\Models\Order;
use App\Services\Driver\DriverMovementService;
use App\Services\Driver\DriverRecommendationService;
use App\Services\Driver\DriverTripService;
use App\Services\Order\OrderAdminService;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Settings\PlatformSettings;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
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
        $orders->accept($order, $this->superAdmin());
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

    public function test_return_to_office_tracks_return_distance_and_pays_it(): void
    {
        $this->enablePay();
        app(DriverMovementService::class)->record($this->driverModel, $this->sample(33.5));
        $a = $this->assignedOrder();
        $b = $this->assignedOrder();
        $this->move(33.501);  // 111 m out
        $this->move(33.502);  // 111 m
        $this->deliver($a);
        $this->deliver($b);

        $token = $this->token();
        $this->withToken($token)->postJson('/api/v1/driver/trip/return')->assertOk()
            ->assertJsonPath('data.trip.phase', 'returning')
            ->assertJsonPath('data.trip.current_destination.kind', 'office');
        $this->withToken($token)->getJson('/api/v1/driver/trip/route')->assertOk()
            ->assertJsonPath('data.route.leg', 'to_office')->assertJsonPath('data.route.destination.kind', 'office');

        $this->move(33.501);  // back: 111 m while returning
        $this->move(33.5);    // 111 m
        $trip = DriverTrip::query()->sole();
        $this->assertSame(222, $trip->return_actual_distance_m);

        // Far from the office: refused; at the office: completed.
        $this->withToken($token)->postJson('/api/v1/driver/trip/arrived-office', ['lat' => 33.6, 'lng' => 36.3, 'accuracy_m' => 5, 'recorded_at' => now()->toIso8601String()])->assertStatus(422);
        $this->withToken($token)->postJson('/api/v1/driver/trip/arrived-office', ['lat' => 33.5001, 'lng' => 36.3, 'accuracy_m' => 5, 'recorded_at' => now()->toIso8601String()])
            ->assertOk()->assertJsonPath('data.trip.status', 'completed')->assertJsonPath('data.trip.completion', 'returned_to_office');

        $trip->refresh();
        $this->assertSame(444, $trip->actual_distance_m);
        $this->assertSame(444, $trip->payable_distance_m, 'Return paid by policy.');
        $this->assertSame('actual', $trip->distance_basis);
        $this->assertSame(DriverTrip::SETTLEMENT_PENDING, $trip->settlement_status);
        // 500 base + 1000 × 0.444 km + 100 × 2 deliveries = 1144
        $this->assertAmount('1144', $trip->total_amount);
        $this->assertNotNull($trip->estimated_distance_m, 'A labelled estimate is stored next to the actual distance.');
        $this->assertSame('straight_line', $trip->estimate_source, 'Without OSRM the estimate is marked approximate.');
        $this->assertTrue($trip->pay_policy['pay_return_distance']);

        // Policy snapshot: later changes do not alter the finalized trip.
        $this->settings(['office.driver_rate_per_km' => '5000']);
        $this->assertAmount('1144', $trip->fresh()->total_amount);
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

    public function test_a_new_order_during_the_return_resumes_the_same_trip_without_losing_distance(): void
    {
        app(DriverMovementService::class)->record($this->driverModel, $this->sample(33.5));
        $first = $this->assignedOrder();
        $this->move(33.501);
        $this->deliver($first);
        app(DriverTripService::class)->startReturn($this->driverModel);
        $this->move(33.5005);
        $trip = DriverTrip::query()->sole();
        $this->assertSame(DriverTrip::STATUS_RETURNING, $trip->status);
        $this->assertGreaterThan(0, $trip->return_actual_distance_m);
        $before = $trip->actual_distance_m;

        $second = $this->assignedOrder();
        $trip->refresh();
        $this->assertSame(1, DriverTrip::query()->count(), 'Same trip.');
        $this->assertSame(DriverTrip::STATUS_ACTIVE, $trip->status);
        $this->assertSame($before, $trip->actual_distance_m, 'Nothing lost.');
        $this->assertSame(0, $trip->return_actual_distance_m, 'The interrupted return is delivery distance now, counted once.');
        $this->assertSame([$first->id, $second->id], $trip->tripOrders()->pluck('order_id')->all());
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
        app(DriverTripService::class)->startReturn($this->driverModel);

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
}
