<?php

namespace Tests\Feature\StoreApp;

use App\Models\DeliveryOffer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Delivery\DeliveryOfferService;
use App\Services\StoreApp\StoreAccountService;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-26, phase 6) — what happens around the normal flow:
 * offers that fail, drivers who change, branches and products that are
 * switched off in the middle, packages, and lost connections.
 */
class StoreExceptionalCasesTest extends StoreAppTestCase
{
    /** The offer waiting for an answer: sent by the automatic dispatch, otherwise by an administrator. */
    private function offer(Order $order): DeliveryOffer
    {
        return DeliveryOffer::query()->where('pending_order_marker', $order->id)->first()
            ?? app(DeliveryOfferService::class)->offerByAdmin($order->fresh(), $this->driver($this->city), $this->admin);
    }

    /** What an administrator does in the store settings. */
    private function branchSwitch(bool $on): void
    {
        app(StoreAccountService::class)->configure($this->store, true, [$this->branch->id => $on], null, $this->admin);
    }

    public function test_an_offer_is_not_an_assignment_and_its_failure_keeps_the_alert(): void
    {
        config(['dispatch.offers_enabled' => true]);
        $order = $this->preparing(8);
        $this->assertSame(['driver_required'], $this->alerts($order));
        $offer = $this->offer($order);
        $driver = $offer->driver;

        // While the driver thinks: the store sees "searching", the driver hears nothing about the preparation.
        $seen = $this->app()->getJson("/api/v1/store/orders/{$order->id}")->assertOk()->json('data.order.pickup');
        $this->assertNull($seen['driver']);
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'add', 'minutes' => 5])->assertOk();
        $this->assertNotContains('driver.order_estimate_changed', $this->told($driver));
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertStatus(404);

        app(DeliveryOfferService::class)->reject($offer, $driver, 'too_far');
        $this->travel(4)->minutes();
        $this->sweep();
        $this->assertSame(['driver_required'], $this->alerts($order));

        $second = $this->offer($order);
        $second->forceFill(['expires_at' => $second->offered_at->copy()->addSecond()])->save();
        $this->travel(5)->seconds();
        app(DeliveryOfferService::class)->expire($second);
        $this->sweep();
        $this->assertSame(['driver_required'], $this->alerts($order));

        $third = $this->offer($order);
        app(DeliveryOfferService::class)->accept($third, $third->driver);
        $this->assertSame([], $this->alerts($order));
        $this->assertContains('store.driver_assigned', $this->told($this->manager));
    }

    public function test_the_previous_driver_loses_the_order_completely(): void
    {
        $order = $this->preparing();
        $old = $this->assign($order);
        $this->driverApi($old)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertOk();
        $this->orders()->unassignDriver($order->fresh(), $this->admin, 'Vehicle problem');
        $new = $this->assign($order);
        $this->assertNull($this->f($order)->store_arrived_at, 'the arrival belonged to the previous driver');
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();

        $this->driverApi($old)->getJson("/api/v1/driver/orders/{$order->id}")->assertStatus(404);
        foreach (['arrived-at-store', 'pickup'] as $action) {
            $this->driverApi($old)->postJson("/api/v1/driver/orders/{$order->id}/{$action}")->assertStatus(404);
        }
        $this->driverApi($new)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        $this->assertSame('collected', $this->f($order)->state->value);
    }

    public function test_one_driver_with_several_orders_is_told_about_each_on_its_own(): void
    {
        $driver = $this->driver($this->city);
        [$one, $two] = [$this->preparing(), $this->preparing()];
        $this->assign($one, $driver);
        $this->assign($two, $driver);
        $this->app()->postJson("/api/v1/store/orders/{$two->id}/ready")->assertOk();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$one->id}/pickup")->assertStatus(409)->assertJsonPath('error_code', 'order_not_ready');
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$two->id}/pickup")->assertOk();
        $this->assertSame(['preparing', 'collected'], [$this->f($one)->state->value, $this->f($two)->state->value]);
        $list = $this->driverApi($driver)->getJson('/api/v1/driver/orders/active')->assertOk()->json('data.orders');
        $this->assertSame('preparing', collect($list)->firstWhere('id', $one->id)['preparation']['state']);
    }

    public function test_a_branch_switched_off_with_open_orders_leaves_them_to_the_administrators(): void
    {
        $waiting = $this->approved();
        $preparing = $this->preparing();
        $this->branchSwitch(false);
        // Nothing changes silently: the orders stay, an alert says that the store can no longer answer.
        $this->assertSame(['awaiting_store', 'preparing'], [$this->f($waiting)->state->value, $this->f($preparing)->state->value]);
        $this->assertContains('app_unavailable', $this->alerts($waiting));
        $this->app()->getJson("/api/v1/store/orders/{$waiting->id}")->assertStatus(404);
        $this->orders()->accept($next = $this->order($this->customer(), $this->branch->fresh(), '9'), $this->admin, 15);
        $this->assertSame('manual', $this->f($next)->processing_mode);

        // Back on: the store answers again and the alert ends.
        $this->branchSwitch(true);
        $this->assertNotContains('app_unavailable', $this->alerts($waiting));
        $this->app()->postJson("/api/v1/store/orders/{$waiting->id}/confirm", ['preparation_minutes' => 20])->assertOk();
    }

    public function test_a_catalog_change_never_rewrites_an_order(): void
    {
        $order = $this->approved();
        $item = $order->items()->firstOrFail();
        $before = $this->app()->getJson("/api/v1/store/orders/{$order->id}")->json('data.order.items');
        $this->app()->patchJson("/api/v1/store/branches/{$this->branch->id}/products/{$item->product_id}", ['is_available' => false])->assertOk();
        DB::table('products')->where('id', $item->product_id)->update(['name' => json_encode(['en' => 'Renamed', 'ar' => 'اسم جديد']), 'is_active' => false]);
        $this->assertSame($before, $this->app()->getJson("/api/v1/store/orders/{$order->id}")->json('data.order.items'));
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk();
        $this->assertSame($order->total, $order->fresh()->total);
    }

    public function test_a_package_is_shown_with_its_parts_and_one_part_can_be_reported(): void
    {
        $order = $this->approved();
        OrderItem::query()->where('order_id', $order->id)->update(['package_snapshot' => json_encode(['id' => 7, 'contents' => [
            ['product_id' => 1, 'name' => ['en' => 'Wrap', 'ar' => 'لفة'], 'quantity' => 2, 'is_free' => false, 'options' => [['group' => ['en' => 'Bread', 'ar' => 'خبز'], 'name' => ['en' => 'Saj', 'ar' => 'صاج'], 'quantity' => 1]]],
            ['product_id' => 2, 'name' => ['en' => 'Fries', 'ar' => 'بطاطا'], 'quantity' => 1, 'is_free' => true, 'options' => []],
        ]]), 'quantity' => 3, 'line_subtotal' => DB::raw('unit_price * 3'), 'line_total' => DB::raw('unit_price * 3'), 'offer_discount_amount' => 0]);
        $kind = $this->app()->getJson("/api/v1/store/orders/{$order->id}")->assertOk()->json('data.order.items.0');
        $this->assertCount(2, $kind['package_contents']);
        $this->assertSame([[2, 6, false], [1, 3, true]], array_map(fn ($c) => [$c['quantity'], $c['total_quantity'], $c['is_free']], $kind['package_contents']));

        $this->app()->postJson("/api/v1/store/orders/{$order->id}/reject", ['reason' => 'product_unavailable', 'order_item_id' => $kind['id'], 'component_index' => 9])->assertStatus(422);
        $issue = $this->app()->postJson("/api/v1/store/orders/{$order->id}/reject", ['reason' => 'product_unavailable', 'order_item_id' => $kind['id'], 'component_index' => 1])->assertOk()->json('data.order.issue');
        $this->assertSame([1, 'Fries'], [$issue['component_index'], $issue['affected']]);
        $this->assertSame(['store_rejected'], $this->alerts($order));
    }

    public function test_an_answer_repeated_after_a_lost_connection_does_nothing_twice(): void
    {
        $order = $this->approved();
        $body = ['preparation_minutes' => 20, 'operation_id' => '7b1d6c6e-6f0c-4d34-9b55-0b7b9d2f3a11'];
        $first = $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", $body)->assertOk()->json('data.order.fulfilment');
        $this->travel(2)->minutes();
        $this->assertSame($first['expected_ready_at'], $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", $body)->assertOk()->json('data.order.fulfilment.expected_ready_at'));

        $extend = ['mode' => 'add', 'minutes' => 5, 'revision' => $first['revision'], 'operation_id' => '7b1d6c6e-6f0c-4d34-9b55-0b7b9d2f3a12'];
        $second = $this->app()->postJson("/api/v1/store/orders/{$order->id}/preparation", $extend)->assertOk()->json('data.order.fulfilment');
        $this->assertSame($second['expected_ready_at'], $this->app()->postJson("/api/v1/store/orders/{$order->id}/preparation", $extend)->assertOk()->json('data.order.fulfilment.expected_ready_at'));
        $this->assertSame(1, $this->f($order)->estimate_changes);
        // A tablet that was offline and still shows the old time is told the current state instead of overwriting it.
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'remaining', 'minutes' => 30, 'revision' => $first['revision']])
            ->assertStatus(409)->assertJsonPath('data.fulfilment.expected_ready_at', $second['expected_ready_at']);
    }

    public function test_finished_orders_never_start_again(): void
    {
        $order = $this->preparing();
        $driver = $this->assign($order);
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        $before = $this->f($order)->getAttributes();
        foreach (['confirm' => ['preparation_minutes' => 20], 'reject' => ['reason' => 'store_closed'], 'preparation' => ['mode' => 'add', 'minutes' => 5], 'issue' => ['reason' => 'product_unavailable']] as $action => $body) {
            $this->app()->postJson("/api/v1/store/orders/{$order->id}/{$action}", $body)->assertStatus(409)->assertJsonPath('data.fulfilment.state', 'collected');
        }
        $this->assertSame($before, $this->f($order)->getAttributes());
    }
}
