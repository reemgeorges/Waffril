<?php

namespace Tests\Feature\StoreApp;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\OrderPayment;
use App\Models\OrderStatusHistory;
use App\Services\Fulfilment\FulfilmentService;
use App\Support\Broadcasting\RecordingBroadcaster;
use Illuminate\Support\Str;

/** WAFFRLI (2026-12-26, phase 6) — the confirmed life of an order, application and manual stores. */
class StoreOrderFlowTest extends StoreAppTestCase
{
    public function test_complete_application_flow_from_checkout_to_delivery(): void
    {
        $order = $this->order($this->customer(), $this->branch, '12');
        // Before the administrators' review the store knows nothing about it.
        $this->app()->getJson("/api/v1/store/orders/{$order->id}")->assertStatus(404)->assertJsonPath('error_code', 'order_not_found');
        $this->app()->getJson('/api/v1/store/orders?status=all')->assertOk()->assertJsonPath('data.pagination.total', 0);

        $this->orders()->accept($order, $this->admin);
        $order->refresh();
        $f = $this->f($order);
        $this->assertSame(OrderStatus::Pending, $order->status, 'approval alone is not the final confirmation');
        $this->assertSame([FulfilmentState::AwaitingStore, OrderFulfilment::MODE_APP], [$f->state, $f->processing_mode]);
        $this->assertTrue($f->confirmation_deadline_at->equalTo(now()->addMinutes(3)));
        $this->assertTrue($f->reminder_at->equalTo(now()->addMinutes(2)));
        $this->assertNotNull($f->fresh()->request_notified_at);
        $this->assertSame(['store.new_order'], $this->told($this->manager));
        // The customer has heard nothing: no "accepted" notification, no status event.
        $this->assertSame([], $order->user->notifications()->get()->all());
        $this->assertSame([], RecordingBroadcaster::on("private-user.{$order->user_id}", 'order.status_changed'));
        // No driver can be assigned to an unconfirmed order.
        try {
            $this->orders()->assignDriver($order, $this->driver($this->city), $this->admin);
            $this->fail('assigned an unconfirmed order');
        } catch (BusinessRuleException) {
            $this->assertNull($order->fresh()->driver_id);
        }

        $this->travel(65)->seconds();
        $shown = $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk()->json('data.order');
        $this->assertSame('preparing', $shown['fulfilment']['state']);
        $this->assertSame(now()->addMinutes(20)->utc()->toIso8601String(), $shown['fulfilment']['expected_ready_at']);
        $order->refresh();
        $this->assertSame(OrderStatus::Accepted, $order->status);
        $this->assertSame($this->admin->id, $order->accepted_by_admin_id);
        $this->assertSame(1, OrderStatusHistory::where('order_id', $order->id)->where('to_status', 'accepted')->count());
        $this->assertSame('store', OrderStatusHistory::where('order_id', $order->id)->where('to_status', 'accepted')->value('actor_type'));
        $this->assertCount(1, $order->user->notifications()->get());
        $f = $this->f($order);
        $this->assertSame([OrderFulfilment::METHOD_STORE, false, 20], [$f->confirmation_method, $f->admin_intervention, $f->original_prep_minutes]);

        // The driver is assigned while the store prepares, and sees the preparation.
        $driver = $this->assign($order);
        $this->assertEqualsCanonicalizing(['store.new_order', 'store.driver_assigned'], $this->told($this->manager));
        $prep = $this->driverApi($driver)->getJson("/api/v1/driver/orders/{$order->id}")->assertOk()->json('data.order');
        $this->assertSame(['preparing', 'assigned', false, 'order_not_ready'], [$prep['preparation']['state'], $prep['preparation']['pickup_progress'], $prep['preparation']['can_pick_up'], $prep['preparation']['pickup_blocked_reason']]);
        $this->assertContains('arrived_at_store', $prep['allowed_actions']);

        $this->travel(15)->minutes();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertOk()->assertJsonPath('data.order.preparation.pickup_progress', 'arrived_at_store');
        $this->assertSame(OrderStatus::Assigned, $order->fresh()->status);
        $this->assertNull($order->fresh()->driver_arrived_at, 'arrival at the store is not arrival at the customer');
        $this->assertSame('arrived_at_store', $this->app()->getJson("/api/v1/store/orders/{$order->id}")->json('data.order.pickup.progress'));

        // Not ready yet: a stable conflict, and operations are told.
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertStatus(409)
            ->assertJsonPath('error_code', 'order_not_ready')->assertJsonPath('data.fulfilment.state', 'preparing');
        $this->assertSame(['pickup_blocked'], $this->alerts($order));

        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk()->assertJsonPath('data.order.fulfilment.state', 'ready');
        $this->assertSame([], $this->alerts($order), 'the problem ended with the readiness');
        $this->assertEqualsCanonicalizing(['driver.order_assigned', 'driver.order_ready_for_pickup'], $this->told($driver));
        $this->assertEqualsCanonicalizing(['order.accepted', 'order.assigned'], $order->user->notifications()->reorder()->orderBy('created_at')->pluck('type')->all(), 'the customer is not told about readiness');

        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk()->assertJsonPath('data.order.preparation.state', 'collected');
        $f = $this->f($order);
        $this->assertSame([FulfilmentState::Collected, false], [$f->state, $f->collected_without_ready]);
        $this->assertNull($f->next_due_at);
        $this->assertEqualsCanonicalizing(['store.new_order', 'store.driver_assigned', 'store.driver_arrived', 'store.collected'], $this->told($this->manager));

        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived")->assertOk();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/deliver", ['cash_collected' => '12'])->assertOk();
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
        $this->assertSame('12.0000', (string) OrderPayment::where('order_id', $order->id)->value('collected_amount'));

