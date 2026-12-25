<?php

namespace Tests\Feature\StoreApp;

use App\Jobs\Push\SendPushMessage;
use App\Models\Branch;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\Order;
use App\Notifications\DriverOrderUpdate;
use App\Notifications\DriverPreparationUpdate;
use App\Services\Fulfilment\FulfilmentPresenter;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Fulfilment\OperationsBoard;
use App\Services\Order\OrderAdminService;
use App\Services\Push\FakePushTransport;
use App\Services\Push\FcmHttpV1Transport;
use App\Support\Broadcasting\RecordingBroadcaster;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * WAFFRLI (driver phase 7) — a store without the application never reports
 * readiness, so its orders are never late; a store with it keeps the
 * countdown and the delay. Also: pickup authorized by an administrator, and
 * one replaceable phone notification per order.
 */
class StoreWithoutAppTest extends StoreAppTestCase
{
    private Branch $manual;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manual = $this->branch($this->store(), $this->city);
    }

    private function preparation(Driver $driver, Order $order): array
    {
        $shown = $this->driverApi($driver)->getJson("/api/v1/driver/orders/{$order->id}")->assertOk()->json('data.order.preparation');
        // The active list and the trip say the same as the details.
        foreach (['orders/active' => 'data.orders', 'trip' => 'data.trip.orders'] as $url => $path) {
            $row = collect($this->driverApi($driver)->getJson('/api/v1/driver/'.$url)->assertOk()->json($path))->first(fn ($o) => ($o['order_id'] ?? $o['id']) === $order->id);
            $this->assertSame($shown, $row['preparation'], $url);
            $this->assertNotEmpty($row['store']['name']);
        }

        return $shown;
    }

    private function overdueNews(Driver $driver): int
    {
        return collect($this->told($driver))->filter(fn ($type) => $type === 'driver.order_preparation_overdue')->count();
    }

    public function test_an_order_of_a_store_without_the_application_is_never_late(): void
    {
        $order = $this->approved($this->manual, minutes: 10);
        $driver = $this->assign($order);
        $shown = $this->preparation($driver, $order);
        $this->assertSame([false, null, now()->addMinutes(10)->utc()->toIso8601String(), false, true, null],
            [$shown['readiness_tracked'], $shown['expected_ready_at'], $shown['estimated_ready_at'], $shown['is_overdue'], $shown['can_pick_up'], $shown['pickup_blocked_reason']]);

        RecordingBroadcaster::reset();
        $this->travel(11)->minutes();
        $this->sweep();
        $this->artisan('waffrli:fulfilment-sweep')->assertSuccessful();

        $this->assertNotContains('preparation_overdue', $this->alerts($order));
        $this->assertSame(0, $this->overdueNews($driver));
        $this->assertSame([], collect(RecordingBroadcaster::on("private-driver.{$driver->id}", 'order.preparation_changed'))->all());
        $this->assertNull($this->f($order)->overdue_notified_at);
        $this->assertFalse($this->f($order)->events()->where('type', 'preparation_overdue')->exists());
        $this->assertSame(0, app(OperationsBoard::class)->counts()['overdue']);
        $shown = $this->preparation($driver, $order);
        $this->assertSame([false, true, 'preparing'], [$shown['is_overdue'], $shown['can_pick_up'], $shown['state']]);

        // Collected without anybody marking it ready.
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
    }

    public function test_the_administrators_preparation_workflow_of_such_a_store_is_unchanged(): void
    {
        $order = $this->approved($this->manual, minutes: 10);
        $driver = $this->assign($order);
        $service = app(FulfilmentService::class);
        $service->changeEstimateByAdmin($order, $this->admin, 'remaining', 30, 'The kitchen called');
        $this->assertSame(now()->addMinutes(30)->utc()->toIso8601String(), $this->preparation($driver, $order)['estimated_ready_at']);
        $this->assertContains('driver.order_estimate_changed', $this->told($driver));
        $service->markReadyByAdmin($order->fresh(), $this->admin);
        $this->assertSame('ready', $this->preparation($driver, $order)['state']);
        $this->assertContains('driver.order_ready_for_pickup', $this->told($driver));
    }

    public function test_a_trip_with_both_kinds_of_stores_reports_only_the_real_delay(): void
    {
        $this->settings(['fulfilment.pickup_requires_ready' => true]);
        $app = $this->preparing(10);
        $manual = $this->approved($this->manual, minutes: 10);
        $driver = $this->assign($app);
        $this->assign($manual, $driver);
        $this->travel(11)->minutes();
        $this->sweep();
        $this->sweep();

        $this->assertSame(1, $this->overdueNews($driver));
        $this->assertSame([$app->id], $driver->notifications()->where('type', 'driver.order_preparation_overdue')->get()->pluck('data.order_id')->all());
        $this->assertContains('preparation_overdue', $this->alerts($app));
        $this->assertSame(1, app(OperationsBoard::class)->counts()['overdue']);
        $late = $this->preparation($driver, $app);
        $this->assertSame([true, true, false, 'order_not_ready'], [$late['readiness_tracked'], $late['is_overdue'], $late['can_pick_up'], $late['pickup_blocked_reason']]);
        $this->assertSame($late['expected_ready_at'], $late['estimated_ready_at']);
        $free = $this->preparation($driver, $manual);
        $this->assertSame([false, false, true], [$free['readiness_tracked'], $free['is_overdue'], $free['can_pick_up']]);

        // The first driver's trip no longer shows an order that went to somebody else.
        $this->orders()->assignDriver($app->fresh(), $second = $this->driver($this->city), $this->admin);
        $row = collect($this->driverApi($driver)->getJson('/api/v1/driver/trip')->json('data.trip.orders'))->firstWhere('order_id', $app->id);
        $this->assertSame(['reassigned', null], [$row['outcome'], $row['preparation']]);
        $this->assertTrue($this->preparation($second, $app)['is_overdue']);
    }

    public function test_offers_carry_a_countdown_only_for_a_store_with_the_application(): void
    {
        foreach ([[$this->preparing(20), true], [$this->approved($this->manual, minutes: 20), false]] as [$order, $tracked]) {
            $shown = FulfilmentPresenter::offerSummary($order);
            $this->assertSame([$tracked, $tracked, true], [$shown['readiness_tracked'], $shown['expected_ready_at'] !== null, $shown['estimated_ready_at'] !== null]);
        }
    }

    public function test_an_order_taken_over_by_an_administrator_has_no_delay_for_the_driver(): void
    {
        $order = $this->preparing(10);
        $driver = $this->assign($order);
        app(FulfilmentService::class)->takeOver($order, $this->admin, 'The tablet is broken');
        $this->travel(11)->minutes();
        $this->sweep();
        $this->assertSame(0, $this->overdueNews($driver));
        $this->assertContains('preparation_overdue', $this->alerts($order), 'the administrator who took it over still sees it');
        $this->assertSame([false, false, true], array_values(array_intersect_key($this->preparation($driver, $order), ['readiness_tracked' => 1, 'is_overdue' => 1, 'can_pick_up' => 1])));
    }

    public function test_the_authorization_belongs_to_the_order_and_never_says_who_gave_it(): void
    {
        $this->settings(['fulfilment.pickup_requires_ready' => true]);
        $order = $this->preparing(10);
        $driver = $this->assign($order);
        $before = $this->preparation($driver, $order);
        $this->assertSame([false, null, false], [$before['pickup_authorized_by_admin'], $before['pickup_authorized_at'], $before['can_pick_up']]);

        app(FulfilmentService::class)->authorizePickup($order, $this->admin, 'Counter confirmed by phone');
        $at = now()->utc()->toIso8601String();
        $live = collect(RecordingBroadcaster::on("private-driver.{$driver->id}", 'order.preparation_changed'))->last();
        $this->assertSame($at, $live['payload']['pickup_authorized_at']);
        $this->travel(11)->minutes();
        $this->sweep();
        $this->assertSame(0, $this->overdueNews($driver), 'the driver may collect: no delay news');

        // Another sign-in, then another driver: the same answer.
        $second = $this->driver($this->city);
        foreach ([$driver, $second] as $who) {
            if ($who === $second) {
                $this->orders()->assignDriver($order->fresh(), $second, $this->admin);
            }
            $shown = $this->preparation($who, $order);
            $this->assertSame([true, $at, true, 'preparing'], [$shown['pickup_authorized_by_admin'], $shown['pickup_authorized_at'], $shown['can_pick_up'], $shown['state']]);
            $this->assertStringNotContainsString($this->admin->name, json_encode($shown));
        }
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $this->assertTrue($this->preparation($second, $order)['pickup_authorized_by_admin'], 'given before readiness');
    }

    public function test_later_news_of_an_order_replaces_the_earlier_notification(): void
    {
        $order = $this->preparing(10);
        $driver = $this->assign($order);
        $f = $this->f($order);
        $push = fn (string $kind) => (new DriverPreparationUpdate($kind, $order->fresh(), $f, $driver->id))->toPush($driver);
        foreach (['estimate_changed' => 'driver_order_updates', 'preparation_overdue' => 'driver_order_updates', 'ready' => null, 'pickup_authorized' => null] as $kind => $channel) {
            $this->assertSame(['order-'.$order->id, $channel], [$push($kind)['tag'], $push($kind)['channel'] ?? null], $kind);
        }
        foreach (DriverOrderUpdate::EVENTS as $event) {
            $notification = new DriverOrderUpdate($event, $order);
            $notification->id = 'x';
            $this->assertSame('order-'.$order->id, $notification->toPush($driver)['tag']);
        }

        Http::preventStrayRequests();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'x'])]);
        $transport = new class extends FcmHttpV1Transport
        {
            protected function credentials(): array
            {
                return ['project_id' => 'demo-project'];
            }

            protected function accessToken(array $credentials): string
            {
                return 'test-access-token';
            }
        };
        $transport->send('quiet', $push('preparation_overdue'));
        $transport->send('loud', $push('ready'));
        $sent = Http::recorded()->map(fn (array $pair) => $pair[0]['message'])->keyBy('token');
        $this->assertSame(['tag' => 'order-'.$order->id, 'channel_id' => 'driver_order_updates'], $sent['quiet']['android']['notification']);
        $this->assertSame(['tag' => 'order-'.$order->id], $sent['loud']['android']['notification']);
        $this->assertSame('order-'.$order->id, $sent['loud']['apns']['headers']['apns-collapse-id']);
    }

    public function test_obsolete_order_news_waiting_in_the_queue_is_dropped(): void
    {
        config(['waffrli.push.enabled' => true, 'waffrli.push.transport' => 'fake', 'waffrli.push.skip_when_online' => false]);
        $driver = $this->driver($this->city);
        $token = 'driver-phone-token-'.str_repeat('a', 40);
        (new DeviceToken)->forceFill(['tokenable_type' => $driver->getMorphClass(), 'tokenable_id' => $driver->id, 'token' => $token, 'platform' => 'android', 'device_id' => 'phone', 'is_active' => true, 'last_seen_at' => now()])->save();
        $endings = [
            'pickup' => fn (Order $o) => app(OrderAdminService::class)->markPickedUp($o, $driver),
            'cancellation' => fn (Order $o) => app(OrderAdminService::class)->cancelByAdmin($o, $this->admin, ['reason_code' => 'other']),
            'reassignment' => fn (Order $o) => $this->orders()->assignDriver($o, $this->driver($this->city), $this->admin),
        ];
        foreach ($endings as $name => $end) {
            Queue::fake([SendPushMessage::class]);
            FakePushTransport::$sent = [];
            $order = $this->preparing(10);
            $this->assign($order, $driver);
            app(FulfilmentService::class)->authorizePickup($order, $this->admin, 'Confirmed by phone');
            $jobs = collect(Queue::pushed(SendPushMessage::class));
            $this->assertCount(2, $jobs, 'assignment and authorization');
            $end($order->fresh());
            foreach ($jobs as $job) {
                $this->assertSame('skipped_stale', $this->app->call([$job, 'handle']), $name.': '.$job->message['data']['event']);
            }
            $this->assertSame([], FakePushTransport::to($token));
            if ($name !== 'pickup') {
                $last = collect(Queue::pushed(SendPushMessage::class))->last();
                $this->assertSame('sent', $this->app->call([$last, 'handle']), 'the replacement is delivered');
                $this->assertSame('order-'.$order->id, FakePushTransport::to($token)[0]['message']['tag']);
            }
        }
    }

    public function test_support_contacts_are_public_and_localized(): void
    {
        $this->settings(['support.email' => 'help@example.test', 'support.phones' => [
            ['phone' => '+963911111111', 'label' => ['ar' => 'دعم السائقين', 'en' => 'Driver support'], 'whatsapp' => true, 'active' => true],
            ['phone' => '+963922222222', 'label' => ['ar' => 'المكتب', 'en' => 'Office'], 'whatsapp' => false, 'active' => true],
            ['phone' => '+963933333333', 'label' => ['ar' => 'قديم', 'en' => 'Old'], 'whatsapp' => false, 'active' => false],
        ]]);
        foreach (['ar' => ['دعم السائقين', 'المكتب'], 'en' => ['Driver support', 'Office']] as $locale => $labels) {
            $data = $this->flushHeaders()->withHeaders(['Accept-Language' => $locale])->getJson('/api/v1/driver/support')->assertOk()->json('data');
            $this->assertSame($labels, array_column($data['support_phones'], 'label'));
            $this->assertSame(['+963911111111', '+963911111111', 'help@example.test'], [$data['support_phone'], $data['support_whatsapp'], $data['support_email']]);
            $this->assertSame('https://wa.me/963911111111', $data['support_phones'][0]['whatsapp_url']);
            $this->assertSame(['support_phone', 'support_whatsapp', 'support_email', 'support_phones'], array_keys($data));
            $this->assertSame($data, $this->getJson('/api/v1/store/support')->json('data'));
        }
        // A disabled driver, still holding a token, reaches it too.
        $driver = $this->driver($this->city);
        $token = $driver->createToken('t', ['driver', '*'])->plainTextToken;
        $driver->forceFill(['is_active' => false])->save();
        $this->api($token)->getJson('/api/v1/driver/support')->assertOk();
    }
}
