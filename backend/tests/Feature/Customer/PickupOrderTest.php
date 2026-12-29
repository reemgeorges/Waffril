<?php

namespace Tests\Feature\Customer;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\BranchOpeningHour;
use App\Models\City;
use App\Models\DeliveryOffer;
use App\Models\Driver;
use App\Models\DriverTrip;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\OrderPickup;
use App\Models\StoreSettlementEntry;
use App\Services\Delivery\DeliveryOfferService;
use App\Services\Driver\DriverRecommendationService;
use App\Services\Fulfilment\FulfilmentMonitor;
use App\Services\Fulfilment\FulfilmentService;
use App\Services\Fulfilment\OperationsBoard;
use App\Services\Order\OrderAdminService;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Broadcasting\RecordingBroadcaster;
use Illuminate\Support\Str;

/** WAFFRLI (2027-01-02) — a customer orders and collects from the restaurant; no driver anywhere. */
class PickupOrderTest extends PickupTestCase
{
    public function test_branches_offer_pickup_only_after_activation_and_delivery_checkout_is_unchanged(): void
    {
        $this->branch->forceFill(['pickup_enabled' => false])->save();
        $cart = $this->cart();
        $this->assertSame(['methods' => ['delivery'], 'pickup' => null], $cart['fulfillment']);
        $this->checkout($cart['id'], ['fulfillment_method' => 'pickup'])->assertStatus(422)->assertJsonPath('error_code', 'pickup_not_offered');
        $this->checkout($cart['id'], ['fulfillment_method' => 'drone'])->assertStatus(422);

        // An older app sends no method: the same delivery as before.
        $order = $this->checkout($cart['id'])->assertOk()->json('data.order');
        $this->assertSame(['delivery', null], [$order['fulfillment_method'], $order['pickup']]);
        $this->assertNotSame('0.00', $order['amounts']['delivery_fee_original']);
        $this->assertNotNull($order['delivery']['lat']);
        $this->assertFalse(OrderPickup::query()->exists());

        $detail = fn () => $this->api($this->token)->getJson("/api/v1/customer/branches/{$this->branch->id}")->assertOk()->json('data.branch.fulfillment');
        $this->assertSame([true, false], [$detail()['delivery'], $detail()['pickup']]);
        $this->branch->forceFill(['pickup_enabled' => true])->save();
        $this->assertTrue($detail()['pickup']);
        app(PlatformSettingsService::class)->save(['orders.pickup_enabled' => false], $this->admin);
        $this->assertFalse($detail()['pickup'], 'the platform switch stops every branch');
    }

    public function test_checkout_needs_no_address_and_has_no_delivery_money(): void
    {
        // The catalog still follows the customer's city; the order itself needs no address and no coverage.
        $cart = $this->cart();
        $this->customer->addresses()->update(['lat' => 34.9, 'lng' => 38.9]);
        $this->checkout($cart['id'])->assertStatus(422)->assertJsonPath('error_code', 'delivery_not_covered');
        $this->customer->addresses()->delete();
        $cart = $this->api($this->token)->getJson("/api/v1/customer/carts/{$cart['id']}")->assertOk()->json('data.cart');
        $this->assertSame('delivery_address_required', $cart['preview']['delivery_unavailable_reason']);
        $pickup = $cart['fulfillment']['pickup'];
        $this->assertSame([$this->branch->id, '0.00', '100.00', true], [$pickup['branch_id'], $pickup['quote']['delivery_fee'], $pickup['quote']['total'], $pickup['quote']['meets_min_order']]);

        $this->checkout($cart['id'])->assertStatus(422)->assertJsonPath('error_code', 'delivery_address_required');
        $this->checkout($cart['id'], ['fulfillment_method' => 'pickup', 'pickup_branch_id' => $this->branch->id + 1])->assertStatus(422)->assertJsonPath('error_code', 'pickup_branch_mismatch');
        $key = (string) Str::uuid();
        $body = ['fulfillment_method' => 'pickup', 'pickup_branch_id' => $this->branch->id, 'expected_total' => '100'];
        $shown = $this->checkout($cart['id'], $body, $key)->assertOk()->json('data.order');
        $this->checkout($cart['id'], $body, $key)->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.order.id', $shown['id']);

        $order = Order::query()->findOrFail($shown['id']);
        $this->assertSame(['pickup', null, null, null, false], [$order->fulfillment_method, $order->user_address_id, $order->delivery_lat, $order->delivery_area_id, (bool) $order->free_delivery_applied]);
        $this->assertSame(['0.0000', '0.0000', '10000.0000', '9000.0000'], [(string) $order->delivery_fee, (string) $order->delivery_fee_original, (string) $order->total, (string) $order->restaurant_payable_amount]);
        $this->assertSame(['submitted', 'تم إرسال الطلب'], [$shown['pickup']['stage'], __('fulfilment.customer_pickup.stages.submitted', [], 'ar')]);
        $this->assertNull($shown['pickup']['code'], 'no code before the restaurant confirms');
        $this->assertSame(['cash', '100.00', true], [$shown['pickup']['payment']['method'], $shown['pickup']['payment']['amount_due'], $shown['pickup']['payment']['collect_cash']]);
    }

