<?php

namespace Tests\Feature\StoreApp;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\AdminAuditLog;
use App\Models\OperationalAlert;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Services\Fulfilment\FulfilmentMonitor;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\StoreApp\StoreAccountService;
use App\Services\StoreApp\StoreAppAccess;
use Illuminate\Support\Carbon;
use RuntimeException;

/** WAFFRLI (2026-12-26, phase 6) — server deadlines, alerts, and the administrators' intervention. */
class FulfilmentDeadlineTest extends StoreAppTestCase
{
    private function service(): FulfilmentService
    {
        return app(FulfilmentService::class);
    }

    /** @param array<string, mixed> $values */
    private function refused(callable $action): BusinessRuleException
    {
        try {
            $action();
        } catch (BusinessRuleException $e) {
            return $e;
        }
        $this->fail('The action was allowed.');
    }

    public function test_reminder_then_timeout_each_once_and_the_store_may_still_confirm(): void
    {
        $order = $this->approved();
        $this->travel(119)->seconds();
        $this->sweep();
        $this->assertSame(['store.new_order'], $this->told($this->manager));

        $this->travel(2)->seconds();
        $this->sweep();
        $this->sweep();
        $this->assertSame(['store.new_order', 'store.confirmation_reminder'], $this->told($this->manager));
        $this->assertSame([], $this->alerts($order));

        $this->travel(60)->seconds();
        $this->sweep();
        $this->sweep();
        $this->artisan('waffrli:fulfilment-sweep')->assertSuccessful();
        $this->assertSame(['store.new_order', 'store.confirmation_reminder', 'store.confirmation_deadline_exceeded'], $this->told($this->manager));
        $this->assertSame(['confirmation_timeout'], $this->alerts($order));
        $f = $this->f($order);
        // Nothing is decided automatically.
        $this->assertSame([FulfilmentState::AwaitingStore, OrderStatus::Pending, 1], [$f->state, $order->fresh()->status, $f->timeout_count]);
        $this->assertNull($f->next_due_at, 'no further wake-ups for an order that waits for a person');

        $this->travel(4)->minutes();
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 15])->assertOk();
        $f = $this->f($order);
        $this->assertSame([OrderFulfilment::METHOD_STORE, false], [$f->confirmation_method, $f->admin_intervention]);
        $this->assertSame([], $this->alerts($order));
        $this->assertSame('condition_ended', OperationalAlert::where('order_id', $order->id)->value('resolution'));
        $this->assertTrue($f->first_response_at->equalTo(now()));
        $this->assertNotNull($f->timed_out_at, 'the missed deadline stays on record');
    }

    public function test_after_an_outage_the_timeout_is_sent_without_a_stale_reminder(): void
    {
        $order = $this->approved();
        $this->travel(2)->hours();
        $this->sweep();
        $this->assertSame(['store.new_order', 'store.confirmation_deadline_exceeded'], $this->told($this->manager));
        $this->assertSame(['confirmation_timeout'], $this->alerts($order));
    }

    public function test_a_request_lost_between_commit_and_queue_is_sent_again(): void
    {
        $order = $this->approved();
        $this->manager->notifications()->delete();
        OrderFulfilment::query()->where('order_id', $order->id)->update(['request_notified_at' => null]);
        $this->travel(29)->seconds();
        $this->sweep();
        $this->assertSame([], $this->told($this->manager));
        $this->travel(2)->seconds();
        $this->sweep();
        $this->assertSame(['store.new_order'], $this->told($this->manager));
        $this->assertNotNull($this->f($order)->request_notified_at);
    }

    public function test_administrator_confirms_on_behalf_only_after_the_deadline(): void
    {
        $order = $this->approved();
        $operator = $this->employee(['orders.view', 'orders.accept', 'fulfilment.manage']);

        $e = $this->refused(fn () => $this->service()->confirmOnBehalf($order, $operator, 20, 'The store asked by phone'));
        $this->assertSame([403, 'deadline_not_reached'], [$e->getStatus(), $e->errorCode]);
        $e = $this->refused(fn () => $this->service()->confirmOnBehalf($order, $this->employee(['orders.accept']), 20));
        $this->assertSame([403, 'permission_denied'], [$e->getStatus(), $e->errorCode]);

        $this->travel(3)->minutes();
        // The deadline itself decides, not whether the scheduler already ran.
        $this->service()->confirmOnBehalf($order, $operator, 25);
        $f = $this->f($order);
        $this->assertSame([FulfilmentState::Preparing, OrderFulfilment::METHOD_AFTER_TIMEOUT, true, 'admin', (int) $operator->id],
            [$f->state, $f->confirmation_method, $f->admin_intervention, $f->confirmed_by_type, (int) $f->confirmed_by_id]);
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
        $this->assertContains('store.admin_confirmed', $this->told($this->manager));
        // The administrator who approved the order stays recorded as such.
        $this->assertSame($this->admin->id, $order->fresh()->accepted_by_admin_id);
        $this->assertSame(OrderFulfilment::METHOD_AFTER_TIMEOUT, AdminAuditLog::where('action', 'order.confirmed_on_behalf')->first()->properties['method']);

        // The store is told what happened instead of confirming twice, and continues the preparation.
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertStatus(409)->assertJsonPath('error_code', 'already_confirmed');
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
    }

    public function test_emergency_override_needs_its_own_permission_and_a_reason(): void
    {
        $order = $this->approved();
        $chief = $this->employee(['fulfilment.manage', 'fulfilment.override']);
        $e = $this->refused(fn () => $this->service()->confirmOnBehalf($order, $chief, 20, '  '));
        $this->assertSame([422, 'reason_required'], [$e->getStatus(), $e->errorCode]);
        $this->service()->confirmOnBehalf($order, $chief, 20, 'Store phone and app are down');
        $this->assertSame(OrderFulfilment::METHOD_OVERRIDE, $this->f($order)->confirmation_method);
        $this->assertSame('Store phone and app are down', AdminAuditLog::where('action', 'order.confirmed_on_behalf')->first()->properties['reason']);
    }

    public function test_overdue_preparation_is_marked_once_per_estimate(): void
    {
        $order = $this->preparing(20);
        $driver = $this->assign($order);
        $this->travel(21)->minutes();
        $this->sweep();
        $this->sweep();
        $this->assertSame(['preparation_overdue'], $this->alerts($order));
        $this->assertSame(1, collect($this->told($this->manager))->filter(fn ($t) => $t === 'store.preparation_overdue')->count());
        $this->assertSame(1, collect($this->told($driver))->filter(fn ($t) => $t === 'driver.order_preparation_overdue')->count());
        $this->assertSame(FulfilmentState::Preparing, $this->f($order)->state);
        $this->assertTrue($this->app()->getJson("/api/v1/store/orders/{$order->id}")->json('data.order.fulfilment.is_overdue'));
        $this->assertSame([1, 1], [$this->app()->getJson('/api/v1/store/dashboard')->json('data.counters.overdue'), $this->app()->getJson('/api/v1/store/orders?status=overdue')->json('data.pagination.total')]);

        $this->app()->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'remaining', 'minutes' => 5])->assertOk();
        $this->assertSame([], $this->alerts($order));
        $this->travel(6)->minutes();
        $this->sweep();
        $this->assertSame(2, collect($this->told($this->manager))->filter(fn ($t) => $t === 'store.preparation_overdue')->count());
    }

    public function test_missing_driver_alert_is_ten_minutes_before_ready_or_at_once_for_short_orders(): void
    {
        $order = $this->preparing(25);
        $this->travel(14)->minutes();
        $this->sweep();
        $this->assertSame([], $this->alerts($order));
        $this->travel(61)->seconds();
        $this->sweep();
        $this->assertSame(['driver_required'], $this->alerts($order));
        $driver = $this->assign($order);
        $this->assertSame([], $this->alerts($order));
        // The driver is taken off again: the alert returns at once, as a new one.
        $this->orders()->unassignDriver($order->fresh(), $this->admin, 'Vehicle problem');
        $this->assertSame(['driver_required'], $this->alerts($order));
        $this->assertSame(2, $order->operationalAlerts()->where('type', 'driver_required')->count());

        $short = $this->preparing(8);
        $this->assertSame(['driver_required'], $this->alerts($short), 'raised by the confirmation itself');
        $this->app()->postJson("/api/v1/store/orders/{$short->id}/ready")->assertOk();
        $this->assertSame(['ready_without_driver'], $this->alerts($short));
        $this->assign($short, $driver);
        $this->assertSame([], $this->alerts($short));
    }

    public function test_driver_delay_and_waiting_are_measured_from_real_events(): void
    {
        $order = $this->preparing(20);
        $driver = $this->assign($order);
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        // Due 10 minutes after the later of the expected time and the assignment.
        $this->travel(29)->minutes();
        $this->sweep();
        $this->assertSame(['ready_waiting'], $this->alerts($order));
        $this->travel(61)->seconds();
        $this->sweep();
        $this->assertSame(['driver_late', 'ready_waiting'], $this->alerts($order));

        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertOk();
        $arrived = $this->f($order)->store_arrived_at;
        $this->assertSame(['ready_waiting'], $this->alerts($order));
        $this->travel(11)->minutes();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertOk();
        $this->assertTrue($this->f($order)->store_arrived_at->equalTo($arrived), 'the first arrival counts');
        $this->sweep();
        $this->assertSame(['driver_waiting', 'ready_waiting'], $this->alerts($order));
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        $this->assertSame([], $this->alerts($order));
        $this->assertSame(0, OrderFulfilment::query()->whereNotNull('next_due_at')->count());
    }

    public function test_changed_settings_never_move_the_deadline_of_an_order_in_progress(): void
    {
        $order = $this->approved();
        $deadline = $this->f($order)->confirmation_deadline_at;
        $this->settings(['fulfilment.confirmation_deadline_minutes' => 10, 'fulfilment.confirmation_reminder_minutes' => 5]);
        $this->assertTrue($this->f($order)->confirmation_deadline_at->equalTo($deadline));
        $this->travel(3)->minutes();
        $this->sweep();
        $this->assertSame(['confirmation_timeout'], $this->alerts($order));
        $this->assertTrue($this->f($this->approved())->confirmation_deadline_at->equalTo(now()->addMinutes(10)));

        foreach ([
            ['fulfilment.confirmation_reminder_minutes' => 10],
            ['fulfilment.min_preparation_minutes' => 50],
            ['fulfilment.max_preparation_minutes' => 5],
        ] as $invalid) {
            $this->assertSame(422, $this->refused(fn () => $this->settings($invalid))->getStatus());
        }
    }

    public function test_switching_the_application_off_never_changes_an_open_order_silently(): void
    {
        $order = $this->approved();
        app(StoreAccountService::class)->configure($this->store->fresh(), false, [], null, $this->admin);
        $f = $this->f($order);
        $this->assertSame([OrderFulfilment::MODE_APP, FulfilmentState::AwaitingStore], [$f->processing_mode, $f->state]);
        $this->assertSame(['app_unavailable'], $this->alerts($order));
        $this->app()->getJson("/api/v1/store/orders/{$order->id}")->assertStatus(403)->assertJsonPath('error_code', 'store_app_disabled');
        // New orders are manual at once.
        $e = $this->refused(fn () => $this->approved());
        $this->assertSame('preparation_required', $e->errorCode);

        // Explicit takeover: allowed without the override permission, because the store cannot act.
        $operator = $this->employee(['fulfilment.manage']);
        $this->service()->takeOver($order, $operator, 'The application was switched off');
        $this->assertSame([], $this->alerts($order));
        $this->service()->confirmOnBehalf($order, $operator, 20);
        $f = $this->f($order);
        $this->assertSame([OrderFulfilment::MODE_APP, OrderFulfilment::METHOD_AFTER_TAKEOVER], [$f->processing_mode, $f->confirmation_method]);

        // With the application on again the store sees the order, read-only.
        app(StoreAccountService::class)->configure($this->store->fresh(), true, [], null, $this->admin);
        $this->app()->getJson("/api/v1/store/orders/{$order->id}")->assertOk()->assertJsonPath('data.order.fulfilment.managed_by', 'admin')->assertJsonPath('data.order.allowed_actions', []);
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertStatus(409)->assertJsonPath('error_code', 'taken_over');
        // Collected without a store readiness step: an administrator manages it.
        $driver = $this->assign($order);
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
    }

    public function test_takeover_while_the_store_can_act_is_an_override(): void
    {
        $order = $this->preparing();
        $e = $this->refused(fn () => $this->service()->takeOver($order, $this->employee(['fulfilment.manage']), 'I want to handle it'));
        $this->assertSame(403, $e->getStatus());
        $this->service()->takeOver($order, $this->employee(['fulfilment.manage', 'fulfilment.override']), 'The store does not answer');
        $this->assertContains('store.taken_over', $this->told($this->manager));
        $this->assertSame('taken_over', $this->refused(fn () => $this->service()->takeOver($order, $this->admin, 'Once more please'))->errorCode);
    }

    public function test_pickup_without_readiness_is_a_recorded_exception(): void
    {
        $order = $this->preparing();
        $driver = $this->assign($order);
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertStatus(409)->assertJsonPath('error_code', 'order_not_ready');
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertStatus(409);
        $this->assertSame(1, $order->operationalAlerts()->where('type', 'pickup_blocked')->count());
        $this->assertSame(OrderStatus::Assigned, $order->fresh()->status);

        $this->assertSame(403, $this->refused(fn () => $this->service()->authorizePickup($order, $this->employee(['fulfilment.manage']), 'The bag is ready'))->getStatus());
        $this->service()->authorizePickup($order, $this->admin, 'Confirmed by phone: the bag is ready');
        $this->assertSame([], $this->alerts($order));
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        $f = $this->f($order);
        $this->assertNull($f->ready_at, 'readiness is never invented');
        $this->assertNull($f->store_arrived_at, 'arrival is never invented');
        $this->assertTrue($f->collected_without_ready);
        $this->assertSame(1, AdminAuditLog::where('action', 'order.pickup_authorized')->count());
    }

    public function test_a_failing_order_does_not_block_the_others(): void
    {
        $bad = $this->approved();
        $good = $this->approved();
        $this->travel(4)->minutes();
        $monitor = new class(app(StoreAppAccess::class), $bad->id) extends FulfilmentMonitor
        {
            public function __construct(StoreAppAccess $access, private int $bad)
            {
                parent::__construct($access);
            }

            public function evaluate(OrderFulfilment $f, Order $order, ?Carbon $now = null): void
            {
                $order->id === $this->bad ? throw new RuntimeException('cannot be read') : parent::evaluate($f, $order, $now);
            }
        };
        $this->assertSame(['processed' => 1, 'failed' => 1], $monitor->sweep());
        $this->assertSame(['confirmation_timeout'], $this->alerts($good));
        $this->assertTrue($this->f($bad)->next_due_at->equalTo(now()->addMinute()), 'tried again a minute later');
        $this->travel(1)->minutes();
        $this->sweep();
        $this->assertSame(['confirmation_timeout'], $this->alerts($bad));
    }
}
