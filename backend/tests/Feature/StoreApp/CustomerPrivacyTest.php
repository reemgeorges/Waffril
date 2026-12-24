<?php

namespace Tests\Feature\StoreApp;

use App\Models\Order;
use App\Services\Fulfilment\FulfilmentService;
use App\Support\Broadcasting\RecordingBroadcaster;

/**
 * WAFFRLI (2026-12-26, phase 6) — the customer application and the website
 * see the public order as before: the same fields, the same states, and
 * nothing about the store's answer, its deadlines, problems or employees.
 */
class CustomerPrivacyTest extends StoreAppTestCase
{
    /** Everything the customer can read about an order, as one text. */
    private function customerView(Order $order): array
    {
        $token = $order->user->createToken('customer', ['customer', '*'])->plainTextToken;
        $show = $this->api($token)->getJson("/api/v1/customer/orders/{$order->id}")->assertOk()->json('data.order');
        $list = collect($this->api($token)->getJson('/api/v1/customer/orders')->assertOk()->json('data.orders'))->firstWhere('id', $order->id);
        $news = $this->api($token)->getJson('/api/v1/customer/notifications')->assertOk()->json('data.notifications');

        return compact('show', 'list', 'news');
    }

    private function assertNothingInternal(array $view, string $moment): void
    {
        $text = json_encode($view, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['fulfilment', 'preparation', 'awaiting_store', 'ready_at', 'deadline', 'store_account', 'confirmed_by', 'arrived_at_store', 'taken_over', 'Secret note', 'Too busy tonight',
            'last_lat', 'last_lng', '33.5123', $this->manager->username, $this->manager->name, 'fulfilment.confirmation_timeout'] as $internal) {
            $this->assertStringNotContainsString($internal, $text, "{$internal} at: {$moment}");
        }
    }

    public function test_the_customer_sees_the_public_order_and_nothing_of_the_stores_work(): void
    {
        $order = $this->order($this->customer(), $this->branch, '12');
        $keys = array_keys($this->customerView($order)['show']);
        $public = function (string $status, string $moment) use ($order, $keys): void {
            $view = $this->customerView($order->fresh());
            $this->assertSame($status, $view['show']['status'], $moment);
            $this->assertSame($keys, array_keys($view['show']), $moment);
            $this->assertNothingInternal($view, $moment);
        };

        $this->orders()->accept($order, $this->admin);
        $public('pending', 'approved, waiting for the store');
        $this->travel(6)->minutes();
        $this->sweep();
        $public('pending', 'the store did not answer');
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk();
        $public('accepted', 'confirmed');
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'add', 'minutes' => 10, 'reason' => 'kitchen_busy', 'note' => 'Too busy tonight'])->assertOk();
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/issue", ['reason' => 'other', 'note' => 'Secret note'])->assertOk();
        $public('accepted', 'more time and a problem');
        $driver = $this->assign($order);
        $driver->forceFill(['last_lat' => 33.5123, 'last_lng' => 36.3, 'last_location_at' => now()])->save();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertOk();
        $this->travel(40)->minutes();
        $this->sweep();
        $public('assigned', 'late, driver waiting');
        app(FulfilmentService::class)->resolveIssue($order->fresh(), $this->admin, 'Secret note');
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $public('assigned', 'ready');

        // Live: one public event per public status, never one for the preparation.
        $sent = array_column(RecordingBroadcaster::on("private-order.{$order->id}", 'order.status_changed'), 'payload');
        $this->assertSame(['accepted', 'assigned'], array_column($sent, 'status'));
        $this->assertNothingInternal($sent, 'live events');
        $this->assertSame([], RecordingBroadcaster::on("private-order.{$order->id}", 'store.order_changed'));
    }
}