    public function test_the_catalog_city_opening_hours_minimum_and_stock_rules_stay(): void
    {
        $product = $this->product('10000');
        $cart = $this->cart($product);
        $this->branch->forceFill(['min_order_amount' => '1000000'])->save();
        $this->checkout($cart['id'], ['fulfillment_method' => 'pickup'])->assertStatus(422)->assertJsonPath('error_code', 'below_min_order');
        $this->branch->forceFill(['min_order_amount' => null])->save();

        $this->branch->branchProducts()->where('product_id', $product->id)->update(['is_available' => false]);
        $this->checkout($cart['id'], ['fulfillment_method' => 'pickup'])->assertStatus(422)->assertJsonPath('error_code', 'item_unavailable');
        $this->branch->branchProducts()->where('product_id', $product->id)->update(['is_available' => true]);

        $address = $this->customer->addresses()->where('is_default', true)->firstOrFail();
        $city = $address->city_id;
        $address->forceFill(['city_id' => City::query()->whereKeyNot($city)->firstOrFail()->id])->save();
        $this->checkout($cart['id'], ['fulfillment_method' => 'pickup'])->assertStatus(422)->assertJsonPath('error_code', 'not_in_your_city');
        $address->forceFill(['city_id' => $city])->save();

        BranchOpeningHour::query()->where('branch_id', $this->branch->id)->delete();
        $this->checkout($cart['id'], ['fulfillment_method' => 'pickup'])->assertStatus(422);
        $this->assertFalse(Order::query()->where('user_id', $this->customer->id)->where('fulfillment_method', 'pickup')->exists());
    }

    public function test_a_branch_without_delivery_refuses_delivery_only(): void
    {
        $this->branch->forceFill(['delivery_enabled' => false])->save();
        $cart = $this->cart();
        $this->assertSame([false, 'delivery_not_offered', ['pickup']], [$cart['preview']['delivery_covered'], $cart['preview']['delivery_unavailable_reason'], $cart['fulfillment']['methods']]);
        $this->checkout($cart['id'])->assertStatus(422)->assertJsonPath('error_code', 'delivery_not_offered');
        $this->checkout($cart['id'], ['fulfillment_method' => 'pickup'])->assertOk();
    }

