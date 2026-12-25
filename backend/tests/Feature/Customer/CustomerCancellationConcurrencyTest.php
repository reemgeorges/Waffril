<?php

namespace Tests\Feature\Customer;

use App\Enums\OrderStatus;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\City;
use App\Models\Currency;
use App\Models\Driver;
use App\Models\DriverTripOrder;
use App\Models\Order;
use App\Models\OrderCancellation;
use App\Models\OrderCancellationRequest;
use App\Models\OrderFulfilment;
use App\Models\OrderPayment;
use App\Models\OrderRefund;
use App\Models\OrderStatusHistory;
use App\Models\PlusCycle;
use App\Models\PlusMembership;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Models\Store;
use App\Models\StoreAccount;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Customer\CustomerOrderService;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Order\OrderAdminService;
use App\Services\Plus\PlusService;
use App\Services\Wallet\WalletLedger;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\WaffrliFixtures;
use Tests\TestCase;

/**
 * WAFFRLI customer phase 7 (2026-12-25) — REAL concurrency on MySQL: the
 * customer cancels while the store, an administrator, a driver assignment
 * or a second tap touches the same order. Every competitor is a separate
 * PHP process with its own database connection.
 *
 * Two kinds of race:
 *  - decideWhileWaiting(): this process holds the order's row lock until the
 *    competitors are proven to wait for it (InnoDB reports LOCK WAIT), takes
 *    its decision and commits. The interleaving is the same on every run, so
 *    a missing check after the lock always fails here.
 *  - race(): all competitors start at the same instant, repeatedly; whoever
 *    wins, assertConsistent() accepts only one coherent outcome.
 *
 * Runs on the disposable test databases only (locally waffrli_test, CI
 * waffrli_testing); skipped on SQLite.
 */
#[Group('mysql')]
class CustomerCancellationConcurrencyTest extends TestCase
{
    use WaffrliFixtures;

    private const DATABASES = ['waffrli_test', 'waffrli_testing'];

    private static bool $migrated = false;

    private Admin $admin;

