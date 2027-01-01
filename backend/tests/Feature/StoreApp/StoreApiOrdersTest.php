<?php

namespace Tests\Feature\StoreApp;

use App\Models\BranchProduct;
use App\Models\Order;
use App\Support\StoreApp\StorePermissions;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-26, phase 6) — what each store account can see and do:
 * branch and store walls, permissions, list filters, and nothing private
 * about the customer or the money of the platform.
 */
class StoreApiOrdersTest extends StoreAppTestCase
{
    public function test_an_account_reaches_only_its_branches_and_only_application_orders(): void
    {
        $second = $this->branch($this->store, $this->city);
        $this->enableApp($second);
        $other = $this->branch($this->store(), $this->city);
        $this->enableApp($other);
        $this->account($other->store);
        $employee = $this->account($this->store, 'employee', [$second]);

        $here = $this->approved($this->branch);
        $there = $this->approved($second);
        $foreign = $this->approved($other);
        $review = $this->order($this->customer(), $this->branch, '9');
        $manualBranch = $this->branch($this->store, $this->city);
        $manual = $this->orders()->accept($this->order($this->customer(), $manualBranch, '9'), $this->admin, 20);

        $ids = fn ($account, string $query = '') => collect($this->app($account)->getJson('/api/v1/store/orders'.$query)->assertOk()->json('data.orders'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$here->id, $there->id], $ids($this->manager));
        $this->assertSame([$there->id], $ids($employee));
        $this->assertSame([$there->id], $ids($this->manager, '?branch_id='.$second->id));

        // Everything outside the scope is "not found", for reading and for every action.
        foreach ([[$employee, $here], [$this->manager, $foreign], [$this->manager, $review], [$this->manager, $manual]] as [$account, $order]) {
            $this->app($account)->getJson("/api/v1/store/orders/{$order->id}")->assertStatus(404)->assertJsonPath('error_code', 'order_not_found');
            foreach (['confirm' => ['preparation_minutes' => 20], 'reject' => ['reason' => 'store_closed'], 'issue' => ['reason' => 'product_unavailable'], 'preparation' => ['mode' => 'add', 'minutes' => 5], 'ready' => []] as $action => $body) {
                $this->app($account)->postJson("/api/v1/store/orders/{$order->id}/{$action}", $body)->assertStatus(404);
            }
            $this->app($account)->getJson("/api/v1/store/orders/{$order->id}/timeline")->assertStatus(404);
        }
        foreach ([$this->branch->id, $other->id, $manualBranch->id] as $branchId) {
            $this->app($employee)->getJson('/api/v1/store/orders?branch_id='.$branchId)->assertStatus(404);
            $this->app($employee)->getJson('/api/v1/store/dashboard?branch_id='.$branchId)->assertStatus(404);
            $this->app($employee)->getJson("/api/v1/store/branches/{$branchId}/products")->assertStatus(404);
            $this->app($employee)->postJson("/api/v1/store/branches/{$branchId}/pause", ['reason' => 'busy'])->assertStatus(404);
        }

        // Access that is taken away ends with the next request.
        $employee->branches()->sync([]);
        $this->assertSame([], $ids($employee));
        $this->app($employee)->getJson("/api/v1/store/orders/{$there->id}")->assertStatus(404);
    }

    public function test_nothing_private_reaches_the_store(): void
    {
        $order = $this->preparing();
        $driver = $this->assign($order);
        $order->forceFill(['customer_notes' => 'No onions. Call me on 0933 123 456 or +963933123456', 'delivery_address' => ['details' => 'Secret street 5', 'latitude' => 33.5, 'longitude' => 36.2]])->save();
        $order->items()->firstOrFail()->forceFill(['notes' => 'Extra garlic, or call 0944-555-666'])->save();
        $customer = $order->user;

        foreach (["/api/v1/store/orders/{$order->id}", '/api/v1/store/orders', '/api/v1/store/dashboard', "/api/v1/store/orders/{$order->id}/timeline", '/api/v1/store/notifications'] as $url) {
            $body = $this->app()->getJson($url)->assertOk()->getContent();
            foreach (['Secret street', $customer->phone, $customer->name, $driver->phone, '0933', '963933123456', '0944-555-666', 'grand_total', 'commission', 'payable', 'last_lat', 'unit_price', 'driver_fee', $this->admin->email] as $secret) {
                $this->assertStringNotContainsString((string) $secret, $body, "{$secret} in {$url}");
            }
        }
        $detail = $this->app()->getJson("/api/v1/store/orders/{$order->id}")->json('data.order');
        $this->assertStringContainsString('No onions', $detail['customer_notes'], 'preparation notes stay');
        $this->assertStringContainsString('Extra garlic', collect($detail['items'])->pluck('notes')->implode(' '), 'notes on an item stay too');
        $this->assertSame(['first_name', 'vehicle_type'], array_slice(array_keys($detail['pickup']['driver']), 0, 2));
    }

