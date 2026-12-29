<?php

namespace Tests\Feature\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\City;
use App\Models\Driver;
use App\Models\DriverCashSettlement;
use App\Models\DriverTrip;
use App\Models\DriverTripOrder;
use App\Models\Order;
use App\Models\OrderRestaurantPayment;
use App\Services\Driver\DriverCashSettlementService;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\DriverMovementService;
use App\Services\Driver\DriverTripService;
use App\Services\Driver\RestaurantPaymentService;
use App\Services\Order\OrderAdminService;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Admin\AdminPanelTestCase;
use Tests\Support\WaffrliFixtures;

/**
 * WAFFRLI phase 6 — a driver's money end to end: nothing twice, nothing missing, nothing after a lock.
 * Rates of the tests: 500 per trip + 1,000 per km + 100 per delivery. Synthetic data only.
 */
class DriverFinancialCorrectnessTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private City $cityModel;

    private Branch $branchModel;

    private Driver $driverModel;

    private Admin $admin;

    private float $lat = 33.5;

    /** Runs once, while the next road estimate is being computed. */
    private ?\Closure $whileRouting = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfDay()->addHours(9));
        $this->cityModel = $this->city();
        $this->branchModel = $this->branch($this->store(), $this->cityModel);
        $this->driverModel = $this->driver($this->cityModel);
        $this->admin = $this->superAdmin();
        $this->usd();
        app(PlatformSettingsService::class)->save([
            'office.lat' => 33.5, 'office.lng' => 36.3, 'office.arrival_radius_m' => 300,
            'driver_pay.enabled' => true, 'office.driver_rate_per_km' => '1000', 'driver_pay.base_per_trip' => '500',
            'driver_pay.per_delivery' => '100', 'driver_pay.pay_return_distance' => true,
        ], $this->admin);
        PlatformSettings::forgetMemo();
        config(['waffrli.routing.driver' => 'osrm', 'waffrli.routing.osrm_url' => 'http://waffrli-osrm:5000']);
        Http::preventStrayRequests();
        Http::fake(['waffrli-osrm:5000/*' => function () {
            [$action, $this->whileRouting] = [$this->whileRouting, null];
            $action && $action();

            return Http::response(['code' => 'Ok', 'routes' => [['distance' => 2000.0, 'duration' => 300.0, 'geometry' => ['type' => 'LineString', 'coordinates' => [[36.3, 33.5], [36.3, 33.51]]]]]]);
        }]);
    }

    private function assigned(?Driver $driver = null, array $options = ['cash' => '9'], ?string $payable = '6'): Order
    {
        $order = $this->order($this->customer(), $this->branchModel, '9', $options);
        $order->forceFill(['restaurant_payable_amount' => $payable])->save();
        $orders = app(OrderAdminService::class);
        $orders->accept($order, $this->admin, 20);

        return $orders->assignDriver($order->fresh(), $driver ?? $this->driverModel, $this->admin)->fresh();
    }

    /** Drives north, 12 s and 100 m per reading, sending every reading twice as an unreliable network does. */
    private function drive(int $steps, ?Driver $driver = null): void
    {
        for ($i = 0; $i < $steps; $i++) {
            $this->travel(12)->seconds();
            $this->lat += 100 / 111194.92664;
            $reading = ['lat' => $this->lat, 'lng' => 36.3, 'accuracy_m' => 8, 'sample_id' => (string) Str::uuid(), 'recorded_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')];
            foreach ([1, 2] as $attempt) {
                app(DriverMovementService::class)->record(($driver ?? $this->driverModel)->fresh(), $reading);
            }
        }
    }

    private function refused(\Closure $action, string $message = ''): void
    {
        try {
            $action();
        } catch (BusinessRuleException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($message ?: 'The action must be refused.');
    }

    private function trip(?Driver $driver = null): DriverTrip
    {
        return DriverTrip::query()->where('driver_id', ($driver ?? $this->driverModel)->id)->latest('id')->firstOrFail();
    }

    private function money(string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function deliver(Order $order, string $cash = '9'): void
    {
        $service = app(DriverDeliveryService::class);
        $service->pickUp($this->driverModel, $order->id);
        $service->deliver($this->driverModel, $order->id, $cash, null, null);
        $this->refused(fn () => $service->deliver($this->driverModel, $order->id, $cash, null, null), 'A second delivery confirmation is refused.');
    }

    public function test_two_deliveries_and_a_return_pay_every_part_once_whatever_is_repeated(): void
    {
        [$one, $two] = [$this->assigned(), $this->assigned()];
        $payments = app(RestaurantPaymentService::class);
        foreach ([$one, $two] as $order) {
            foreach ([1, 2, 3] as $attempt) {
                $payments->confirm($this->driverModel, $order->id, '6', 'USD', (string) Str::uuid());
            }
        }
        $this->drive(4);
        $this->deliver($one);
        $this->drive(4);
        $this->deliver($two);
        $trips = app(DriverTripService::class);
        $trips->startReturn($this->driverModel->fresh());
        $trips->startReturn($this->driverModel->fresh());
        $this->drive(5); // the return itself is paid from the locked road distance only
        $trip = $trips->finishWithoutReturn($this->driverModel->fresh());
        $this->assertSame($trip->id, $trips->finishWithoutReturn($this->driverModel->fresh())->id, 'Repeated steps answer with the same completed trip.');
        $this->assertSame($trip->id, $trips->arriveAtOffice($this->driverModel->fresh())->id);
        $trips->closeIdleTrips();

        $this->assertSame(1, DriverTrip::query()->count());
        $this->assertSame(['delivered', 'delivered'], $trip->tripOrders()->pluck('outcome')->all());
        // First reading = baseline: 7 × 100 m of delivery, then the locked 2,000 m.
        $this->assertSame(['700', '2000', '2700'], array_map(strval(...), [$trip->earnings_breakdown['delivery_m'], $trip->return_locked_distance_m, $trip->payable_distance_m]));
        $this->assertSame('3400.00', $this->money((string) $trip->fresh()->total_amount)); // 500 + 2.7 km + 2 deliveries
        $this->assertSame(2, OrderRestaurantPayment::query()->count());

        // Cash of the day: 18 collected − 12 paid to the restaurant, prepared twice, received once.
        $cash = app(DriverCashSettlementService::class);
        $day = now(PlatformSettings::timezone())->toDateString();
        $cash->prepare($this->driverModel, $this->usd(), $day, $this->admin);
        $settlement = $cash->prepare($this->driverModel, $this->usd(), $day, $this->admin);
        $this->assertSame(['18.00', '12.00', '6.00'], array_map($this->money(...), [(string) $settlement->expected_amount, (string) $settlement->restaurant_paid_amount, $settlement->remaining_amount]));
        $operation = (string) Str::uuid();
        $cash->recordPayment($settlement, '6', null, $this->admin, $operation);
        $settlement = $cash->recordPayment($settlement, '6', null, $this->admin, $operation);
        $this->assertSame(DriverCashSettlement::STATUS_SETTLED, $settlement->status);
        $this->refused(fn () => $cash->recordPayment($settlement, '1', null, $this->admin, (string) Str::uuid()));
        $this->refused(fn () => $cash->prepare($this->driverModel, $this->usd(), $day, $this->admin), 'A settled day without new cash stays closed.');
        $this->assertSame(1, $settlement->receipts()->count());
    }

    public function test_a_cancelled_order_pays_its_distance_but_no_delivery_and_the_restaurant_payment_is_given_back(): void
    {
        [$kept, $cancelled] = [$this->assigned(), $this->assigned()];
        app(RestaurantPaymentService::class)->confirm($this->driverModel, $cancelled->id, '6', null, null);
        app(DriverDeliveryService::class)->pickUp($this->driverModel, $cancelled->id);
        $this->drive(4);
        app(OrderAdminService::class)->cancelByAdmin($cancelled->fresh(), $this->admin, ['reason_code' => 'customer_request', 'driver_handling' => 'returned_to_branch', 'cash_collected_amount' => '0']);
        $this->drive(3);
        $this->deliver($kept);
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel->fresh());
        $this->assertSame(600, (int) $trip->payable_distance_m);
        $this->assertSame('1200.00', $this->money((string) $trip->total_amount)); // 500 + 0.6 km + ONE delivery
        $this->refused(fn () => app(RestaurantPaymentService::class)->confirm($this->driverModel, $kept->id, '6', null, null), 'No restaurant payment after delivery.');
        $settlement = app(DriverCashSettlementService::class)->prepare($this->driverModel, $this->usd(), now(PlatformSettings::timezone())->toDateString(), $this->admin);
        $this->assertSame(['9.00', '6.00', '3.00'], array_map($this->money(...), [(string) $settlement->expected_amount, (string) $settlement->restaurant_paid_amount, $settlement->remaining_amount]));
    }

    public function test_a_reassigned_order_splits_distance_and_pays_the_delivery_to_the_second_driver_only(): void
    {
        $second = $this->driver($this->cityModel);
        [$kept, $moved] = [$this->assigned(), $this->assigned()];
        app(RestaurantPaymentService::class)->confirm($this->driverModel, $moved->id, '6', null, null);
        $this->drive(4);
        app(OrderAdminService::class)->assignDriver($moved->fresh(), $second, $this->admin);
        // The restaurant is not paid a second time by the new driver.
        $this->assertTrue(app(RestaurantPaymentService::class)->confirm($second, $moved->id, '6', null, null)['replayed']);
        $this->drive(3);
        $this->lat = 33.5;
        $this->drive(6, $second);
        app(DriverDeliveryService::class)->pickUp($second, $moved->id);
        app(DriverDeliveryService::class)->deliver($second, $moved->id, '9', null, null);
        $this->deliver($kept);
        $trips = app(DriverTripService::class);
        [$first, $other] = [$trips->finishWithoutReturn($this->driverModel->fresh()), $trips->finishWithoutReturn($second->fresh())];
        $this->assertSame([600, 500], [(int) $first->payable_distance_m, (int) $other->payable_distance_m]);
        $this->assertSame(['1200.00', '1100.00'], [$this->money((string) $first->total_amount), $this->money((string) $other->total_amount)]);
        $this->assertSame([DriverTripOrder::OUTCOME_REASSIGNED, DriverTripOrder::OUTCOME_DELIVERED], DriverTripOrder::query()->where('order_id', $moved->id)->orderBy('id')->pluck('outcome')->all());
        $this->assertSame([$this->driverModel->id], OrderRestaurantPayment::query()->where('order_id', $moved->id)->pluck('driver_id')->all());
    }

    public function test_a_forced_admin_closure_pays_what_was_driven_and_refuses_open_orders(): void
    {
        $order = $this->assigned();
        $this->drive(4);
        $trips = app(DriverTripService::class);
        $this->refused(fn () => $trips->closeByAdmin($this->trip(), $this->admin, 'phone lost'), 'An open order blocks the closure.');
        $this->deliver($order);
        $trip = $trips->closeByAdmin($this->trip(), $this->admin, 'phone lost');
        $this->assertSame([DriverTrip::COMPLETION_ADMIN, '900.00'], [$trip->completion, $this->money((string) $trip->total_amount)]);
        $this->refused(fn () => $trips->closeByAdmin($trip, $this->admin, 'again'));
        $this->drive(3);
        $this->assertSame(300, (int) $trip->fresh()->actual_distance_m);
    }

    public function test_a_settled_trip_never_changes_again(): void
    {
        $order = $this->assigned();
        $this->drive(4);
        $this->deliver($order);
        $trips = app(DriverTripService::class);
        $trip = $trips->finishWithoutReturn($this->driverModel->fresh());
        $trips->adjust($trip, $this->admin, '-100', 'wrong turn');
        $trips->approve($trip->fresh(), $this->admin);
        $trips->settle($trip->fresh(), $this->admin, 'R-1');
        $frozen = DB::table('driver_trips')->where('id', $trip->id)->first();
        $this->assertSame('800.00', $this->money((string) $frozen->total_amount));

        app(PlatformSettingsService::class)->save(['office.driver_rate_per_km' => '9000'], $this->admin);
        PlatformSettings::forgetMemo();
        foreach (['settle', 'approve', 'recalculate'] as $step) {
            $this->refused(fn () => $trips->{$step}($trip->fresh(), $this->admin), $step);
        }
        $this->refused(fn () => $trips->adjust($trip->fresh(), $this->admin, '50', 'late'));
        $trips->recordDistance($this->driverModel->id, 500, $trip->id.'|active|');
        $trips->finalize($trip->fresh());
        $trips->finalize($trip->fresh(), force: true);
        $trips->lockReturnDistance($trip->fresh());
        $trips->closeIdleTrips();
        $this->drive(3);
        $this->assertEquals($frozen, DB::table('driver_trips')->where('id', $trip->id)->first());
    }

    /** Defect found in phase 6: finalize() read the state, asked the router (seconds), then wrote blindly. */
    public function test_a_recalculation_overtaken_by_the_settlement_does_not_reopen_it(): void
    {
        $order = $this->assigned();
        $this->drive(4);
        $this->deliver($order);
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel->fresh());
        $this->whileRouting = function () use ($trip) { // another admin approves and pays meanwhile
            app(DriverTripService::class)->approve($trip->fresh(), $this->admin);
            app(DriverTripService::class)->settle($trip->fresh(), $this->admin, 'R-2');
        };
        cache()->flush();
        app(PlatformSettingsService::class)->save(['office.driver_rate_per_km' => '9000'], $this->admin);
        PlatformSettings::forgetMemo();
        $this->refused(fn () => app(DriverTripService::class)->recalculate($trip->fresh(), $this->admin));
        $this->assertNull($this->whileRouting, 'The race happened.');
        $this->assertSame([DriverTrip::SETTLEMENT_SETTLED, '900.00'], [$trip->fresh()->settlement_status, $this->money((string) $trip->fresh()->total_amount)]);
    }

    /** Defect found in phase 6: a process killed between "completed" and the earnings left the trip unpaid for good. */
    public function test_an_interrupted_finalization_is_completed_by_the_scheduler_once(): void
    {
        $order = $this->assigned();
        $this->drive(4);
        $this->deliver($order);
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel->fresh());
        $interrupted = ['pay_policy' => null, 'earnings_breakdown' => null, 'earnings_amount' => null, 'total_amount' => null, 'payable_distance_m' => null, 'distance_basis' => null, 'settlement_status' => DriverTrip::SETTLEMENT_NA];
        DB::table('driver_trips')->where('id', $trip->id)->update($interrupted);
        app(DriverTripService::class)->closeIdleTrips();
        $this->assertNull($trip->fresh()->pay_policy, 'Finalization may still be running.');
        $this->travel(10)->minutes();
        app(DriverTripService::class)->closeIdleTrips();
        $this->assertSame([DriverTrip::SETTLEMENT_PENDING, '900.00'], [$trip->fresh()->settlement_status, $this->money((string) $trip->fresh()->total_amount)]);

        // Trips of an earlier period are never touched automatically.
        DB::table('driver_trips')->where('id', $trip->id)->update($interrupted + ['completed_at' => now()->subDays(3)]);
        app(DriverTripService::class)->closeIdleTrips();
        $this->assertNull($trip->fresh()->total_amount);
    }

    public function test_a_late_delivery_confirmation_after_an_outage_pays_the_bridged_distance_once(): void
    {
        $order = $this->assigned();
        $this->drive(3);
        app(DriverDeliveryService::class)->pickUp($this->driverModel, $order->id);
        // Four minutes offline: the queued readings arrive too old and are refused, then the drive goes on.
        $queued = [];
        for ($i = 0; $i < 20; $i++) {
            $this->travel(12)->seconds();
            $this->lat += 100 / 111194.92664;
            $queued[] = ['lat' => $this->lat, 'lng' => 36.3, 'accuracy_m' => 8, 'sample_id' => (string) Str::uuid(), 'recorded_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')];
        }
        $this->travel(46)->seconds();
        foreach ([...$queued, ...$queued] as $reading) {
            $this->assertSame('stale_or_future', app(DriverMovementService::class)->record($this->driverModel->fresh(), $reading)['tracking']['status']);
        }
        $this->travelBack();
        $this->travelTo(now()->parse(end($queued)['recorded_at']));
        $this->drive(1);
        app(DriverDeliveryService::class)->deliver($this->driverModel, $order->id, '9', null, null);
        $trip = app(DriverTripService::class)->finishWithoutReturn($this->driverModel->fresh());
        $this->assertSame(2300, (int) $trip->payable_distance_m); // 200 before + 2,100 bridged
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
    }
}
