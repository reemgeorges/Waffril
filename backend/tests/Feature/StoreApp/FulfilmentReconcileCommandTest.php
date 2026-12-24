<?php

namespace Tests\Feature\StoreApp;

use App\Models\Order;
use App\Models\OrderFulfilment;
use Illuminate\Support\Facades\DB;

/** WAFFRLI (2026-12-26, phase 6) — the reconciliation report finds contradictions and writes nothing. */
class FulfilmentReconcileCommandTest extends StoreAppTestCase
{
    public function test_consistent_orders_pass(): void
    {
        $this->order($this->customer(), $this->branch, '12');
        $this->approved();
        $order = $this->preparing();
        $driver = $this->assign($order);
        $this->app()->postJson("/api/v1/store/orders/{$order->id}/ready")->assertOk();
        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        $rejected = $this->approved();
        $this->app()->postJson("/api/v1/store/orders/{$rejected->id}/reject", ['reason' => 'other', 'note' => 'Oven'])->assertOk();
        $this->artisan('waffrli:fulfilment-reconcile')->expectsOutputToContain('consistent')->assertExitCode(0);
    }

    public function test_contradictions_are_listed_and_left_as_they_are(): void
    {
        $mismatch = $this->preparing();
        DB::table('orders')->where('id', $mismatch->id)->update(['status' => 'pending']);
        $stuck = $this->approved();
        OrderFulfilment::where('order_id', $stuck->id)->update(['next_due_at' => now()->subMinutes(10)]);
        $times = $this->preparing();
        OrderFulfilment::where('order_id', $times->id)->update(['state' => 'ready', 'ready_at' => now()->subHour()]);
        $legacy = $this->preparing();
        OrderFulfilment::where('order_id', $legacy->id)->delete();

        $state = fn () => [Order::orderBy('id')->get()->toJson(), DB::table('order_fulfilments')->orderBy('id')->get()->toJson(), DB::table('operational_alerts')->count(), DB::table('admin_audit_logs')->count()];
        $before = $state();
        $this->artisan('waffrli:fulfilment-reconcile')
            ->expectsOutputToContain('does not match the order status: 1')->expectsOutputToContain($mismatch->order_number.' (pending / preparing)')
            ->expectsOutputToContain('impossible order: 1')->expectsOutputToContain('is the scheduler running?): 1')
            ->expectsOutputToContain('before it existed): 1')->expectsOutputToContain('Nothing was changed')
            ->assertExitCode(1);
        $this->assertSame($before, $state());
    }
}
