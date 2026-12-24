<?php

namespace Tests\Feature\StoreApp;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\OrderIssue;
use App\Models\OrderItem;
use App\Services\Fulfilment\FulfilmentService;

/** WAFFRLI (2026-12-26, phase 6) — rejections and problems reported by the store. */
class StoreIssueTest extends StoreAppTestCase
{
    private function package(Order $order): OrderItem
    {
        $item = $order->items()->firstOrFail();
        OrderItem::query()->whereKey($item->id)->toBase()->update(['package_snapshot' => json_encode(['package_id' => 1, 'contents' => [
            ['name' => ['en' => 'Burger', 'ar' => 'برغر'], 'quantity' => 2, 'is_free' => false, 'options' => [['group' => ['en' => 'Size', 'ar' => 'الحجم'], 'name' => ['en' => 'Large', 'ar' => 'كبير'], 'quantity' => 1]]],
            ['name' => ['en' => 'Cola', 'ar' => 'كولا'], 'quantity' => 1, 'is_free' => true, 'options' => []],
        ]])]);

        return $item->fresh();
    }

    public function test_rejection_blocks_the_order_until_an_administrator_decides(): void
    {
        $order = $this->approved();
        $item = $this->package($order);
        $before = $this->money($order);
        $url = "/api/v1/store/orders/{$order->id}/reject";

        $this->app()->postJson($url, [])->assertStatus(400);
        $this->app()->postJson($url, ['reason' => 'other'])->assertStatus(422)->assertJsonPath('error_code', 'reason_required');
        $this->app()->postJson($url, ['reason' => 'package_component_unavailable'])->assertStatus(422)->assertJsonPath('error_code', 'issue_item_required');
        $foreign = $this->approved()->items()->first();
        $this->app()->postJson($url, ['reason' => 'product_unavailable', 'order_item_id' => $foreign->id])->assertStatus(422)->assertJsonPath('error_code', 'issue_item_invalid');
        $this->app()->postJson($url, ['reason' => 'package_component_unavailable', 'order_item_id' => $item->id, 'component_index' => 7])->assertStatus(422);

        $this->app()->postJson($url, ['reason' => 'package_component_unavailable', 'order_item_id' => $item->id, 'component_index' => 1, 'note' => 'No cola today'])->assertOk()
            ->assertJsonPath('data.order.fulfilment.state', 'issue')->assertJsonPath('data.order.issue.affected', 'Cola')->assertJsonPath('data.order.allowed_actions', []);
        $this->assertSame(['store_rejected'], $this->alerts($order));
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status, 'a rejection is not a cancellation');
        $this->assertSame($before, $this->money($order), 'nothing financial changed');
        $this->assertCount(0, $order->user->notifications()->get());

        // Neither preparation nor assignment while it is unresolved, and no deadline alerts.
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertStatus(409)->assertJsonPath('error_code', 'issue_open');
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertStatus(409)->assertJsonPath('error_code', 'issue_open');
        try {
            $this->orders()->assignDriver($order->fresh(), $this->driver($this->city), $this->admin);
            $this->fail('assigned a rejected order');
        } catch (BusinessRuleException) {
        }
        $this->travel(10)->minutes();
        $this->sweep();
        $this->assertSame(['store_rejected'], $this->alerts($order));

        // Resolved by phone → a new confirmation round with a full deadline.
        app(FulfilmentService::class)->resolveIssue($order, $this->admin, 'Customer agreed to juice, store has it');
        $f = $this->f($order);
        $this->assertSame([FulfilmentState::AwaitingStore, 2], [$f->state, $f->request_count]);
        $this->assertTrue($f->confirmation_deadline_at->equalTo(now()->addMinutes(3)));
        $this->assertSame([], $this->alerts($order));
        $about = $this->manager->notifications()->reorder()->orderBy('created_at')->get()->filter(fn ($n) => (int) $n->data['order_id'] === $order->id);
        $this->assertEqualsCanonicalizing(['store.new_order', 'store.issue_resolved', 'store.new_order'], $about->pluck('type')->values()->all());
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk();
        $this->assertSame($before, $this->money($order));
    }

    public function test_administrator_can_confirm_or_cancel_a_rejected_order(): void
    {
        $order = $this->approved();
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/reject", ['reason' => 'kitchen_overloaded'])->assertOk();
        $service = app(FulfilmentService::class);
        try {
            $service->confirmOnBehalf($order, $this->admin, 40);
            $this->fail('confirmed a rejected order without saying what was agreed');
        } catch (BusinessRuleException $e) {
            $this->assertSame('reason_required', $e->errorCode);
        }
        $service->confirmOnBehalf($order, $this->admin, 40, 'The store agreed to 40 minutes');
        $this->assertSame([OrderFulfilment::METHOD_AFTER_REJECTION, 'confirmed'], [$this->f($order)->confirmation_method, OrderIssue::where('order_id', $order->id)->value('resolution')]);

        $second = $this->approved();
        $this->app()->postJson("/api/v1/store/orders/{$second->id}/reject", ['reason' => 'store_closed'])->assertOk();
        $this->orders()->cancelByAdmin($second->fresh(), $this->admin, ['reason_code' => 'other']);
        $this->assertSame(['cancelled', null], [OrderIssue::where('order_id', $second->id)->value('resolution'), OrderIssue::where('order_id', $second->id)->value('open_order_marker')]);
        $this->assertSame([], $this->alerts($second));
    }

    public function test_problem_after_confirmation_keeps_the_real_state(): void
    {
        $order = $this->preparing();
        $driver = $this->assign($order);
        $item = $order->items()->first();
        $url = "/api/v1/store/orders/{$order->id}/issue";
        $this->app()->postJson($url, ['reason' => 'product_unavailable', 'order_item_id' => $item->id])->assertOk()->assertJsonPath('data.order.fulfilment.state', 'preparing');
        $this->app()->postJson($url, ['reason' => 'product_unavailable', 'order_item_id' => $item->id])->assertOk();
        $this->app()->postJson($url, ['reason' => 'kitchen_overloaded'])->assertStatus(409)->assertJsonPath('error_code', 'issue_already_open');
        $this->assertSame(1, OrderIssue::where('order_id', $order->id)->count());
        $this->assertSame(['store_issue'], $this->alerts($order));
        $this->assertSame(OrderStatus::Assigned, $order->fresh()->status);
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertStatus(409)->assertJsonPath('error_code', 'issue_open');

        app(FulfilmentService::class)->resolveIssue($order, $this->admin, 'Replaced with the customer by phone');
        $this->assertSame([], $this->alerts($order));
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
    }

    /** @return array<string, mixed> */
    private function money(Order $order): array
    {
        $o = $order->fresh(['items', 'payments']);

        return [
            $o->only(['subtotal', 'total', 'delivery_fee', 'restaurant_payable_amount']),
            $o->items->map->only(['product_id', 'quantity', 'unit_price', 'line_total', 'offer_discount_amount'])->all(),
            $o->payments->map->only(['amount', 'status', 'collected_amount', 'reversed_amount'])->all(),
        ];
    }
}