    private City $city;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql' || ! in_array(DB::connection()->getDatabaseName(), self::DATABASES, true)) {
            $this->markTestSkipped('NOT RUN: requires an isolated MySQL 8 test database.');
        }
        // Separate connections only see committed rows, so no test transaction: one fresh schema for the
        // class, own customers and stores per test, and a fresh schema again for the class that follows.
        if (! self::$migrated) {
            $this->artisan('migrate:fresh')->assertSuccessful();
            (new AdminAccessSeeder)->run();
            self::$migrated = true;
        }
        RefreshDatabaseState::$migrated = false;

        $this->usd = Currency::query()->where('code', 'USD')->first();
        $this->usd();
        $this->admin = Admin::factory()->create(['is_active' => true]);
        $this->admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $this->city = $this->city();
        $this->user = $this->customer();
    }

    public static function tearDownAfterClass(): void
    {
        self::$migrated = false;
        parent::tearDownAfterClass();
    }

    /* ------------------------------------------------------------------ fixtures */

    private function shop(bool $app): Branch
    {
        $store = $this->store();
        $branch = $this->branch($store, $this->city);
        $store->forceFill(['store_app_enabled' => $app])->save();
        $branch->forceFill(['store_app_enabled' => $app])->save();

        return $branch->fresh();
    }

    private function employee(Branch $branch): StoreAccount
    {
        $account = new StoreAccount;
        $account->forceFill(['store_id' => $branch->store_id, 'username' => 'u-'.Str::lower(Str::random(8)), 'name' => 'Employee', 'role' => 'manager', 'language' => 'en',
            'password' => 'race-password-1', 'must_change_password' => false, 'all_branches' => true, 'is_active' => true])->save();

        return $account;
    }

    /** 10.00 paid 4.00 from the wallet and 6.00 in cash, with a Plus free delivery: every effect a cancellation reverses. */
    private function placed(Branch $branch): Order
    {
        $this->fundWallet($this->user, $branch, '4', $this->admin);
        $cycle = PlusCycle::query()->whereHas('membership', fn ($q) => $q->where('user_id', $this->user->id))->first();
        if ($cycle === null) {
            $plan = PlusPlan::query()->firstOrCreate(['code' => PlusPlan::DEFAULT_CODE], ['name' => ['en' => 'Gold'], 'free_deliveries_per_cycle' => 50, 'display_price' => 5]);
            $cycle = app(PlusService::class)->approveNew(PlusRequest::create(['user_id' => $this->user->id, 'type' => 'new', 'requested_plan_id' => $plan->id]), $this->admin, PlusMembership::POLICY_MONTHLY);
        }
        $this->assertTrue(app(PlusService::class)->consumeFreeDelivery($cycle));
        $this->user->notifications()->delete();

        return $this->order($this->user, $branch, '10', ['wallet' => '4', 'free_delivery' => $cycle]);
    }

    private function approved(Branch $branch): Order
    {
        return app(OrderAdminService::class)->accept($this->placed($branch), $this->admin)->fresh();
    }

    /* ------------------------------------------------------------------ competitors */

    /** @param array{0: string, 1: int, 2: int} $task [action[:argument], order id, actor id] */
    private function start(array $task, float $at): array
    {
        $pipes = [];
        $process = proc_open([PHP_BINARY, base_path('tests/Support/Concurrency/fulfilment_race_worker.php'), $task[0], (string) $task[1], (string) $task[2], sprintf('%.6F', $at)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /** @return list<array<string, mixed>> */
    private function finish(array $workers): array
    {
        $results = [];
        foreach ($workers as [$process, $pipes]) {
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

        return $results;
    }

    /**
     * The competitors have read the order and wait for its row; $decision is
     * then taken here, in the transaction that holds the row, and committed.
     */
    private function decideWhileWaiting(Order $order, array $tasks, ?callable $decision = null): array
    {
        $workers = [];
        DB::beginTransaction();
        try {
            Order::query()->lockForUpdate()->findOrFail($order->id);
            $workers = array_map(fn ($task) => $this->start($task, microtime(true)), $tasks);
            $deadline = microtime(true) + 30;
            do {
                usleep(150_000);
                $waiting = (int) DB::selectOne("select count(*) as n from information_schema.innodb_trx where trx_state = 'LOCK WAIT' and trx_mysql_thread_id <> connection_id()")->n;
            } while ($waiting < count($tasks) && microtime(true) < $deadline);
            $this->assertSame(count($tasks), $waiting, 'The competitors never waited for the order.');
            $decision && $decision();
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            array_map(fn ($w) => proc_terminate($w[0]), $workers);
            throw $e;
        }

        return $this->finish($workers);
    }

    private function race(array $tasks): array
    {
        $at = microtime(true) + 1.0 + 0.25 * count($tasks);
        $results = $this->finish(array_map(fn ($task) => $this->start($task, $at), $tasks));
        $this->assertLessThan(collect($results)->min('finished'), collect($results)->max('started'), 'The workers did not overlap.');

        return $results;
    }

    /* ------------------------------------------------------------------ what must hold */

    private function told(object $who, Order $order, string $event): int
    {
        return $who->notifications()->where('type', $event)->where('data->order_id', $order->id)->count();
    }

    private function moves(Order $order, OrderStatus $to): int
    {
        return OrderStatusHistory::query()->where('order_id', $order->id)->where('to_status', $to->value)->count();
    }

    /** One coherent story across status, history, preparation, trip, money, Plus and notifications. */
    private function assertConsistent(Order $order, int $freeDeliveriesUsedBefore): Order
    {
        $order = $order->fresh();
        $cancelled = $order->status === OrderStatus::Cancelled;
        $wallet = OrderPayment::query()->where('order_id', $order->id)->whereHas('method', fn ($q) => $q->where('kind', 'wallet'))->sole();
        $cash = OrderPayment::query()->where('order_id', $order->id)->whereHas('method', fn ($q) => $q->where('kind', 'cash'))->sole();
        $reversals = WalletTransaction::query()->where('order_id', $order->id)->where('type', WalletTransaction::TYPE_ORDER_PAYMENT_REVERSAL)->get();
        $f = OrderFulfilment::query()->where('order_id', $order->id)->first();

        $this->assertSame($cancelled ? 1 : 0, OrderCancellation::query()->where('order_id', $order->id)->count(), 'cancellation records');
        $this->assertSame($cancelled ? 1 : 0, $this->moves($order, OrderStatus::Cancelled), 'moves to cancelled');
        $this->assertSame($cancelled ? 1 : 0, $this->told($this->user, $order, 'order.cancelled'), 'customer told about a cancellation');
        $this->assertSame($cancelled ? ['4.0000'] : [], $reversals->map(fn ($t) => (string) $t->amount)->all(), 'wallet reversals');
        $this->assertSame($cancelled ? ['reversed', '4.0000'] : ['paid', '0.0000'], [$wallet->status, (string) $wallet->reversed_amount]);
        $this->assertSame([$cancelled ? 'cancelled' : 'pending', '0.0000'], [$cash->status, (string) $cash->collected_amount]);
        $this->assertSame(0, OrderRefund::query()->where('order_id', $order->id)->count(), 'refunds');
        $this->assertSame($freeDeliveriesUsedBefore - ($cancelled ? 1 : 0), (int) PlusCycle::query()->find($order->plus_cycle_id)->free_deliveries_used, 'free delivery given back once');
        foreach (Wallet::query()->where('user_id', $this->user->id)->get() as $w) {
            $this->assertTrue(app(WalletLedger::class)->isConsistent($w), 'wallet ledger');
        }
        $this->assertSame(OrderStatusHistory::query()->where('order_id', $order->id)->orderByDesc('id')->value('to_status') ?? 'pending', $order->status->value, 'history and status');
        if ($f !== null) {
            $this->assertSame($cancelled, $f->state->value === 'cancelled', 'preparation and order');
            $this->assertSame($order->status === OrderStatus::Pending, $f->state->value === 'awaiting_store', 'confirmation and order');
        }
        if ($cancelled) {
            $this->assertSame(0, DriverTripOrder::query()->where('order_id', $order->id)->whereNull('outcome')->count(), 'order left the trip');
            $record = OrderCancellation::query()->where('order_id', $order->id)->sole();
            $this->assertFalse($record->cancelled_by === 'customer' && $record->from_status !== 'pending', "a customer cancelled an order that was already {$record->from_status}");
        }

        return $order;
    }

    private function used(Order $order): int
    {
        return (int) PlusCycle::query()->find($order->plus_cycle_id)->free_deliveries_used;
    }

    /* ------------------------------------------------------------------ 1. store confirmation */

    public function test_customer_cancellation_against_store_confirmation(): void
    {
        $branch = $this->shop(app: true);
        $store = $this->employee($branch);

        // The store's confirmation is committed while the cancellation waits: the customer must ask instead.
        $order = $this->approved($branch);
        $used = $this->used($order);
        [$cancel] = $this->decideWhileWaiting($order, [['customer_cancel', $order->id, $this->user->id]],
            fn () => app(FulfilmentService::class)->confirmByStore($store, $order->id, 20, null));
        $this->assertSame(OrderStatus::Accepted, $this->assertConsistent($order, $used)->status, json_encode($cancel));
        $this->assertSame([false, 409, 'cancel_not_allowed'], [$cancel['ok'], $cancel['status'], $cancel['code']]);
        $this->assertSame([1, 0], [$this->told($this->user, $order, 'order.accepted'), $this->told($store, $order, 'store.cancelled')]);

        // The cancellation is committed while the store's confirmation waits.
        $order = $this->approved($branch);
        $used = $this->used($order);
        [$confirm] = $this->decideWhileWaiting($order, [['confirm:20', $order->id, $store->id]],
            fn () => app(CustomerOrderService::class)->cancel($this->user, $order->id, null));
        $this->assertSame(OrderStatus::Cancelled, $this->assertConsistent($order, $used)->status);
        $this->assertSame([false, 409, 'order_cancelled'], [$confirm['ok'], $confirm['status'], $confirm['code']]);
        $this->assertSame([0, 1], [$this->told($this->user, $order, 'order.accepted'), $this->told($store, $order, 'store.cancelled')]);

        // No fixed order: exactly one of them wins.
        foreach (range(1, 3) as $round) {
            $order = $this->approved($branch);
            $used = $this->used($order);
            $results = collect($this->race([['customer_cancel', $order->id, $this->user->id], ['confirm:20', $order->id, $store->id]]));
            $status = $this->assertConsistent($order, $used)->status;
            $this->assertCount(1, $results->where('ok', true), "round {$round}: ".$results->toJson());
            $this->assertSame($results->firstWhere('ok', true)['action'] === 'confirm' ? OrderStatus::Accepted : OrderStatus::Cancelled, $status);
        }
    }

    /* ------------------------------------------------------------------ 2. administrator approval */

    public function test_customer_cancellation_against_administrator_approval(): void
    {
        $admin = app(OrderAdminService::class);

        // Manual store: the approval confirms in the same step, so the order is accepted.
        $manual = $this->shop(app: false);
        $order = $this->placed($manual);
        $used = $this->used($order);
        [$cancel] = $this->decideWhileWaiting($order, [['customer_cancel', $order->id, $this->user->id]], fn () => $admin->accept($order, $this->admin, 20));
        $this->assertSame(OrderStatus::Accepted, $this->assertConsistent($order, $used)->status, json_encode($cancel));
        $this->assertSame([false, 409, 'cancel_not_allowed'], [$cancel['ok'], $cancel['status'], $cancel['code']]);

        // Store Application: after the approval the order is still pending (the store has not confirmed), so the
        // cancellation stands; the preparation created a moment ago ends with it and the store hears about both.
        $app = $this->shop(app: true);
        $store = $this->employee($app);
        $order = $this->placed($app);
        $used = $this->used($order);
        [$cancel] = $this->decideWhileWaiting($order, [['customer_cancel', $order->id, $this->user->id]], fn () => $admin->accept($order, $this->admin));
        $this->assertTrue($cancel['ok'], json_encode($cancel));
        $this->assertSame(OrderStatus::Cancelled, $this->assertConsistent($order, $used)->status);
        $this->assertSame([1, 1], [$this->told($store, $order, 'store.new_order'), $this->told($store, $order, 'store.cancelled')]);

        // The cancellation is committed while the approval waits: no preparation is ever created.
        $order = $this->placed($app);
        $used = $this->used($order);
        [$approve] = $this->decideWhileWaiting($order, [['approve', $order->id, $this->admin->id]], fn () => app(CustomerOrderService::class)->cancel($this->user, $order->id, null));
        $this->assertFalse($approve['ok']);
        $this->assertSame(OrderStatus::Cancelled, $this->assertConsistent($order, $used)->status);
        $this->assertNull($order->fulfilment()->first());
        $this->assertSame(0, $this->told($store, $order, 'store.new_order'));

        foreach (range(1, 2) as $round) {
            $order = $this->placed($manual);
            $used = $this->used($order);
            $results = collect($this->race([['customer_cancel', $order->id, $this->user->id], ['approve:20', $order->id, $this->admin->id]]));
            $this->assertConsistent($order, $used);
            $this->assertCount(1, $results->where('ok', true), "round {$round}: ".$results->toJson());
        }
    }

    /* ------------------------------------------------------------------ 3. duplicates */

    public function test_duplicate_cancellations_have_one_effect_and_the_same_answer(): void
    {
        $branch = $this->shop(app: true);
        $store = $this->employee($branch);

        // Four taps (or retries of a lost answer) waiting together.
        $order = $this->approved($branch);
        $used = $this->used($order);
        $results = collect($this->decideWhileWaiting($order, array_fill(0, 4, ['customer_cancel', $order->id, $this->user->id])));
        $this->assertSame(OrderStatus::Cancelled, $this->assertConsistent($order, $used)->status);
        $this->assertCount(4, $results->where('ok', true), 'Each tap gets the cancelled order: '.$results->toJson());

        // A later retry gets the same answer and changes nothing.
        $this->assertSame(OrderStatus::Cancelled, app(CustomerOrderService::class)->cancel($this->user, $order->id, null)->status);
        $this->assertConsistent($order, $used);

        // The customer and an administrator cancel together: one cancellation, one reversal.
        $order = $this->approved($branch);
        $used = $this->used($order);
        $this->race([['customer_cancel', $order->id, $this->user->id], ['cancel', $order->id, $this->admin->id], ['customer_cancel', $order->id, $this->user->id]]);
        $this->assertSame(OrderStatus::Cancelled, $this->assertConsistent($order, $used)->status);

        // After the confirmation only a request is possible: one is recorded, however often it is sent.
        $order = $this->approved($branch);
        $used = $this->used($order);
        app(FulfilmentService::class)->confirmByStore($store, $order->id, 20, null);
        $results = collect($this->decideWhileWaiting($order, array_fill(0, 3, ['customer_request', $order->id, $this->user->id])));
        $this->assertCount(1, $results->where('ok', true), $results->toJson());
        $this->assertSame([409], $results->where('ok', false)->pluck('status')->unique()->values()->all());
        $this->assertSame(1, OrderCancellationRequest::query()->where('order_id', $order->id)->count());
        $this->assertSame(OrderStatus::Accepted, $this->assertConsistent($order, $used)->status);
    }

    /* ------------------------------------------------------------------ 4. driver assignment and pickup */

    public function test_customer_cancellation_against_driver_assignment_and_pickup(): void
    {
        $orders = app(OrderAdminService::class);
        $branch = $this->shop(app: false);
        $driver = $this->driver($this->city);

        // The screen still says "pending" while the order is approved and given to a driver.
        $order = $this->placed($branch);
        $used = $this->used($order);
        [$cancel] = $this->decideWhileWaiting($order, [['customer_cancel', $order->id, $this->user->id]], function () use ($orders, $order, $driver) {
            $orders->assignDriver($orders->accept($order, $this->admin, 20), $driver, $this->admin);
        });
        $this->assertAssigned($order, $driver, $used, json_encode($cancel));
        $this->assertSame([false, 409, 'cancel_not_allowed'], [$cancel['ok'], $cancel['status'], $cancel['code']]);

        // An accepted order: the request and the assignment are both kept; only an administrator may cancel now.
        $second = $this->driver($this->city);
        $order = $this->placed($branch);
        $used = $this->used($order);
        $orders->accept($order, $this->admin, 20);
        $results = $this->race([['customer_cancel', $order->id, $this->user->id], ["assign:{$second->id}", $order->id, $this->admin->id], ['customer_request', $order->id, $this->user->id]]);
        $this->assertSame([false, true, true], array_column($results, 'ok'), json_encode($results));
        $this->assertAssigned($order, $second, $used);
        $this->assertSame(1, OrderCancellationRequest::query()->where('order_id', $order->id)->where('status', 'pending')->count());

        // The driver collects the order while an administrator without "cancel after pickup" cancels it.
        $clerk = Admin::factory()->create(['is_active' => true]);
        $clerk->givePermissionTo('orders.cancel');
        [$cancel] = $this->decideWhileWaiting($order, [['cancel_after_pickup:disposed', $order->id, $clerk->id]],
            fn () => app(DriverDeliveryService::class)->pickUp($second, $order->id));
        $this->assertSame([false, 403], [$cancel['ok'], $cancel['status'] ?? null], json_encode($cancel));
        $this->assertSame(OrderStatus::PickedUp, $this->assertConsistent($order, $used)->status);
    }

    private function assertAssigned(Order $order, Driver $driver, int $used, string $message = ''): void
    {
        $fresh = $this->assertConsistent($order, $used);
        $this->assertSame([OrderStatus::Assigned, (int) $driver->id], [$fresh->status, (int) $fresh->driver_id], $message);
        $this->assertSame(1, DriverTripOrder::query()->where('order_id', $order->id)->whereNull('outcome')->count(), 'the order stays in the trip');
        $this->assertSame(0, $this->told($driver, $order, 'driver.order_cancelled'));
    }
}
