<?php

namespace Tests\Feature\Driver;

use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\User;
use App\Services\Driver\DriverDeliveryService;
use App\Services\Order\OrderStateMachine;
use Database\Seeders\Demo\DemoPeopleSeeder;
use Database\Seeders\WaffrliDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 2026-12-20 — «وصل السائق» (driver_arrived): Assigned → Picked Up →
 * Driver Arrived → Delivered. Only the assigned driver records it, once;
 * the customer is told once (stored + live + push), no money moves, and
 * older driver apps can still deliver straight from picked_up.
 */
class DriverArrivedTest extends TestCase
{
    use RefreshDatabase;

    protected const PASSWORD = 'test-only-password-1';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        $this->seed(WaffrliDemoSeeder::class);
    }

    protected function login(int $n): string
    {
        $driver = DemoPeopleSeeder::driver($n);
        $driver->forceFill(['password' => self::PASSWORD])->save();

        return $this->postJson('/api/v1/driver/login', ['phone' => $driver->phone, 'password' => self::PASSWORD])
            ->assertOk()->json('data.token');
    }

    protected function api(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    protected function order(string $number): Order
    {
        return Order::query()->where('order_number', $number)->firstOrFail();
    }

    protected function arrivedNotifications(Order $order): int
    {
        return DB::table('notifications')
            ->where('notifiable_type', (new User)->getMorphClass())
            ->where('notifiable_id', $order->user_id)
            ->where('data', 'like', '%order.driver_arrived%')
            ->count();
    }

    public function test_the_assigned_driver_records_arrival_once_and_the_customer_is_notified_once(): void
    {
        $order = $this->order('DEMO-0033');
        $token = $this->login(3);
        $before = [(string) $order->total, (string) $order->delivery_fee, DB::table('order_payments')->where('status', 'paid')->count(), DB::table('driver_cash_settlements')->count()];

        $this->api($token)->postJson("/api/v1/driver/orders/{$order->id}/arrived")
            ->assertOk()
            ->assertJsonPath('data.order.status', 'driver_arrived')
            ->assertJsonPath('data.order.allowed_actions', ['deliver', 'report_problem']);

        $order->refresh();
        $this->assertSame(OrderStatus::DriverArrived, $order->status);
        $this->assertNotNull($order->driver_arrived_at);
        $this->assertSame(1, $this->arrivedNotifications($order));

        // A retry (lost response, double tap) changes nothing and notifies nobody again.
        $stamp = $order->driver_arrived_at->toIso8601String();
        $this->api($token)->postJson("/api/v1/driver/orders/{$order->id}/arrived")->assertOk()
            ->assertJsonPath('data.order.status', 'driver_arrived');
        $this->assertSame($stamp, $order->fresh()->driver_arrived_at->toIso8601String());
        $this->assertSame(1, $this->arrivedNotifications($order));
        $this->assertSame(1, DB::table('order_status_histories')->where('order_id', $order->id)->where('to_status', 'driver_arrived')->count());

        // No financial operation on arrival.
        $order->refresh();
        $this->assertSame($before, [(string) $order->total, (string) $order->delivery_fee, DB::table('order_payments')->where('status', 'paid')->count(), DB::table('driver_cash_settlements')->count()]);
    }

    public function test_the_notification_texts_match_the_specification(): void
    {
        $order = $this->order('DEMO-0033');
        $this->api($this->login(3))->postJson("/api/v1/driver/orders/{$order->id}/arrived")->assertOk();

        $row = DB::table('notifications')->where('notifiable_id', $order->user_id)->where('data', 'like', '%order.driver_arrived%')->first();
        $data = json_decode((string) $row->data, true);
        $texts = json_encode($data, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('وصل السائق', $texts);
        $this->assertSame($order->id, $data['order_id']);

        app()->setLocale('ar');
        $this->assertSame('وصل السائق', __('notifications.customer.driver_arrived_title'));
        $this->assertSame('وصل السائق إلى موقعك، يرجى الاستعداد لاستلام طلبك.', __('notifications.customer.order.driver_arrived'));
        app()->setLocale('en');
        $this->assertSame('Driver Arrived', __('admin.order_status.driver_arrived'));
    }

    public function test_only_the_assigned_driver_can_record_arrival(): void
    {
        $order = $this->order('DEMO-0033');

        // Another driver's order is not visible to this driver.
        $this->api($this->login(4))->postJson("/api/v1/driver/orders/{$order->id}/arrived")->assertNotFound();
        $this->assertSame(OrderStatus::PickedUp, $order->fresh()->status);
        $this->assertSame(0, $this->arrivedNotifications($order));
    }

    public function test_arrival_before_pickup_is_refused(): void
    {
        $order = $this->order('DEMO-0031');
        $this->assertSame(OrderStatus::Assigned, $order->status);

        $this->api($this->login(1))->postJson("/api/v1/driver/orders/{$order->id}/arrived")->assertStatus(422);
        $this->assertSame(OrderStatus::Assigned, $order->fresh()->status);
    }

    public function test_delivery_works_after_arrival_and_still_directly_from_picked_up_for_older_apps(): void
    {
        $arrived = $this->order('DEMO-0033');
        $token = $this->login(3);
        $this->api($token)->postJson("/api/v1/driver/orders/{$arrived->id}/arrived")->assertOk();
        $due = (string) DriverDeliveryService::cashDue($arrived->fresh());
        $this->api($token)->postJson("/api/v1/driver/orders/{$arrived->id}/deliver", ['cash_collected' => $due])
            ->assertOk()->assertJsonPath('data.order.status', 'delivered');
        $this->assertSame(1, $this->arrivedNotifications($arrived));

        // An older driver app that never calls /arrived still delivers from picked_up.
        $picked = $this->order('DEMO-0034');
        $token4 = $this->login(4);
        $actions = $this->api($token4)->getJson("/api/v1/driver/orders/{$picked->id}")->assertOk()->json('data.order.allowed_actions');
        $this->assertContains('arrived', $actions);
        $this->assertContains('deliver', $actions);
        $due = (string) DriverDeliveryService::cashDue($picked);
        $this->api($token4)->postJson("/api/v1/driver/orders/{$picked->id}/deliver", ['cash_collected' => $due])
            ->assertOk()->assertJsonPath('data.order.status', 'delivered');
        $this->assertNull($picked->fresh()->driver_arrived_at);
    }

    public function test_the_customer_sees_the_status_and_time(): void
    {
        $order = $this->order('DEMO-0033');
        $this->api($this->login(3))->postJson("/api/v1/driver/orders/{$order->id}/arrived")->assertOk();

        $this->assertSame('driver_arrived', $order->fresh()->status->value);
        $this->assertContains('driver_arrived', OrderStatus::active());
        $this->assertTrue(OrderStatus::DriverArrived->isAfterPickup());
        $this->assertSame('وصل السائق', trans('api_labels.order_status.driver_arrived', [], 'ar'));
    }

    public function test_cancel_state_machine_guards_stay_intact(): void
    {
        $this->expectException(BusinessRuleException::class);
        $order = $this->order('DEMO-0031');
        app(OrderStateMachine::class)->transition($order, OrderStatus::DriverArrived, 'driver', $order->driver_id);
    }
}
