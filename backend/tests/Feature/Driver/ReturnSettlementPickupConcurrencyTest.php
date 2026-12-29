<?php

namespace Tests\Feature\Driver;

use App\Enums\OrderStatus;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\City;
use App\Models\Driver;
use App\Models\DriverCashSettlement;
use App\Models\DriverTrip;
use App\Models\DriverTripOrder;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderStatusHistory;
use App\Models\StoreAccount;
use App\Models\StoreSettlementEntry;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Driver\DriverSettlementRequestService;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Order\OrderAdminService;
use App\Services\Order\PickupService;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Settings\PlatformSettings;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\WaffrliFixtures;
use Tests\TestCase;

/**
 * WAFFRLI (2027-01-02) — separate PHP processes on real MySQL row locks:
 * return against a new order, repeated returns, zero-balance settlements
 * against each other and against cash, and two handovers of one order.
 *
 *   DB_CONNECTION=mysql DB_DATABASE=waffrli_test php artisan test --group mysql
 */
#[Group('mysql')]
class ReturnSettlementPickupConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as migrateIsolatedDatabase;
    }
    use WaffrliFixtures;

    private Admin $admin;

    private City $cityModel;

    private Branch $branchModel;

    private Driver $driverModel;

    public function runDatabaseMigrations(): void
    {
        if (config('database.default') === 'mysql' && config('database.connections.mysql.database') === 'waffrli_test') {
            $this->migrateIsolatedDatabase();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'waffrli_test') {
            $this->markTestSkipped('NOT RUN: requires the isolated MySQL 8 test database waffrli_test.');
        }
        (new AdminAccessSeeder)->run();
        $this->admin = Admin::factory()->create(['is_active' => true]);
        $this->admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $this->usd();
        $this->cityModel = $this->city();
        $this->branchModel = $this->branch($this->store(), $this->cityModel);
        $this->driverModel = $this->driver($this->cityModel);
        app(PlatformSettingsService::class)->save(['office.name' => 'Head office', 'office.lat' => 33.5, 'office.lng' => 36.3], $this->admin);
        PlatformSettings::forgetMemo();
    }

    /** Rolling back refuses rows only the new code can write; this isolated database is emptied of them first. */
    protected function tearDown(): void
    {
        if (DB::connection()->getDatabaseName() === 'waffrli_test') {
            DB::table('order_status_histories')->where('actor_type', 'store')->update(['actor_type' => 'system']);
        }
        parent::tearDown();
    }

    /**
     * Every competitor is its own PHP process; all are released at the same instant.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $tasks  [action[:argument], order id, actor id]
     * @return list<array<string, mixed>>
     */
    private function race(array $tasks): array
    {
        $startAt = sprintf('%.6F', microtime(true) + 1.2 + 0.25 * count($tasks));
        $processes = [];
        foreach ($tasks as [$task, $orderId, $actorId]) {
            $pipes = [];
            $process = proc_open([PHP_BINARY, base_path('tests/Support/Concurrency/fulfilment_race_worker.php'), $task, (string) $orderId, (string) $actorId, $startAt],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            $processes[] = [$process, $pipes];
        }
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $result = json_decode(trim((string) collect(explode("\n", trim((string) $out)))->last()), true);
            $this->assertIsArray($result, "Worker output was not JSON: {$out} {$err}");
            $this->assertArrayNotHasKey('error', $result, 'Unexpected worker failure: '.($result['error'] ?? ''));
            $results[] = $result;
        }
        $this->assertLessThan(collect($results)->min('finished'), collect($results)->max('started'), 'The workers did not overlap.');

        return $results;
    }

    private function accepted(): Order
    {
        return app(OrderAdminService::class)->accept($this->order($this->customer(), $this->branchModel, '9'), $this->admin, 20)->fresh();
    }

    private function assigned(): Order
    {
        return app(OrderAdminService::class)->assignDriver($this->accepted(), $this->driverModel, $this->admin)->fresh();
    }

    private function delivered(): Order
    {
        $order = $this->assigned();
        app(DriverDeliveryService::class)->pickUp($this->driverModel, $order->id);

        return app(DriverDeliveryService::class)->deliver($this->driverModel, $order->id, '9', null, null)->fresh();
    }

    private function returning(): string
    {
        return 'return:'.base64_encode((string) json_encode(['lat' => 33.502, 'lng' => 36.3, 'accuracy_m' => 5, 'recorded_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')]));
    }

    public function test_a_return_and_a_new_order_at_the_same_instant_never_share_a_finished_trip(): void
    {
        foreach (range(1, 4) as $round) {
            $this->delivered();
            $old = DriverTrip::query()->where('driver_id', $this->driverModel->id)->whereIn('status', DriverTrip::OPEN_STATUSES)->sole();
            $next = $this->accepted();
            [$return, $assign] = $this->race([[$this->returning().'', 0, $this->driverModel->id], ['assign:'.$this->driverModel->id.($round % 2 ? '' : '@15'), $next->id, $this->admin->id]]);
            $this->assertTrue($assign['ok'], json_encode($assign));
            $tripOfNext = (int) DriverTripOrder::query()->where('order_id', $next->id)->whereNull('detached_at')->sole()->driver_trip_id;
            if ($return['ok']) {
                $this->assertSame('trip-'.$old->id, $return['result']);
                $this->assertSame(DriverTrip::STATUS_COMPLETED, $old->fresh()->status);
                $this->assertNotSame($old->id, $tripOfNext, 'The finished trip is never reopened.');
            } else {
                $this->assertSame('orders_open', $return['code']);
                $this->assertSame($old->id, $tripOfNext);
                $this->assertNull($old->fresh()->return_locked_at);
            }
            app(DriverDeliveryService::class)->pickUp($this->driverModel, $next->id);
            app(DriverDeliveryService::class)->deliver($this->driverModel, $next->id, '9', null, null);
            $this->assertTrue($this->race([[$this->returning(), 0, $this->driverModel->id]])[0]['ok']);
        }
    }

    public function test_repeated_returns_record_one_trip_and_one_distance(): void
    {
        $this->delivered();
        $results = $this->race(array_fill(0, 4, [$this->returning(), 0, $this->driverModel->id]));
        $this->assertCount(1, array_unique(array_map(fn ($r) => $r['result'] ?? $r['code'] ?? $r['error'], $results)), json_encode($results));
        $trip = DriverTrip::query()->sole();
        $this->assertSame(DriverTrip::STATUS_COMPLETED, $trip->status);
    }

    public function test_simultaneous_settlement_requests_create_one_settlement(): void
    {
        $results = $this->race(array_fill(0, 4, ['settle_request', 0, $this->driverModel->id]));
        $this->assertSame([], array_filter($results, fn ($r) => ! $r['ok']), json_encode($results));
        $this->assertSame(DriverCashSettlement::STATUS_SETTLED, DriverCashSettlement::query()->sole()->status);
        $this->assertSame(1, DB::table('admin_audit_logs')->where('action', 'settlement.auto_completed')->count());
    }

    public function test_cash_collected_while_asking_is_never_closed_as_zero(): void
    {
        foreach ([0, 10, 25] as $delay) {
            $driver = $this->driverModel = $this->driver($this->cityModel);
            $order = $this->assigned();
            app(DriverDeliveryService::class)->pickUp($driver, $order->id);
            [$settle, $deliver] = $this->race([['settle_request@'.$delay, 0, $driver->id], ['deliver:9', $order->id, $driver->id]]);
            $this->assertTrue($deliver['ok'], json_encode($deliver));
            $this->assertTrue($settle['ok'], json_encode($settle));
            $payment = OrderPayment::query()->where('order_id', $order->id)->sole();
            $this->assertSame('9.0000', (string) $payment->collected_amount);
            $inside = $payment->driver_cash_settlement_id !== null ? DriverCashSettlement::query()->findOrFail($payment->driver_cash_settlement_id) : null;
            $this->assertNotSame(DriverCashSettlement::STATUS_SETTLED, $inside?->status, 'The 9 collected are still owed.');
            $this->assertSame('pending_review', app(DriverSettlementRequestService::class)->request($driver->fresh())['outcome']);
        }
    }

    public function test_two_handovers_of_one_pickup_order_complete_it_once(): void
    {
        $this->branchModel->store->forceFill(['store_app_enabled' => true])->save();
        $this->branchModel->forceFill(['store_app_enabled' => true, 'pickup_enabled' => true])->save();
        $account = new StoreAccount;
        $account->forceFill(['store_id' => $this->branchModel->store_id, 'username' => 'race-pickup', 'name' => 'Counter', 'role' => 'manager', 'language' => 'en',
            'password' => 'race-password-1', 'must_change_password' => false, 'all_branches' => true, 'is_active' => true])->save();
        foreach ([['hand_over', 'hand_over'], ['hand_over', 'hand_over_admin'], ['hand_over', 'cancel']] as [$one, $two]) {
            $order = $this->order($this->customer(), $this->branchModel, '10');
            Order::query()->whereKey($order->id)->update(['fulfillment_method' => Order::METHOD_PICKUP]);
            $code = app(PickupService::class)->open($order->fresh())->code;
            app(OrderAdminService::class)->accept($order->fresh(), $this->admin);
            app(FulfilmentService::class)->confirmByStore($account, $order->id, 10, null);
            app(FulfilmentService::class)->markReadyByStore($account, $order->id, null);

            $results = $this->race([["{$one}:{$code}", $order->id, $account->id], [$two === 'cancel' ? 'cancel' : "{$two}:{$code}", $order->id, $two === 'hand_over' ? $account->id : $this->admin->id]]);
            $this->assertSame([], array_filter($results, fn ($r) => isset($r['error'])), json_encode($results));
            $status = $order->fresh()->status;
            $entries = StoreSettlementEntry::query()->where('order_id', $order->id)->count();
            $two === 'cancel'
                ? $this->assertContains([$status, $entries], [[OrderStatus::Delivered, 1], [OrderStatus::Cancelled, 0]])
                : $this->assertSame([OrderStatus::Delivered, 1], [$status, $entries]);
            $this->assertSame(1, OrderStatusHistory::query()->where('order_id', $order->id)->whereIn('to_status', ['delivered', 'cancelled'])->count());
        }
    }
}