    public function test_lists_filter_search_and_page(): void
    {
        $new = $this->approved();
        $preparing = $this->preparing(20);
        $overdue = $this->preparing(5);
        $ready = $this->preparing(20);
        $this->app()->postJson("/api/v1/store/orders/{$ready->id}/ready")->assertOk();
        $cancelled = $this->approved();
        $this->orders()->cancelByAdmin($cancelled, $this->admin, ['reason_code' => 'other']);
        $this->travel(6)->minutes();
        $this->sweep();

        $ids = fn (string $query) => collect($this->app()->getJson('/api/v1/store/orders?'.$query)->assertOk()->json('data.orders'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$new->id], $ids('status=new'));
        $this->assertContains($overdue->id, $ids('status=overdue'));
        $this->assertNotContains($preparing->id, $ids('status=overdue'));
        $this->assertSame([$ready->id], $ids('status=ready'));
        $this->assertSame([$cancelled->id], $ids('status=cancelled'));
        $this->assertSame([$ready->id], $ids('search='.substr($ready->order_number, 0, 10)));
        $this->assertSame([$cancelled->id], $ids('search='.$cancelled->order_number), 'a search without a status finds finished orders too');
        $this->assertSame([], $ids('status=active&search='.$cancelled->order_number));
        $this->assertSame([], $ids('search=%25'), 'a wildcard is searched as text');

        // 2027-01-05: the new references, typed in Latin or Arabic digits, and the old ones stay searchable.
        $cancelled->forceFill(['order_number' => 'WF000125'])->save();
        $ready->forceFill(['order_number' => 'WFAMN2NA'])->save();
        foreach (['WF000125', '000125', '#WF000125', '٠٠٠١٢٥', 'WF٠٠٠١٢٥'] as $typed) {
            $this->assertSame([$cancelled->id], $ids('search='.urlencode($typed)), $typed);
        }
        $this->assertSame([$ready->id], $ids('search=WFAMN2NA'), 'an order from before keeps its reference');
        $this->assertCount(5, $ids('from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString()));
        $this->assertSame([], $ids('from='.now()->addDays(2)->toDateString()));

        $page = $this->app()->getJson('/api/v1/store/orders?status=all&per_page=2&page=2')->assertOk()->json('data');
        $this->assertCount(2, $page['orders']);
        $this->assertSame(5, $page['pagination']['total']);
        foreach (['status=unknown', 'per_page=51', 'from=yesterday', 'from=2026-01-02&to=2026-01-01'] as $bad) {
            $this->app()->getJson('/api/v1/store/orders?'.$bad)->assertStatus(400);
        }

        $dashboard = $this->app()->getJson('/api/v1/store/dashboard')->assertOk()->json('data');
        $this->assertSame(1, $dashboard['counters']['new']);
        $this->assertSame(1, $dashboard['counters']['ready']);
        $this->assertSame([$new->id], array_column($dashboard['new_orders'], 'id'));
        $this->assertContains($overdue->id, array_column($dashboard['attention'], 'id'));
        $this->assertSame(3, $dashboard['settings']['confirmation_deadline_minutes']);
    }

    public function test_permissions_limit_each_action_and_the_offered_buttons(): void
    {
        $viewer = $this->account($this->store, 'employee', [], ['permissions' => []]);
        $cook = $this->account($this->store, 'employee', [], ['permissions' => [StorePermissions::ORDERS_READY]]);
        $order = $this->approved();
        $this->assertSame([], $this->app($viewer)->getJson("/api/v1/store/orders/{$order->id}")->assertOk()->json('data.order.allowed_actions'));
        $this->app($viewer)->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertStatus(403)->assertJsonPath('error_code', 'permission_denied');
        $this->app($viewer)->postJson("/api/v1/store/orders/{$order->id}/reject", ['reason' => 'store_closed'])->assertStatus(403);

        $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk();
        $this->app($cook)->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'add', 'minutes' => 5])->assertStatus(403);
        $this->assertSame(['ready'], $this->app($cook)->getJson("/api/v1/store/orders/{$order->id}")->json('data.order.allowed_actions'));
        $this->app($viewer)->postJson("/api/v1/store/orders/{$order->id}/ready")->assertStatus(403);
        $this->app($cook)->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();

        $this->app($viewer)->postJson("/api/v1/store/branches/{$this->branch->id}/pause", ['reason' => 'busy'])->assertStatus(403);
        $product = $this->product($this->store);
        BranchProduct::query()->firstOrCreate(['branch_id' => $this->branch->id, 'product_id' => $product->id], ['price' => '5']);
        $this->app($viewer)->patchJson("/api/v1/store/branches/{$this->branch->id}/products/{$product->id}", ['is_available' => false])->assertStatus(403);
    }

    public function test_reading_costs_the_same_for_one_order_and_for_many(): void
    {
        $count = function (string $url): int {
            $token = $this->manager->createToken('count', ['store'])->plainTextToken;
            $this->api($token)->getJson($url)->assertOk();
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->api($token)->getJson($url)->assertOk();

            return $queries;
        };
        $this->approved();
        $this->preparing();
        $few = [$count('/api/v1/store/orders'), $count('/api/v1/store/dashboard')];
        foreach (range(1, 5) as $i) {
            $this->approved();
            $this->assign($this->preparing());
        }
        $many = [$count('/api/v1/store/orders'), $count('/api/v1/store/dashboard')];
        // The listeners add up, so compare the growth of the second measurement against its own listener count.
        $this->assertLessThanOrEqual($few[0] + 4, $many[0]);
        $this->assertLessThanOrEqual($few[1] + 4, $many[1]);
        $this->assertSame(12, Order::query()->count());
    }
}
