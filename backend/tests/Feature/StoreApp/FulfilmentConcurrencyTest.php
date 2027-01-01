<?php

namespace Tests\Feature\StoreApp;

use App\Enums\OrderStatus;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\City;
use App\Models\Driver;
use App\Models\OperationalAlert;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\OrderFulfilmentEvent;
use App\Models\OrderRestaurantPayment;
use App\Models\OrderStatusHistory;
use App\Models\RestaurantPaymentCheck;
use App\Models\RestaurantPaymentClaim;
use App\Models\Store;
use App\Models\StoreAccount;
use App\Services\Driver\RestaurantPaymentClaimService;
use App\Services\Driver\RestaurantPaymentHoldService;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Order\OrderAdminService;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\WaffrliFixtures;
use Tests\TestCase;

/**
 * WAFFRLI (2026-12-26, phase 6) — REAL concurrency on MySQL: separate PHP
 * processes confirm, change, finish, cancel and collect the same order at
 * the same instant. Whoever wins, the order has one consistent history.
 *
 * Runs only against the ISOLATED waffrli_test database; skipped elsewhere:
 *
 *   DB_CONNECTION=mysql DB_DATABASE=waffrli_test php artisan test --group mysql
 */
#[Group('mysql')]
class FulfilmentConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as migrateIsolatedDatabase;
    }
    use WaffrliFixtures;

    private Admin $admin;

    private City $city;

    private Store $store;

    private Branch $branch;

    private StoreAccount $a;

    private StoreAccount $b;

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
        $this->city = $this->city();
        $this->store = $this->store();
        $this->store->forceFill(['store_app_enabled' => true])->save();
        $this->branch = $this->branch($this->store, $this->city);
        $this->branch->forceFill(['store_app_enabled' => true])->save();
        [$this->a, $this->b] = [$this->account(), $this->account()];
    }

    /** The migration refuses to roll back once a store has confirmed orders; this isolated database is emptied of them first. */
    protected function tearDown(): void
    {
        if (DB::connection()->getDatabaseName() === 'waffrli_test') {
            DB::table('order_status_histories')->where('actor_type', 'store')->update(['actor_type' => 'system']);
        }
        parent::tearDown();
    }

    private function account(): StoreAccount
    {
        $account = new StoreAccount;
        $account->forceFill(['store_id' => $this->store->id, 'username' => 'u-'.Str::lower(Str::random(8)), 'name' => 'Employee', 'role' => 'manager', 'language' => 'en',
            'password' => 'race-password-1', 'must_change_password' => false, 'all_branches' => true, 'is_active' => true])->save();

        return $account;
    }

    private function placed(): Order
    {
        return $this->order($this->customer(), $this->branch, '10');
    }

    private function approved(bool $pastDeadline = false): Order
    {
        $order = app(OrderAdminService::class)->accept($this->placed(), $this->admin);
        if ($pastDeadline) {
            OrderFulfilment::query()->where('order_id', $order->id)->update(['confirmation_deadline_at' => now()->subSeconds(5), 'reminded_at' => now()->subMinute(), 'next_due_at' => now()->subSeconds(5)]);
        }

        return $order;
    }

    private function preparing(): Order
    {
        $order = $this->approved();
        app(FulfilmentService::class)->confirmByStore($this->a, $order->id, 20, null);

        return $order->fresh();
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

    private function f(Order $order): OrderFulfilment
    {
        return OrderFulfilment::query()->where('order_id', $order->id)->sole();
    }

    private function events(Order $order, string $type): int
    {
        return OrderFulfilmentEvent::query()->where('order_id', $order->id)->where('type', $type)->count();
    }

    private function moves(Order $order, OrderStatus $to): int
    {
        return OrderStatusHistory::query()->where('order_id', $order->id)->where('to_status', $to->value)->count();
    }

    /** @param list<array<string, mixed>> $results */
    private function winners(array $results, ?string $action = null): int
    {
        return collect($results)->where('ok', true)->when($action, fn ($c) => $c->where('action', $action))->count();
    }

    /** Money and stock records of an order: nothing in this file may ever add one. */
    private function ledger(Order $order): array
    {
        return [
            'order' => $order->fresh()->only(['subtotal', 'grand_total', 'delivery_fee', 'items_discount_total', 'store_payable_amount', 'store_payable_syp']),
            'payments' => $order->payments()->count(),
            'driver_fees' => DB::table('driver_trips')->count(),
        ];
    }

    /** Driver phase 7: the restaurant is recorded as paid once, whoever answers first. */
    public function test_a_late_restaurant_payment_is_recorded_once(): void
    {
        [$first, $second] = [$this->driver($this->city), $this->driver($this->city)];
        for ($round = 0; $round < 4; $round++) {
            $order = $this->preparing();
            $order->forceFill(['restaurant_payable_amount' => '6'])->save();
            app(OrderAdminService::class)->assignDriver($order->fresh(), $first, $this->admin);
            app(OrderAdminService::class)->assignDriver($order->fresh(), $second, $this->admin, 'not_paid');
            $this->race(array_fill(0, 3, ['claim:6', $order->id, $first->id]));
            $claim = RestaurantPaymentClaim::query()->where('order_id', $order->id)->sole();
            $this->assertSame('pending', $claim->status);

            $results = $this->race([
                ['claim_approve:'.$claim->id, $order->id, $this->admin->id], ['claim_approve:'.$claim->id, $order->id, $this->admin->id],
                ['claim_reject:'.$claim->id, $order->id, $this->admin->id], ['restaurant_payment:6', $order->id, $second->id],
            ]);
            $payment = OrderRestaurantPayment::query()->where('order_id', $order->id)->sole();
            $claim->refresh();
            $this->assertSame((int) $payment->driver_id === $first->id, $claim->status === 'approved', json_encode($results));
            $this->assertSame($claim->status === 'approved' ? $payment->id : null, $claim->order_restaurant_payment_id);
            $this->assertLessThanOrEqual(1, $this->winners($results, 'claim_approve'));
            // Phase 7.1: while the claim waits, the second driver is refused instead of paying a second time.
            $answer = collect($results)->firstWhere('action', 'restaurant_payment');
            $this->assertTrue($answer['ok'] || $answer['code'] === 'restaurant_payment_on_hold', json_encode($results));
        }
    }

    /**
     * Driver phase 7.1: a claim and the next driver's payment at the same instant. If the claim is first, the
     * payment is refused; if the payment is first, the claim waits. Never two payments, never a payment accepted
     * after a claim is pending.
     */
    public function test_a_claim_and_the_next_drivers_payment_never_both_count(): void
    {
        [$first, $second] = [$this->driver($this->city), $this->driver($this->city)];
        $seen = [];
        for ($round = 0; $round < 8; $round++) {
            $order = $this->restaurantOrder($first);
            app(OrderAdminService::class)->assignDriver($order->fresh(), $second, $this->admin, 'not_paid');
            // The payments start a little later each round, so that both orders of arrival happen.
            $payment = 'restaurant_payment:6@'.($round * 6);
            $results = $this->race([['claim:6', $order->id, $first->id], [$payment, $order->id, $second->id], [$payment, $order->id, $second->id]]);
            $claim = RestaurantPaymentClaim::query()->where('order_id', $order->id)->sole();
            $this->assertSame('pending', $claim->status, 'never approved by itself');
            $paid = OrderRestaurantPayment::query()->where('order_id', $order->id)->get();
            $payments = collect($results)->where('action', 'restaurant_payment');
            $this->assertSame($paid->isEmpty() ? [false, false] : [true, true], $payments->pluck('ok')->all(), json_encode($results));
            if ($paid->isEmpty()) {
                $this->assertSame(['restaurant_payment_on_hold'], $payments->pluck('code')->unique()->values()->all());
            } else {
                $this->assertSame([$second->id], $paid->pluck('driver_id')->map(fn ($id) => (int) $id)->all());
            }
            $seen[$paid->isEmpty() ? 'held' : 'paid'] = true;
        }
        $this->assertArrayHasKey('held', $seen, 'the claim was first at least once');
    }

    /** The order changes driver while the old driver's confirmation, or the new driver's, is on its way. */
    public function test_reassignment_and_payments_at_the_same_instant(): void
    {
        [$first, $second] = [$this->driver($this->city), $this->driver($this->city)];
        for ($round = 0; $round < 8; $round++) {
            $order = $this->restaurantOrder($first);
            $results = collect($this->race([
                ['assign:'.$second->id, $order->id, $this->admin->id], ['restaurant_payment:6', $order->id, $first->id], ['restaurant_payment:6', $order->id, $second->id],
            ]));
            $this->assertTrue($results->firstWhere('action', 'assign')['ok'], $results->toJson());
            $this->assertEmpty($results->pluck('error')->filter(), $results->toJson());
            $payment = OrderRestaurantPayment::query()->where('order_id', $order->id)->first();
            $check = RestaurantPaymentCheck::query()->where('order_id', $order->id)->first();
            if ($payment !== null) {
                // The first driver's confirmation came before the reassignment: theirs, and no open question.
                $this->assertSame([$first->id, null], [(int) $payment->driver_id, $check], $results->toJson());
            } else {
                // Nobody knows whether the first driver paid: the second one was not allowed to.
                $this->assertSame(['open', $first->id], [$check?->status, (int) $check?->driver_id], $results->toJson());
                $this->assertSame(0, $this->winners($results->all(), 'restaurant_payment'), $results->toJson());
            }
        }
    }

    /** Clearing the question and the first driver's claim at the same instant: a pending claim always stops the payment. */
    public function test_clearing_and_a_late_claim_at_the_same_instant(): void
    {
        [$first, $second] = [$this->driver($this->city), $this->driver($this->city)];
        for ($round = 0; $round < 6; $round++) {
            $order = $this->restaurantOrder($first);
            app(OrderAdminService::class)->assignDriver($order->fresh(), $second, $this->admin);
            $results = $this->race([['check_clear', $order->id, $this->admin->id], ['claim:6', $order->id, $first->id], ['restaurant_payment:6', $order->id, $second->id]]);
            $this->assertEmpty(array_filter(array_column($results, 'error')), json_encode($results));
            $this->assertSame('pending', RestaurantPaymentClaim::query()->where('order_id', $order->id)->sole()->status);
            $this->assertSame(0, RestaurantPaymentCheck::query()->where('order_id', $order->id)->where('status', 'open')->count());
            $paid = OrderRestaurantPayment::query()->where('order_id', $order->id)->exists();
            $this->assertSame($paid ? 1 : 0, $this->winners($results, 'restaurant_payment'), json_encode($results));
            $this->assertSame($paid ? null : 'claim_under_review', RestaurantPaymentHoldService::current(Order::query()->findOrFail($order->id))['reason'] ?? null);
        }
    }

    public function test_a_rejected_claim_stated_again_and_the_next_drivers_payment(): void
    {
        [$first, $second] = [$this->driver($this->city), $this->driver($this->city)];
        for ($round = 0; $round < 6; $round++) {
            $order = $this->restaurantOrder($first);
            app(OrderAdminService::class)->assignDriver($order->fresh(), $second, $this->admin, 'not_paid');
            $claims = app(RestaurantPaymentClaimService::class);
            $claim = $claims->submit($first, $order->id, '6', null, (string) Str::uuid(), null, null)['claim'];
            $claims->reject($claim, $this->admin, 'race');
            $results = $this->race([['claim:6', $order->id, $first->id], ['claim:6', $order->id, $first->id], ['restaurant_payment:6', $order->id, $second->id]]);
            $this->assertEmpty(array_filter(array_column($results, 'error')), json_encode($results));
            $this->assertSame(1, collect($results)->where('result', 'submitted')->count(), json_encode($results));
            $claim = RestaurantPaymentClaim::query()->where('order_id', $order->id)->sole();
            $this->assertSame(['pending', 1], [$claim->status, count($claim->earlier_statements)]);
            $this->assertSame(OrderRestaurantPayment::query()->where('order_id', $order->id)->count(), $this->winners($results, 'restaurant_payment'), json_encode($results));
        }
    }

    private function restaurantOrder(Driver $driver): Order
    {
        $order = $this->preparing();
        $order->forceFill(['restaurant_payable_amount' => '6'])->save();

        return app(OrderAdminService::class)->assignDriver($order->fresh(), $driver, $this->admin);
    }

    public function test_approval_and_confirmation_happen_exactly_once(): void
    {
        // Three administrators' clicks on "Accept" (or one, retried by a slow browser).
        $order = $this->placed();
        $ledger = $this->ledger($order);
        $results = $this->race(array_fill(0, 3, ['approve', $order->id, $this->admin->id]));
        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame(1, $this->events($order, 'approved'));
        $this->assertSame(1, $this->a->notifications()->count());

        // Two employees on two devices, with different times: one answer counts.
        $results = $this->race([['confirm:20', $order->id, $this->a->id], ['confirm:35', $order->id, $this->b->id], ['confirm:20', $order->id, $this->a->id], ['confirm:35', $order->id, $this->b->id]]);
        $f = $this->f($order);
        $this->assertSame(1, $this->events($order, 'confirmed'));
        $this->assertSame(1, $this->moves($order, OrderStatus::Accepted));
        $this->assertSame((int) $f->confirmed_by_id === (int) $this->a->id ? 20 : 35, (int) $f->original_prep_minutes);
        $this->assertSame(2, $this->winners($results), 'the winner and its own retry');
        $this->assertSame([409], collect($results)->where('ok', false)->pluck('status')->unique()->values()->all());

        // After the deadline the store and an administrator answer together.
        $late = $this->approved(pastDeadline: true);
        $results = $this->race([['confirm:20', $late->id, $this->a->id], ['admin_confirm:30', $late->id, $this->admin->id], ['sweep', $late->id, $this->admin->id], ['sweep', $late->id, $this->admin->id]]);
        $this->assertSame(1, $this->winners($results, 'confirm') + $this->winners($results, 'admin_confirm'), json_encode($results));
        $this->assertSame(1, $this->events($late, 'confirmed'));
        $this->assertSame(1, $this->moves($late, OrderStatus::Accepted));
        $this->assertSame(0, OperationalAlert::query()->where('order_id', $late->id)->where('type', 'confirmation_timeout')->whereNull('resolved_at')->count());

        // Several schedulers meet the same deadline.
        $silent = $this->approved(pastDeadline: true);
        $this->race(array_fill(0, 4, ['sweep', $silent->id, $this->admin->id]));
        $this->assertSame(1, $this->events($silent, 'confirmation_timeout'));
        $this->assertSame(1, OperationalAlert::query()->where('order_id', $silent->id)->count());
        $this->assertSame(1, $this->a->notifications()->where('data->order_id', $silent->id)->where('type', 'store.confirmation_deadline_exceeded')->count());
        $this->assertSame($ledger, $this->ledger($order));
    }

    public function test_opposite_decisions_leave_one_consistent_outcome(): void
    {
        // Confirm against reject.
        $order = $this->approved();
        $results = $this->race([['confirm:20', $order->id, $this->a->id], ['reject', $order->id, $this->b->id]]);
        $this->assertSame(1, $this->winners($results), json_encode($results));
        $confirmed = $this->winners($results, 'confirm') === 1;
        $this->assertSame($confirmed ? 'preparing' : 'issue', $this->f($order)->state->value);
        $this->assertSame($confirmed ? OrderStatus::Accepted : OrderStatus::Pending, $order->fresh()->status);

        // Confirm against cancel: the cancellation always stands, never a cancelled order in preparation.
        $order = $this->approved();
        $this->race([['confirm:20', $order->id, $this->a->id], ['cancel', $order->id, $this->admin->id], ['confirm:20', $order->id, $this->b->id]]);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $f = $this->f($order);
        $this->assertSame(['cancelled', null], [$f->state->value, $f->next_due_at]);
        $this->assertSame(1, $this->moves($order, OrderStatus::Cancelled));

        // Two changes based on the same revision: the second one is told to look again.
        $order = $this->preparing();
        $ready = $this->f($order)->current_ready_at;
        $results = $this->race([['extend:5', $order->id, $this->a->id], ['extend:10', $order->id, $this->b->id]]);
        $this->assertSame(1, $this->winners($results), json_encode($results));
        $this->assertSame(409, collect($results)->firstWhere('ok', false)['status']);
        $this->assertContains((int) $ready->diffInMinutes($this->f($order)->current_ready_at), [5, 10]);
        $this->assertSame(1, (int) $this->f($order)->estimate_changes);

        // A driver is assigned while the time changes: both facts are kept.
        $driver = $this->driver($this->city);
        $this->race([['extend:5', $order->id, $this->a->id], ["assign:{$driver->id}", $order->id, $this->admin->id]]);
        $this->assertSame([OrderStatus::Assigned, 2, $driver->id], [$order->fresh()->status, (int) $this->f($order)->estimate_changes, (int) $order->fresh()->driver_id]);
    }

    /** An order with one more ordinary line and a package of two components. @return array{0: Order, 1: list<array{0: int, 1: ?int}>} */
    private function checklist(): array
    {
        $order = $this->preparing();
        $item = $order->items()->firstOrFail();
        $second = $item->replicate();
        $second->save();
        $package = $item->replicate();
        $package->save();
        DB::table('order_items')->where('id', $package->id)->update(['package_snapshot' => json_encode(['contents' => [['name' => 'A', 'quantity' => 1], ['name' => 'B', 'quantity' => 2]]])]);

        return [$order->fresh(), [[$item->id, null], [$second->id, null], [$package->id, 0], [$package->id, 1]]];
    }

    /** @param list<array{0: int, 1: ?int}> $entries */
    private function pack(array $entries, bool $packed = true, ?int $expected = null): string
    {
        return 'pack:'.base64_encode((string) json_encode(['expected_version' => $expected, 'lines' => array_map(fn ($e) => ['item_id' => $e[0], 'index' => $e[1], 'packed' => $packed], $entries)]));
    }

    private function marks(Order $order): int
    {
        return DB::table('order_packed_lines')->where('order_id', $order->id)->count();
    }

    public function test_two_devices_packing_the_same_order_lose_nothing(): void
    {
        for ($round = 0; $round < 4; $round++) {
            [$order, $e] = $this->checklist();
            $revision = $this->f($order)->revision;
            // Four devices, four different entries.
            $results = $this->race([[$this->pack([$e[0]]), $order->id, $this->a->id], [$this->pack([$e[1]]), $order->id, $this->b->id], [$this->pack([$e[2]]), $order->id, $this->a->id], [$this->pack([$e[3]]), $order->id, $this->b->id]]);
            $this->assertSame([4, 4], [$this->marks($order), (int) $this->f($order)->packing_version], json_encode($results));
            $this->assertEqualsCanonicalizing([1, 2, 3, 4], array_column($results, 'result'), 'every change has its own version');
            $this->assertSame($revision, $this->f($order)->revision);

            // The same new entry at once: one row, one version, both succeed.
            [$order, $e] = $this->checklist();
            $results = $this->race(array_fill(0, 4, [$this->pack([$e[0], $e[2]]), $order->id, $this->a->id]));
            $this->assertSame([4, 2, 1], [$this->winners($results), $this->marks($order), (int) $this->f($order)->packing_version], json_encode($results));

            // Opposite wishes for one entry: the last one holds, and the version counts exactly the real changes.
            $results = $this->race([[$this->pack([$e[0]], false), $order->id, $this->a->id], [$this->pack([$e[0]]), $order->id, $this->b->id]]);
            $this->assertSame(2, $this->winners($results));
            $this->assertSame($this->marks($order) === 2 ? 3 : 2, (int) $this->f($order)->packing_version, json_encode($results));

            // Two devices reconcile from the same old version: exactly one may change it.
            [$order, $e] = $this->checklist();
            $results = $this->race([[$this->pack([$e[0]], true, 0), $order->id, $this->a->id], [$this->pack([$e[1]], true, 0), $order->id, $this->b->id]]);
            $this->assertSame([1, 1], [$this->winners($results), $this->marks($order)], json_encode($results));
            $this->assertSame([409, 'packing_version_conflict'], [collect($results)->firstWhere('ok', false)['status'], collect($results)->firstWhere('ok', false)['code']]);
        }
    }

    /** Marks of different orders are written at once: neither waits for, nor deadlocks with, the other. */
    public function test_restaurants_packing_different_orders_do_not_disturb_each_other(): void
    {
        for ($round = 0; $round < 3; $round++) {
            $lists = array_map(fn () => $this->checklist(), range(1, 5));
            $results = $this->race(array_map(fn ($list) => [$this->pack($list[1]), $list[0]->id, $this->a->id], $lists));
            $this->assertSame(5, $this->winners($results), json_encode($results));
            $this->assertSame([4, 4, 4, 4, 4], array_map(fn ($list) => $this->marks($list[0]), $lists));
        }
    }

    public function test_packing_never_undoes_ready_cancellation_or_takeover(): void
    {
        $seen = [];
        foreach ([['ready', 'ready', 'packing_closed'], ['cancel', 'cancelled', 'packing_closed'], ['take_over', 'preparing', 'taken_over']] as [$action, $state, $code]) {
            // The competitor starts a little earlier or later each round, so that both orders of arrival happen.
            foreach ([[0, 4], [4, 0], [0, 0], [0, 0]] as [$packDelay, $otherDelay]) {
                [$order, $e] = $this->checklist();
                $revision = $this->f($order)->revision;
                $results = $this->race([[$this->pack([$e[0], $e[3]]).'@'.$packDelay, $order->id, $this->a->id], [$action.'@'.$otherDelay, $order->id, $action === 'ready' ? $this->b->id : $this->admin->id]]);
                $pack = collect($results)->firstWhere('action', 'pack');
                $f = $this->f($order);
                $this->assertTrue(collect($results)->firstWhere('action', $action)['ok'], json_encode($results));
                $this->assertSame([$state, $revision + 1], [$f->state->value, (int) $f->revision], json_encode($results));
                $this->assertSame($action === 'take_over', $f->taken_over_at !== null);
                $this->assertSame($pack['ok'] ? [2, 1] : [0, 0], [$this->marks($order), (int) $f->packing_version]);
                if (! $pack['ok']) {
                    $this->assertSame([409, $code], [$pack['status'], $pack['code']]);
                }
                $seen[$action][$pack['ok'] ? 'packed first' : 'refused'][] = $packDelay - $otherDelay;
            }
        }
        fwrite(STDERR, getenv('WAFFRLI_SHOW_COST') ? json_encode($seen)."\n" : '');
    }

    public function test_ready_pickup_and_cancel_never_contradict_each_other(): void
    {
        $order = $this->preparing();
        $driver = $this->driver($this->city);
        app(OrderAdminService::class)->assignDriver($order, $driver, $this->admin);
        $results = $this->race([['ready', $order->id, $this->a->id], ['pickup', $order->id, $driver->id], ['ready', $order->id, $this->b->id]]);
        $pickup = collect($results)->firstWhere('action', 'pickup');
        // Both employees succeed, unless the driver collected the order between their two presses.
        $late = collect($results)->where('action', 'ready')->where('ok', false);
        $this->assertSame($late->isEmpty() ? 2 : 1, $this->winners($results, 'ready'), json_encode($results));
        $this->assertTrue($late->isEmpty() || ($pickup['ok'] && $late->sole()['code'] === 'already_collected'), json_encode($results));
        $this->assertSame(1, $this->events($order, 'ready'));
        $f = $this->f($order);
        if ($pickup['ok']) {
            $this->assertSame(['collected', OrderStatus::PickedUp], [$f->state->value, $order->fresh()->status]);
        } else {
            $this->assertSame([409, 'order_not_ready'], [$pickup['status'], $pickup['code']]);
            $this->assertSame(['ready', OrderStatus::Assigned], [$f->state->value, $order->fresh()->status]);
        }
        $this->assertNotNull($f->ready_at, 'collected only after it was ready');

        // The driver taps "Collected" twice while an administrator cancels.
        $order = $this->preparing();
        $second = $this->driver($this->city);
        app(OrderAdminService::class)->assignDriver($order, $second, $this->admin);
        app(FulfilmentService::class)->markReadyByStore($this->a, $order->id, null);
        $this->race([['pickup', $order->id, $second->id], ['pickup', $order->id, $second->id], ['cancel', $order->id, $this->admin->id]]);
        $order->refresh();
        $this->assertLessThanOrEqual(1, $this->moves($order, OrderStatus::PickedUp));
        $this->assertSame($order->status === OrderStatus::Cancelled ? 'cancelled' : 'collected', $this->f($order)->state->value);
        $this->assertSame(0, OrderFulfilment::query()->where('order_id', $order->id)->whereNotNull('next_due_at')->count());

        // A provisioning form sent four times makes one account.
        $before = StoreAccount::query()->count();
        $key = (string) Str::uuid();
        $results = $this->race(array_fill(0, 4, ['provision:'.$key, $this->store->id, $this->admin->id]));
        $this->assertSame($before + 1, StoreAccount::query()->count());
        $this->assertCount(1, collect($results)->pluck('result')->unique());
        $this->artisan('waffrli:fulfilment-reconcile')->assertSuccessful();
    }
}