        $types = $this->app()->getJson("/api/v1/store/orders/{$order->id}/timeline")->assertOk()->json('data.timeline.*.type');
        $this->assertSame(['approved', 'confirmation_requested', 'confirmed', 'driver_assigned', 'driver_arrived_at_store', 'ready', 'collected'], $types);
    }

    public function test_manual_store_is_approved_and_confirmed_in_one_step(): void
    {
        $manual = $this->branch($this->store(), $this->city);
        $order = $this->order($this->customer(), $manual, '12');
        foreach ([null, 0, 181] as $minutes) {
            try {
                $this->orders()->accept($order, $this->admin, $minutes);
                $this->fail('accepted without a valid preparation time');
            } catch (BusinessRuleException $e) {
                $this->assertSame([422, $minutes === null ? 'preparation_required' : 'preparation_out_of_range'], [$e->getStatus(), $e->errorCode]);
            }
        }
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertFalse($order->fulfilment()->exists());

        $this->orders()->accept($order, $this->admin, 30);
        $f = $this->f($order);
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
        $this->assertSame([OrderFulfilment::MODE_MANUAL, 'store_disabled', OrderFulfilment::METHOD_MANUAL, false, 0, null], [$f->processing_mode, $f->mode_reason, $f->confirmation_method, $f->admin_intervention, $f->request_count, $f->confirmation_deadline_at]);
        $this->assertTrue($f->current_ready_at->equalTo(now()->addMinutes(30)));

        // A manual order is collected without a readiness step, and readiness is never invented.
        $driver = $this->assign($order);
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        $f = $this->f($order);
        $this->assertSame([FulfilmentState::Collected, null, true], [$f->state, $f->ready_at, $f->collected_without_ready]);

        // An administrator may mark it ready; that is recorded as the administrator's.
        $second = $this->approved($manual, '9', 10);
        app(FulfilmentService::class)->markReadyByAdmin($second, $this->admin);
        $this->assertSame(['admin', $this->admin->id], [$this->f($second)->ready_by_type, (int) $this->f($second)->ready_by_id]);
    }

    public function test_repeated_and_conflicting_actions_have_one_effect(): void
    {
        $order = $this->approved();
        try {
            $this->orders()->accept($order, $this->admin, 20);
            $this->fail('approved twice');
        } catch (BusinessRuleException $e) {
            $this->assertSame([409, 'already_approved'], [$e->getStatus(), $e->errorCode]);
        }

        $operation = (string) Str::uuid();
        $url = "/api/v1/store/orders/{$order->id}/confirm";
        $this->app()->postJson($url, ['preparation_minutes' => 20, 'operation_id' => $operation])->assertOk();
        $first = $this->f($order);
        $this->travel(2)->minutes();
        // The same request again (lost answer), and the same employee without the id.
        $this->app()->postJson($url, ['preparation_minutes' => 20, 'operation_id' => $operation])->assertOk();
        $this->app()->postJson($url, ['preparation_minutes' => 45])->assertOk();
        $f = $this->f($order);
        $this->assertTrue($f->current_ready_at->equalTo($first->current_ready_at));
        $this->assertSame($first->revision, $f->revision);

        // A colleague is too late: conflict with the current state.
        $colleague = $this->account($this->store, 'employee', [$this->branch]);
        $this->app($colleague)->postJson($url, ['preparation_minutes' => 5])->assertStatus(409)
            ->assertJsonPath('error_code', 'already_confirmed')->assertJsonPath('data.fulfilment.state', 'preparing');
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready", ['operation_id' => $operation])->assertStatus(409)->assertJsonPath('error_code', 'operation_id_reused');
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/reject", ['reason' => 'store_closed'])->assertStatus(409)->assertJsonPath('error_code', 'already_confirmed');

        $this->assertSame(1, OrderStatusHistory::where('order_id', $order->id)->where('to_status', 'accepted')->count());
        $this->assertSame(1, $order->fulfilment->events()->where('type', 'confirmed')->count());
        $this->assertCount(1, $order->user->notifications()->get());

        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $readyAt = $this->f($order)->ready_at;
        $this->travel(1)->minutes();
        $this->app($colleague)->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $this->assertTrue($this->f($order)->ready_at->equalTo($readyAt));
        $this->assertSame(1, $order->fulfilment->events()->where('type', 'ready')->count());
    }

    public function test_preparation_can_change_and_never_loses_its_history(): void
    {
        $order = $this->preparing(20);
        $started = now();
        $url = "/api/v1/store/orders/{$order->id}/preparation";
        $revision = $this->f($order)->revision;

        $this->travel(5)->minutes();
        $this->app()->postJson($url, ['mode' => 'add', 'minutes' => 5, 'revision' => $revision])->assertOk()
            ->assertJsonPath('data.order.fulfilment.expected_ready_at', $started->copy()->addMinutes(25)->utc()->toIso8601String());
        // A stale screen cannot overwrite the newer estimate.
        $this->app()->postJson($url, ['mode' => 'add', 'minutes' => 5, 'revision' => $revision])->assertStatus(409)->assertJsonPath('error_code', 'stale_revision')
            ->assertJsonPath('data.fulfilment.revision', $revision + 1);
        // "remaining" is counted from now and may shorten the time.
        $this->app()->postJson($url, ['mode' => 'remaining', 'minutes' => 10])->assertOk()
            ->assertJsonPath('data.order.fulfilment.expected_ready_at', $started->copy()->addMinutes(15)->utc()->toIso8601String());
        // The third change, and any large delay, need a reason.
        $this->app()->postJson($url, ['mode' => 'add', 'minutes' => 5])->assertStatus(422)->assertJsonPath('error_code', 'reason_required');
        $this->app()->postJson($url, ['mode' => 'add', 'minutes' => 5, 'reason' => 'Oven is busy'])->assertOk();
        $this->app()->postJson($url, ['mode' => 'remaining', 'minutes' => 400, 'reason' => 'Oven is busy'])->assertStatus(422)->assertJsonPath('error_code', 'preparation_out_of_range');

        $f = $this->f($order);
        $this->assertSame(3, $f->estimate_changes);
        $this->assertTrue($f->preparation_started_at->equalTo($started));
        $this->assertTrue($f->original_ready_at->equalTo($started->copy()->addMinutes(20)));
        $this->assertTrue($f->current_ready_at->equalTo($started->copy()->addMinutes(20)));
        $this->assertSame('Oven is busy', $f->events()->where('type', 'estimate_changed')->reorder()->latest('id')->value('reason'));

        // After the expected time has passed, "+5" means five minutes from now.
        $this->travel(20)->minutes();
        $this->app()->postJson($url, ['mode' => 'add', 'minutes' => 5, 'reason' => 'Oven is busy'])->assertOk()
            ->assertJsonPath('data.order.fulfilment.expected_ready_at', now()->addMinutes(5)->utc()->toIso8601String());

        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $this->app()->postJson($url, ['mode' => 'add', 'minutes' => 5, 'reason' => 'Oven is busy'])->assertStatus(409)->assertJsonPath('error_code', 'already_ready');
    }

    public function test_driver_hears_about_changes_only_while_assigned(): void
    {
        $order = $this->preparing(30);
        $first = $this->assign($order);
        $this->travel(1)->minutes();
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'add', 'minutes' => 5])->assertOk();
        $this->assertSame(['driver.order_assigned', 'driver.order_estimate_changed'], $this->told($first));

        $this->driverApi($first)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertOk();
        $second = $this->driver($this->city);
        $this->orders()->assignDriver($order->fresh(), $second, $this->admin);
        $f = $this->f($order);
        $this->assertNull($f->store_arrived_at, 'the new driver has not arrived');
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $this->assertNotContains('driver.order_ready_for_pickup', $this->told($first));
        $this->assertContains('driver.order_ready_for_pickup', $this->told($second));
        $live = array_column(array_column(RecordingBroadcaster::on("private-driver.{$first->id}", 'order.preparation_changed'), 'payload'), 'state');
        $this->assertNotContains('ready', $live);

        // The former driver can no longer act on the order.
        $this->driverApi($first)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertStatus(404);
        $this->assertContains('store.driver_reassigned', $this->told($this->manager));

        $this->orders()->unassignDriver($order->fresh(), $this->admin, 'Test reason');
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);
        $this->assertSame('ready', $this->f($order)->state->value, 'readiness survives a driver change');
        $this->assertSame(['ready_without_driver'], $this->alerts($order));
    }

    public function test_cancellation_stops_the_preparation_and_everything_scheduled(): void
    {
        $waiting = $this->approved();
        $this->orders()->cancelByCustomer($waiting->fresh(), null, 'cancel-1');
        $this->assertSame(FulfilmentState::Cancelled, $this->f($waiting)->state);
        $this->app()->postJson("/api/v1/store/orders/{$waiting->id}/confirm", ['preparation_minutes' => 20])->assertStatus(409)
            ->assertJsonPath('error_code', 'order_cancelled')->assertJsonPath('data.order_status', 'cancelled');

        $preparing = $this->preparing();
        $driver = $this->assign($preparing);
        $this->orders()->cancelByAdmin($preparing->fresh(), $this->admin, ['reason_code' => 'other']);
        $f = $this->f($preparing);
        $this->assertSame([FulfilmentState::Cancelled, null], [$f->state, $f->next_due_at]);
        $this->assertContains('store.cancelled', $this->told($this->manager));
        $this->assertContains('driver.order_cancelled', $this->told($driver));
        $this->travel(3)->hours();
        $this->assertSame(['processed' => 0, 'failed' => 0], $this->sweep());
        $this->assertSame([], $this->alerts($preparing));
        $this->app()->postJson("/api/v1/store/orders/{$preparing->id}/ready")->assertStatus(409)->assertJsonPath('error_code', 'order_cancelled');
    }

    public function test_orders_from_before_the_release_keep_working(): void
    {
        $driver = $this->driver($this->city);
        $order = $this->order($this->customer(), $this->branch, '12', ['status' => OrderStatus::Assigned, 'driver' => $driver]);
        $this->assertNull($order->fulfilment);
        $shown = $this->driverApi($driver)->getJson("/api/v1/driver/orders/{$order->id}")->assertOk()->json('data.order');
        $this->assertNull($shown['preparation']);
        $this->assertNotContains('arrived_at_store', $shown['allowed_actions']);
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertStatus(409)->assertJsonPath('error_code', 'not_tracked');
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        $this->assertSame(OrderStatus::PickedUp, Order::find($order->id)->status);
    }
}