    public function test_the_whole_life_of_a_pickup_order_with_the_store_application(): void
    {
        $order = $this->placed();
        app(OrderAdminService::class)->accept($order, $this->admin);
        $this->assertSame('submitted', $this->shown($order)['pickup']['stage'], 'approval alone is not the confirmation');
        $forStore = $this->store()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk()->json('data.order');
        $this->assertSame(['pickup', 'customer', '100.00', true], [$forStore['fulfillment_method'], $forStore['pickup']['progress'], $forStore['customer_pickup']['payment']['amount_due'], $forStore['customer_pickup']['payment']['collect_cash']]);
        $this->assertNotContains('hand_over', $forStore['allowed_actions']);

        $shown = $this->shown($order);
        $this->assertSame(['preparing', 20, $this->code($order)], [$shown['pickup']['stage'], $shown['pickup']['preparation_minutes'], $shown['pickup']['code']]);
        $this->assertNotNull($shown['pickup']['expected_ready_at']);
        $this->assertStringNotContainsString($this->code($order), json_encode($forStore).json_encode($this->store()->getJson("/api/v1/store/orders/{$order->id}/timeline")->json()), 'the store never sees the code');
        $list = collect($this->api($this->token)->getJson('/api/v1/customer/orders')->assertOk()->json('data.orders'))->firstWhere('id', $order->id);
        $this->assertSame('pickup', $list['fulfillment_method']);
        $this->assertArrayNotHasKey('code', $list['pickup']);

        $this->handover($order)->assertStatus(409)->assertJsonPath('error_code', 'pickup_not_ready');
        $this->store()->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'add', 'minutes' => 5])->assertOk();
        $ready = $this->store()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk()->json('data.order');
        $this->assertContains('hand_over', $ready['allowed_actions']);
        $this->assertSame('ready_for_pickup', $this->shown($order)['pickup']['stage']);
        $this->assertSame('ready_for_pickup', RecordingBroadcaster::on("private-user.{$order->user_id}", 'order.pickup_changed')[1]['payload']['stage']);

        // The preparation time running out completes nothing.
        $this->travel(3)->hours();
        app(FulfilmentMonitor::class)->sweep();
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status);

        $this->handover($order, ['cash_received' => false])->assertStatus(422)->assertJsonPath('error_code', 'cash_confirmation_required')->assertJsonPath('data.payment.amount_due', '100.00');
        $done = $this->handover($order)->assertOk()->json('data.order');
        $this->assertSame(['collected', 'collected_by_customer', 'store'], [$done['fulfilment']['state'], $done['pickup']['progress'], $done['customer_pickup']['confirmed_by']]);

        $order->refresh();
        $this->assertSame([OrderStatus::Delivered, null], [$order->status, $order->driver_id]);
        $this->assertNotNull($order->delivered_at);
        $shown = $this->shown($order);
        $this->assertSame(['collected', __('fulfilment.customer_pickup.stages.collected'), null, null, false], [$shown['pickup']['stage'], $shown['status_label'], $shown['pickup']['code'], $shown['driver'], $shown['ratings']['can_rate_driver']]);
        $this->assertTrue($shown['ratings']['can_rate_order']);
        $this->assertSame(['order.accepted', 'order.collected', 'order.pickup_time_changed', 'order.ready_for_pickup'], $order->user->notifications()->reorder()->pluck('type')->sort()->values()->all());
        $record = OrderPickup::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame(['code', 'store', $this->manager->id], [$record->verification, $record->confirmed_by_type, (int) $record->confirmed_by_id]);
        $this->assertStringNotContainsString($record->code, (string) $record->getRawOriginal('code').json_encode($record));
        $types = $this->store()->getJson("/api/v1/store/orders/{$order->id}/timeline")->json('data.timeline.*.type');
        $this->assertSame(['approved', 'confirmation_requested', 'confirmed', 'estimate_changed', 'ready', 'collected_by_customer'], $types);
    }

    public function test_the_code_is_limited_and_a_handover_happens_once(): void
    {
        $order = $this->ready();
        foreach ([4, 3, 2, 1] as $left) {
            $this->handover($order, ['code' => $this->wrong($order)])->assertStatus(422)->assertJsonPath('error_code', 'pickup_code_invalid')->assertJsonPath('data.attempts_left', $left);
        }
        $this->handover($order, ['code' => $this->wrong($order)])->assertStatus(429)->assertJsonPath('error_code', 'pickup_code_locked')->assertHeader('Retry-After');
        $this->handover($order)->assertStatus(429);
        $this->travel(11)->minutes();

        // Arabic digits and spaces are the same code.
        $typed = strtr(implode(' ', str_split($this->code($order), 3)), array_combine(range(0, 9), ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩']));
        $operation = (string) Str::uuid();
        $this->handover($order, ['code' => $typed, 'operation_id' => $operation])->assertOk();
        $this->handover($order, ['operation_id' => $operation])->assertOk();
        $this->handover($order)->assertOk();
        $this->handover($order, [], $this->account())->assertStatus(409)->assertJsonPath('error_code', 'already_collected');
        $this->assertSame([1, 1], [StoreSettlementEntry::query()->count(), OrderPayment::query()->where('order_id', $order->id)->whereNotNull('collected_by_branch_id')->count()]);
    }

    public function test_only_an_account_of_the_branch_may_hand_over(): void
    {
        $order = $this->ready();
        $other = $this->branch->store->branches()->whereKeyNot($this->branch->id)->firstOrFail();
        $this->handover($order, [], $this->account([$other]))->assertStatus(404);
        $this->api($this->token)->postJson("/api/v1/store/orders/{$order->id}/handover", ['code' => $this->code($order)])->assertStatus(401);

        // A delivery order has nothing to hand over to a customer.
        $delivery = Order::query()->findOrFail($this->checkout($this->cart()['id'])->assertOk()->json('data.order.id'));
        $this->store()->postJson("/api/v1/store/orders/{$delivery->id}/handover", ['code' => '123456'])->assertStatus(404);
        $delivery = $this->ready($delivery);
        $shown = $this->store()->getJson("/api/v1/store/orders/{$delivery->id}")->json('data.order');
        $this->assertSame(['delivery', null], [$shown['fulfillment_method'], $shown['customer_pickup']]);
        $this->assertNotContains('hand_over', $shown['allowed_actions']);
        $this->store()->postJson("/api/v1/store/orders/{$delivery->id}/handover", ['code' => '123456'])->assertStatus(409)->assertJsonPath('error_code', 'not_a_pickup_order');
        $this->assertSame([], RecordingBroadcaster::on("private-order.{$delivery->id}", 'order.pickup_changed'), 'readiness of a delivery stays internal');
        $this->assertSame(1, $delivery->user->notifications()->where('type', 'order.ready_for_pickup')->count(), 'only the pickup order');
    }

    public function test_no_driver_can_ever_get_a_pickup_order(): void
    {
        $trips = DriverTrip::query()->count();
        $order = $this->ready();
        $driver = Driver::query()->where('city_id', $order->city_id)->where('is_active', true)->firstOrFail();
        $driver->forceFill(['availability' => Driver::AVAILABILITY_AVAILABLE])->save();
        foreach ([
            fn () => app(OrderAdminService::class)->assignDriver($order->fresh(), $driver, $this->admin),
            fn () => app(DeliveryOfferService::class)->offerByAdmin($order->fresh(), $driver, $this->admin),
            fn () => app(DeliveryOfferService::class)->offerAutomatically($order->fresh(), $driver),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('a driver got a pickup order');
            } catch (BusinessRuleException $e) {
                $this->assertSame('pickup_order_no_driver', $e->errorCode);
            }
            config(['dispatch.offers_enabled' => true]);
        }
        $drivers = app(DriverRecommendationService::class);
        $this->assertTrue($drivers->recommend($order, 10)->isEmpty() && $drivers->dispatchCandidates($order, 1)->isEmpty());
        app(FulfilmentMonitor::class)->sweep();
        $board = app(OperationsBoard::class);
        $this->assertSame([0, 0, 1], [$board->group('needs_driver')->whereKey($order->id)->count(), $board->group('ready_no_driver')->whereKey($order->id)->count(), $board->group('ready_for_customer')->whereKey($order->id)->count()]);

        $this->handover($order)->assertOk();
        $this->assertSame([0, 0, 0], [DeliveryOffer::query()->where('order_id', $order->id)->count(), DriverTrip::query()->count() - $trips, OrderPayment::query()->where('order_id', $order->id)->whereNotNull('collected_by_driver_id')->count()]);
        $this->assertNull($order->fresh()->restaurantPayment);
        $this->assertNull($order->fresh()->dispatch_state);
    }

    public function test_an_administrator_handles_a_store_without_the_application(): void
    {
        $this->branch->forceFill(['store_app_enabled' => false])->save();
        $order = $this->placed();
        app(OrderAdminService::class)->accept($order, $this->admin, 15);
        $service = app(FulfilmentService::class);
        $order = $order->fresh();
        try {
            $service->handOverByAdmin($order, $this->admin, $this->code($order), null, true);
            $this->fail('handed over before ready');
        } catch (BusinessRuleException $e) {
            $this->assertSame('pickup_not_ready', $e->errorCode);
        }
        $service->markReadyByAdmin($order, $this->admin);
        $this->assertSame('ready_for_pickup', $this->shown($order)['pickup']['stage']);
        $service->handOverByAdmin($order, $this->admin, $this->code($order), null, true);
        $record = OrderPickup::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame([OrderStatus::Delivered, 'code', 'admin', $this->admin->id], [$order->fresh()->status, $record->verification, $record->confirmed_by_type, (int) $record->confirmed_by_id]);
    }

    public function test_the_administrator_recovery_without_a_code_is_audited(): void
    {
        $order = $this->preparing();
        $service = app(FulfilmentService::class);
        try {
            $service->handOverByAdmin($order, $this->admin, null, 'x', true);
            $this->fail('no reason was asked');
        } catch (BusinessRuleException $e) {
            $this->assertSame('reason_required', $e->errorCode);
        }
        $service->handOverByAdmin($order, $this->admin, null, 'Phone broken, identity checked by the cashier', true);
        $record = OrderPickup::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame(['override', 'Phone broken, identity checked by the cashier'], [$record->verification, $record->override_reason]);
        $this->assertTrue($this->f($order)->collected_without_ready);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'order.handed_over', 'auditable_id' => $order->id]);
    }

    public function test_cancelled_orders_are_never_handed_over_and_wallet_money_returns(): void
    {
        $order = $this->ready();
        app(OrderAdminService::class)->cancelByAdmin($order, $this->admin, ['reason_code' => 'customer_unreachable']);
        $this->handover($order)->assertStatus(409)->assertJsonPath('error_code', 'order_cancelled');
        $this->assertSame([OrderStatus::Cancelled, FulfilmentState::Cancelled, 0], [$order->fresh()->status, $this->f($order)->state, StoreSettlementEntry::query()->count()]);
        $this->assertSame('cancelled', $this->shown($order)['pickup']['stage']);

        // The customer cancels before the approval, and asks afterwards.
        $pending = $this->placed();
        $this->api($this->token)->postJson("/api/v1/customer/orders/{$pending->id}/cancel")->assertOk()->assertJsonPath('data.order.status', 'cancelled');
        $accepted = $this->preparing();
        $this->assertTrue($this->shown($accepted)['can_request_cancellation']);
    }

    public function test_an_uncollected_order_alerts_operations_and_optionally_reminds_the_customer(): void
    {
        app(PlatformSettingsService::class)->save(['fulfilment.pickup_reminder_minutes' => 10, 'fulfilment.pickup_uncollected_minutes' => 20], $this->admin);
        $order = $this->ready();
        $types = fn () => $order->operationalAlerts()->whereNull('resolved_at')->pluck('type')->all();
        $this->travel(11)->minutes();
        app(FulfilmentMonitor::class)->sweep();
        app(FulfilmentMonitor::class)->sweep();
        $this->assertSame(1, $order->user->notifications()->where('type', 'order.pickup_reminder')->count());
        $this->assertSame([], $types());
        $this->travel(10)->minutes();
        app(FulfilmentMonitor::class)->sweep();
        $this->assertSame(['pickup_uncollected'], $types());
        $this->assertSame(OrderStatus::Accepted, $order->fresh()->status, 'nothing is cancelled automatically');
        $this->handover($order)->assertOk();
        $this->assertSame([], $types());
    }
}
