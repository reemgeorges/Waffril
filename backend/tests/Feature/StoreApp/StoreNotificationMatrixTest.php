<?php

namespace Tests\Feature\StoreApp;

use App\Jobs\Push\SendPushMessage;
use App\Models\Admin;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\OperationalAlert;
use App\Models\Order;
use App\Models\StoreAccount;
use App\Models\User;
use App\Services\Push\FakePushTransport;
use App\Services\StoreApp\StoreAccountService;
use App\Support\Broadcasting\RecordingBroadcaster;
use Illuminate\Support\Facades\Queue;

/**
 * WAFFRLI (2026-12-26, phase 6) — who is told what: the store, the
 * administrators, the assigned driver and the customer, once each, through
 * stored notifications, private channels and (fake) push.
 */
class StoreNotificationMatrixTest extends StoreAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['waffrli.push.enabled' => true, 'waffrli.push.driver' => 'fake']);
    }

    private function device(StoreAccount|Driver|User $owner, string $name): string
    {
        $token = 'fcm-'.$name.'-'.str_repeat('x', 30);
        (new DeviceToken)->forceFill(['tokenable_type' => $owner->getMorphClass(), 'tokenable_id' => $owner->id, 'token' => $token, 'platform' => 'android', 'device_id' => $name, 'is_active' => true, 'last_seen_at' => now()])->save();

        return $token;
    }

    /** @return list<string> alert types in the administrator's bell */
    private function bell(?Admin $admin = null): array
    {
        return ($admin ?? $this->admin)->notifications()->get()->map(fn ($n) => $n->data['viewData']['waffrli_alert'] ?? null)->filter()->sort()->values()->all();
    }

    /** @return list<string> events pushed to the device */
    private function pushed(string $token): array
    {
        return array_map(fn (array $m) => (string) ($m['data']['event'] ?? $m['message']['data']['event'] ?? ''), FakePushTransport::to($token));
    }

    private function customerSaw(Order $order): array
    {
        return $order->user->notifications()->reorder()->orderBy('created_at')->get()->pluck('type')->all();
    }

    public function test_the_whole_matrix_of_one_order(): void
    {
        $tablet = $this->device($this->manager, 'tablet');
        $phone = $this->device($this->manager, 'phone');
        $placed = $this->order($this->customer(), $this->branch, '12');
        $order = $this->orders()->accept($placed, $this->admin)->fresh();
        $customerPhone = $this->device($order->user, 'customer');

        $this->assertSame(['store.new_order'], $this->told($this->manager));
        $this->assertSame(['store.new_order'], $this->pushed($tablet));
        $this->assertSame(['store.new_order'], $this->pushed($phone), 'every device of the account');
        $message = FakePushTransport::to($tablet)[0];
        $payload = json_encode($message, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString((string) $order->id, $payload);
        foreach ([$order->user->phone, $order->user->name, 'grand_total'] as $private) {
            $this->assertStringNotContainsString((string) $private, $payload);
        }

        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk();
        $driver = $this->driver($this->city);
        $driverPhone = $this->device($driver, 'driver');
        $this->assign($order, $driver);
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'add', 'minutes' => 5])->assertOk();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertOk();
        $this->travel(26)->minutes();
        $this->sweep();
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();

        $this->assertSame(['store.collected', 'store.driver_arrived', 'store.driver_assigned', 'store.new_order', 'store.preparation_overdue'], collect($this->told($this->manager))->sort()->values()->all());
        $driverTold = $this->told($driver);
        foreach (['driver.order_estimate_changed', 'driver.order_preparation_overdue', 'driver.order_ready_for_pickup'] as $event) {
            $this->assertSame(1, count(array_keys($driverTold, $event)), $event);
            $this->assertContains($event, $this->pushed($driverPhone));
        }
        foreach (['fulfilment.estimate_changed', 'fulfilment.preparation_overdue', 'fulfilment.driver_waiting', 'fulfilment.order_ready'] as $alert) {
            $this->assertSame(1, count(array_keys($this->bell(), $alert)), $alert);
        }

        // The customer hears of the public lifecycle only.
        foreach (array_merge($this->customerSaw($order), $this->pushed($customerPhone)) as $event) {
            $this->assertDoesNotMatchRegularExpression('/store|prepar|ready|estimate|fulfil|overdue|deadline/', $event);
        }
        $live = array_column(array_merge(RecordingBroadcaster::on("private-user.{$order->user_id}"), RecordingBroadcaster::on("private-order.{$order->id}")), 'payload');
        $this->assertNotEmpty($live);
        $this->assertDoesNotMatchRegularExpression('/fulfil(?!lment_method":"delivery")|awaiting_store|expected_ready|store_arrived|preparation_state|latitude|last_lat/', json_encode($live));
    }

    public function test_the_audience_is_each_authorized_account_and_the_driver_of_the_moment(): void
    {
        $second = $this->branch($this->store, $this->city);
        $this->enableApp($second);
        $here = $this->account($this->store, 'employee', [$this->branch]);
        $elsewhere = $this->account($this->store, 'employee', [$second]);
        $suspended = $this->account($this->store, 'manager', [], ['suspended_at' => now()]);
        $stranger = $this->account($this->store());

        $order = $this->preparing();
        $this->assertSame(['store.new_order'], $this->told($here));
        foreach ([$elsewhere, $suspended, $stranger] as $account) {
            $this->assertSame([], $this->told($account));
            $this->assertSame([], $this->live($account));
        }
        $events = array_filter(RecordingBroadcaster::$sent, fn ($m) => $m['event'] === 'store.order_changed');
        $channels = collect($events)->flatMap(fn ($m) => $m['channels'])->map(fn ($c) => (string) $c)->unique()->sort()->values()->all();
        $this->assertSame(["private-store-account.{$this->manager->id}", "private-store-account.{$here->id}"], $channels, 'only per-account private channels');

        // Two drivers: the one who was taken off hears nothing more about the order.
        $first = $this->assign($order);
        $next = $this->driver($this->city);
        $this->orders()->unassignDriver($order->fresh(), $this->admin, 'Vehicle problem');
        $this->assign($order, $next);
        $before = $this->told($first);
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $this->assertSame($before, $this->told($first));
        $this->assertContains('driver.order_ready_for_pickup', $this->told($next));
    }

    public function test_reading_a_notification_never_resolves_the_problem(): void
    {
        $order = $this->approved();
        $this->travel(4)->minutes();
        $this->sweep();
        $this->assertSame(['confirmation_timeout'], $this->alerts($order));

        $list = $this->app()->getJson('/api/v1/store/notifications?unread=1')->assertOk()->json('data');
        $this->assertSame(2, $list['unread_count']);
        $first = $list['notifications'][0];
        $this->assertSame($order->id, $first['order_id']);
        $this->assertNotEmpty($first['event_id']);
        $this->app($this->account($this->store))->postJson("/api/v1/store/notifications/{$first['id']}/read")->assertStatus(404);
        $this->app()->postJson("/api/v1/store/notifications/{$first['id']}/read")->assertOk();
        $this->app()->postJson('/api/v1/store/notifications/read')->assertOk()->assertJsonPath('data.marked', 1);
        $this->admin->unreadNotifications()->update(['read_at' => now()]);
        $this->sweep();
        $this->assertSame(['confirmation_timeout'], $this->alerts($order), 'still open: nobody handled the order');
        OperationalAlert::query()->update(['acknowledged_at' => now()]);
        $this->sweep();
        $this->assertSame(['confirmation_timeout'], $this->alerts($order));
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk();
        $this->assertSame([], $this->alerts($order));
    }

    public function test_a_late_or_repeated_push_is_not_sent(): void
    {
        $token = $this->device($this->manager, 'tablet');
        Queue::fake([SendPushMessage::class]);
        $order = $this->approved();
        $this->travel(2)->minutes();
        $this->sweep();
        $jobs = Queue::pushed(SendPushMessage::class)->all();
        $this->assertCount(2, $jobs, 'request and reminder');
        $run = fn (SendPushMessage $job) => $this->app->call([$job, 'handle']);

        // Two workers, one delivery.
        $run($jobs[0]);
        $run($jobs[0]);
        $this->assertCount(1, FakePushTransport::to($token));

        // Confirmed while the reminder waited in the queue: it is dropped, not delivered late.
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk();
        $run($jobs[1]);
        $this->assertCount(1, FakePushTransport::to($token));

        // A request that waited half an hour helps nobody.
        $other = $this->approved();
        $late = collect(Queue::pushed(SendPushMessage::class)->all())->last();
        $this->travel(31)->minutes();
        $run($late);
        $this->assertCount(1, FakePushTransport::to($token));
        $this->assertSame('awaiting_store', $this->f($other)->state->value);

        // Signed out meanwhile: the token is inactive and nothing is sent.
        $third = $this->approved();
        $job = collect(Queue::pushed(SendPushMessage::class)->all())->last();
        DeviceToken::query()->update(['is_active' => false]);
        $run($job);
        $this->assertCount(1, FakePushTransport::to($token));
        $this->assertSame('awaiting_store', $this->f($third)->state->value);
    }

    public function test_muting_stops_the_push_of_optional_news_only(): void
    {
        $token = $this->device($this->manager, 'tablet');
        $this->app()->patchJson('/api/v1/store/profile', ['muted_notifications' => ['driver_assigned', 'collected']])->assertOk();
        $order = $this->preparing();
        $driver = $this->assign($order);
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertOk();
        $this->assertSame(['store.new_order', 'store.driver_arrived'], $this->pushed($token));
        $this->assertSame(['channel' => 'store_orders_urgent', 'sound' => 'store_new_order'], FakePushTransport::$sent[0]['message']['alert'], 'a new order is heard');
        $this->assertContains('store.driver_assigned', $this->told($this->manager), 'still in the list');
    }

    public function test_a_store_channel_belongs_to_one_account(): void
    {
        $other = $this->account($this->store);
        $auth = fn (StoreAccount $who, string $channel) => $this->app($who)->postJson('/api/v1/store/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => $channel]);
        $auth($this->manager, "private-store-account.{$this->manager->id}")->assertOk()->assertJsonStructure(['auth']);
        $order = $this->preparing();
        $driver = $this->assign($order);
        foreach (["private-store-account.{$other->id}", "private-order.{$order->id}", "private-driver.{$driver->id}", "private-user.{$order->user_id}", 'private-admin.orders', 'private-admin.drivers-map'] as $channel) {
            $this->assertContains($auth($this->manager, $channel)->status(), [401, 403], $channel);
        }
        $this->manager->fresh()->forceFill(['suspended_at' => now()])->save();
        $auth($this->manager->fresh(), "private-store-account.{$this->manager->id}")->assertStatus(403);
    }

    public function test_alerts_go_to_administrators_who_can_act(): void
    {
        $viewer = Admin::factory()->create(['is_active' => true]);
        $viewer->givePermissionTo(['orders.view']);
        $dispatcher = Admin::factory()->create(['is_active' => true]);
        $dispatcher->givePermissionTo(['orders.view', 'orders.assign']);
        $order = $this->approved();
        $this->travel(4)->minutes();
        $this->sweep();
        $this->assertContains('fulfilment.confirmation_timeout', $this->bell());
        $this->assertNotContains('fulfilment.confirmation_timeout', $this->bell($viewer));

        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 5])->assertOk();
        $this->assertContains('fulfilment.driver_required', $this->bell($dispatcher));
        $this->assertNotContains('fulfilment.driver_required', $this->bell($viewer));

        // The last usable account is suspended while its order waits: an alert, not a silent dead end.
        $open = $this->approved();
        app(StoreAccountService::class)->suspend($this->manager->fresh(), 'Left the company', $this->admin);
        $this->assertContains('app_unavailable', $this->alerts($open));
        $this->assertContains('fulfilment.app_unavailable', $this->bell());
    }

    public function test_the_store_hears_when_its_driver_is_removed(): void
    {
        $order = $this->preparing();
        $this->assign($order);
        $this->orders()->unassignDriver($order->fresh(), $this->admin, 'Vehicle problem');
        $this->assertContains('store.driver_unassigned', $this->told($this->manager));
    }
}
