<?php

namespace Tests\Feature\StoreApp;

use App\Exceptions\BusinessRuleException;
use App\Models\AdminAuditLog;
use App\Models\BranchPause;
use App\Models\BranchProduct;
use App\Models\StorePackage;

/**
 * WAFFRLI (2026-12-26, phase 6) — the only catalog change a store can make
 * is availability, and the only branch change is a pause of its own.
 */
class StoreCatalogAndPauseTest extends StoreAppTestCase
{
    public function test_product_availability_changes_nothing_else_and_reaches_customers(): void
    {
        $product = $this->product($this->store);
        $row = BranchProduct::query()->firstOrCreate(['branch_id' => $this->branch->id, 'product_id' => $product->id], ['price' => '5', 'is_available' => true]);
        $before = collect($row->fresh()->getAttributes())->except(['is_available', 'updated_at'])->all();
        $productBefore = $product->fresh()->getAttributes();
        $url = "/api/v1/store/branches/{$this->branch->id}/products";

        $listed = $this->app()->getJson($url)->assertOk()->json('data.products');
        $this->assertContains($product->id, array_column($listed, 'id'));
        $this->assertStringNotContainsString('price', json_encode($listed), 'a store never sees or edits prices here');

        $this->app()->patchJson("{$url}/{$product->id}", ['is_available' => false, 'price' => 1, 'discount_price' => 1, 'is_active' => false, 'stock_quantity' => 0])
            ->assertOk()->assertJsonPath('data.product.is_available', false);
        $this->assertSame($before, collect($row->fresh()->getAttributes())->except(['is_available', 'updated_at'])->all());
        $this->assertSame($productBefore, $product->fresh()->getAttributes());
        $this->app()->patchJson("{$url}/{$product->id}", ['is_available' => false])->assertOk();
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'store_catalog.product_availability')->count(), 'one entry per real change');
        $this->assertSame([$product->id], array_column($this->app()->getJson($url.'?available=0')->json('data.products'), 'id'));

        $this->app()->patchJson("{$url}/{$product->id}", ['is_available' => true])->assertOk()->assertJsonPath('data.product.is_available', true);
        $this->app()->patchJson("{$url}/{$product->id}", [])->assertStatus(400);
        $foreign = $this->product($this->store());
        $this->app()->patchJson("{$url}/{$foreign->id}", ['is_available' => false])->assertStatus(404)->assertJsonPath('error_code', 'item_not_found');
        $this->assertFalse(BranchProduct::query()->where('product_id', $foreign->id)->where('branch_id', $this->branch->id)->exists());
    }

    public function test_package_availability_is_per_branch_and_never_touches_stock_or_price(): void
    {
        $second = $this->branch($this->store, $this->city);
        $this->enableApp($second);
        $product = $this->product($this->store);
        $package = StorePackage::query()->create(['store_id' => $this->store->id, 'name' => ['ar' => 'باقة', 'en' => 'Family box'], 'price_currency' => 'SYP', 'price_amount' => '5000', 'is_active' => true]);
        $package->items()->create(['product_id' => $product->id, 'quantity' => 2, 'is_free' => false]);
        foreach ([$this->branch, $second] as $branch) {
            $package->branches()->create(['branch_id' => $branch->id, 'is_available' => true]);
        }
        $before = $package->fresh()->getAttributes();
        $url = "/api/v1/store/branches/{$this->branch->id}/packages";
        $row = $this->app()->getJson($url)->assertOk()->json('data.packages.0');
        $this->assertSame([$package->id, true], [$row['id'], $row['is_available']]);
        $this->assertArrayNotHasKey('stock_quantity', $row);
        $this->assertArrayNotHasKey('price', $row);

        $this->app()->patchJson("{$url}/{$package->id}", ['is_available' => false, 'price' => 1])->assertOk()->assertJsonPath('data.package.is_available', false);
        $this->assertSame([false, true], $package->branches()->orderBy('branch_id')->get()->map(fn ($b) => (bool) $b->is_available)->all());
        $this->assertSame($before, $package->fresh()->getAttributes());
        $this->app()->patchJson("{$url}/{$package->id}", ['is_available' => true])->assertOk()->assertJsonPath('data.package.is_available', true);
        $this->app()->patchJson("{$url}/999999", ['is_available' => true])->assertStatus(404);
    }

    public function test_a_pause_stops_new_orders_only_and_ends_by_itself(): void
    {
        $running = $this->preparing();
        $waiting = $this->approved();
        $url = "/api/v1/store/branches/{$this->branch->id}";
        $this->app()->postJson("{$url}/pause", ['reason' => 'other', 'minutes' => 30])->assertStatus(400); // "other" needs a note
        $this->app()->postJson("{$url}/pause", ['reason' => 'busy', 'minutes' => 1])->assertStatus(400);
        $paused = $this->app()->postJson("{$url}/pause", ['reason' => 'busy', 'minutes' => 30])->assertOk()->json('data.branch');
        $this->assertSame(['paused_by_store', false, 'busy'], [$paused['order_intake'], $paused['is_accepting_orders'], $paused['pause']['reason']]);
        $this->app()->postJson("{$url}/pause", ['reason' => 'busy'])->assertStatus(409)->assertJsonPath('error_code', 'already_paused');

        // Orders in progress go on.
        $this->assertSame('accepted', $running->fresh()->status->value);
        $this->app()->postJson("/api/v1/store/orders/{$waiting->id}/confirm", ['preparation_minutes' => 15])->assertOk();
        $this->app()->postJson("/api/v1/store/orders/{$running->id}/ready")->assertOk();

        $this->travel(29)->minutes();
        $this->artisan('waffrli:fulfilment-sweep')->assertSuccessful();
        $this->assertFalse($this->branch->fresh()->is_accepting_orders);
        $this->travel(61)->seconds();
        $this->artisan('waffrli:fulfilment-sweep')->assertSuccessful();
        $this->assertTrue($this->branch->fresh()->is_accepting_orders);
        $this->assertSame('system', BranchPause::query()->sole()->ended_by_type);
        $this->app()->postJson("{$url}/resume")->assertOk()->assertJsonPath('data.branch.order_intake', 'open');
    }

    public function test_an_order_placed_before_the_pause_can_still_be_approved(): void
    {
        $placed = $this->order($this->customer(), $this->branch, '12');
        $this->travel(1)->minutes();
        $this->app()->postJson("/api/v1/store/branches/{$this->branch->id}/pause", ['reason' => 'busy'])->assertOk();
        $this->assertSame('awaiting_store', $this->f($this->orders()->accept($placed, $this->admin))->state->value);

        // An administrator's closure keeps its meaning: nothing is approved.
        $this->app()->postJson("/api/v1/store/branches/{$this->branch->id}/resume")->assertOk();
        $second = $this->order($this->customer(), $this->branch, '12');
        $this->branch->fresh()->update(['is_accepting_orders' => false]);
        try {
            $this->orders()->accept($second, $this->admin);
            $this->fail('approved at a closed branch');
        } catch (BusinessRuleException $e) {
            $this->assertSame('store_closed', $e->errorCode);
        }
    }

    public function test_an_administrators_closure_cannot_be_lifted_by_the_store(): void
    {
        $url = "/api/v1/store/branches/{$this->branch->id}";
        $this->branch->fresh()->update(['is_accepting_orders' => false]);
        $this->app()->getJson('/api/v1/store/branches')->assertOk()->assertJsonPath('data.branches.0.order_intake', 'closed_by_admin');
        $this->app()->postJson("{$url}/resume")->assertStatus(409)->assertJsonPath('error_code', 'closed_by_admin');
        $this->app()->postJson("{$url}/pause", ['reason' => 'busy'])->assertStatus(409)->assertJsonPath('error_code', 'closed_by_admin');
        $this->assertFalse($this->branch->fresh()->is_accepting_orders);

        // An administrator who reopens a paused branch ends the store's pause, and its timer.
        $this->branch->fresh()->update(['is_accepting_orders' => true]);
        $this->app()->postJson("{$url}/pause", ['reason' => 'busy', 'minutes' => 30])->assertOk();
        $this->branch->fresh()->update(['is_accepting_orders' => true]);
        $this->assertSame('admin', BranchPause::query()->sole()->ended_by_type);
        $this->branch->fresh()->update(['is_accepting_orders' => false]);
        $this->travel(31)->minutes();
        $this->artisan('waffrli:fulfilment-sweep')->assertSuccessful();
        $this->assertFalse($this->branch->fresh()->is_accepting_orders, 'an ended pause never reopens an administrative closure');
    }

    public function test_the_platform_decides_who_may_pause_and_extend(): void
    {
        $employee = $this->account($this->store, 'employee');
        $url = "/api/v1/store/branches/{$this->branch->id}/pause";
        $this->assertNotContains('branch.pause', $this->app($employee)->getJson('/api/v1/store/me')->json('data.account.permissions'));
        $this->app($employee)->postJson($url, ['reason' => 'busy'])->assertStatus(403)->assertJsonPath('error_code', 'permission_denied');
        $this->settings(['fulfilment.pause_policy' => 'all', 'fulfilment.extension_policy' => 'managers']);
        $this->app($employee)->postJson($url, ['reason' => 'busy'])->assertOk();
        $this->app($employee)->postJson("/api/v1/store/branches/{$this->branch->id}/resume")->assertOk();
        $order = $this->preparing();
        $this->app($employee)->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'add', 'minutes' => 5])->assertStatus(403);
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/preparation", ['mode' => 'add', 'minutes' => 5])->assertOk();
    }
}
