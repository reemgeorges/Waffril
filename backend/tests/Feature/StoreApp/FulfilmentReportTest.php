<?php

namespace Tests\Feature\StoreApp;

use App\Enums\OrderStatus;
use App\Filament\Pages\FulfilmentReportPage;
use App\Models\Driver;
use App\Models\Order;
use App\Services\Fulfilment\FulfilmentReport;
use App\Services\Fulfilment\FulfilmentService;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/** WAFFRLI (2026-12-26, phase 6) — report definitions, filters, missing values and the export. */
class FulfilmentReportTest extends StoreAppTestCase
{
    private Driver $courier;

    /** Four orders with known times (minutes): see the comments. */
    private function history(): array
    {
        $this->courier = $this->driver($this->city, ['name' => '=Courier']);
        $service = app(FulfilmentService::class);
        $after = fn (float $minutes) => $this->travel((int) round($minutes * 60))->seconds();
        $pickup = function (Order $order) {
            $this->driverApi($this->courier)->postJson("/api/v1/driver/orders/{$order->id}/pickup")->assertOk();
        };

        // A: approved after 2, answered after 1, 20 min estimated, assigned after 10, ready after 22 (2 late), at the store 1 later, collected 4 after ready.
        $a = $this->order($this->customer(), $this->branch, '12');
        $after(2);
        $this->orders()->accept($a, $this->admin, null);
        $after(1);
        $this->app()->postJson("/api/v1/store/orders/{$a->id}/confirm", ['preparation_minutes' => 20])->assertOk();
        $after(10);
        $this->assign($a, $this->courier);
        $after(12);
        $this->app()->postJson("/api/v1/store/orders/{$a->id}/ready")->assertOk();
        $after(1);
        $this->driverApi($this->courier)->postJson("/api/v1/driver/orders/{$a->id}/arrived-at-store")->assertOk();
        $after(3);
        $pickup($a);

        // B: the store misses its 3 minutes; an administrator confirms 5 later; never marked ready; collected with authorization.
        $b = $this->approved();
        $after(3);
        $this->sweep();
        $after(5);
        $service->confirmOnBehalf($b->fresh(), $this->admin, 15);
        $this->assign($b, $this->courier);
        $service->authorizePickup($b->fresh(), $this->admin, 'The bag was ready');
        $pickup($b);

        // C: rejected after 2, then cancelled.
        $c = $this->approved();
        $after(2);
        $this->app()->postJson("/api/v1/store/orders/{$c->id}/reject", ['reason' => 'store_closed'])->assertOk();
        $this->orders()->cancelByAdmin($c->fresh(), $this->admin, ['reason_code' => 'branch_unavailable']);

        // D: another store, manual, 10 min estimated then 5 more, ready after 12.
        $manual = $this->branch($this->store(), $this->city);
        $d = $this->approved($manual, minutes: 10);
        $after(1);
        $service->changeEstimateByAdmin($d->fresh(), $this->admin, 'add', 5, null);
        $after(11);
        $service->markReadyByAdmin($d->fresh(), $this->admin);

        // Cancelled before approval: no preparation record, still a cancellation.
        $e = $this->order($this->customer(), $this->branch, '12');
        $this->orders()->cancelByAdmin($e, $this->admin, ['reason_code' => 'customer_request']);

        return compact('a', 'b', 'c', 'd', 'e', 'manual');
    }

    private function report(array $filters = []): FulfilmentReport
    {
        return new FulfilmentReport($filters + ['from' => now()->subDay(), 'until' => now()->addMinute()]);
    }

    public function test_every_metric_follows_its_definition(): void
    {
        $this->history();
        $s = $this->report()->summary();
        $this->assertSame([4, 2, 1], [$s['orders'], $s['collected'], $s['cancelled']]);
        $expected = [ // [minutes, orders measured]
            'approval' => [0.5, 4], 'admin_after_timeout' => [5, 1], 'response' => [1.5, 2],
            'original_estimate' => [15, 3], 'revised_estimate' => [15, 1], 'actual_preparation' => [17, 2], 'preparation_delay' => [2, 2],
            'assignment' => [5, 2], 'ready_without_driver' => [0, 1], 'travel' => [null, 0], 'driver_waiting' => [3, 1], 'ready_waiting' => [4, 1], 'total' => [18.5, 2],
        ];
        foreach ($expected as $key => [$minutes, $orders]) {
            $this->assertSame($orders, $s['durations'][$key]['orders'], $key);
            $this->assertEqualsWithDelta($minutes === null ? null : $minutes * 60, $s['durations'][$key]['seconds'], 1, $key);
        }
        $this->assertSame([
            'confirmed_by_store' => [1, 3], 'rejected' => [1, 3], 'timed_out' => [1, 3], 'intervention' => [1, 3],
            'on_time_original' => [0, 2], 'on_time_revised' => [1, 2], 'extended' => [1, 3], 'collected_without_ready' => [1, 2],
        ], array_map(fn ($r) => [$r['count'], $r['of']], $s['rates']));
        $this->assertEqualsCanonicalizing(['store_app' => 1, 'admin_after_timeout' => 1, 'admin_manual' => 1], $s['methods']);
        $this->assertEqualsWithDelta(0.33, $s['extensions'], 0.01);
        $this->assertEqualsWithDelta(90, $s['median_response'], 1);

        $this->assertEquals([['branch_unavailable', 'admin', 1, 0], ['customer_request', 'admin', 1, 1]],
            $this->report()->cancellations()->map(fn ($r) => [$r->reason_code, $r->cancelled_by, (int) $r->orders, (int) $r->before_approval])->all());
        $this->assertEquals([['rejection', 'store_closed', 1]], $this->report()->issues()->map(fn ($r) => [$r->kind, $r->reason, (int) $r->orders])->all());
    }

    public function test_median_uses_the_middle_answers(): void
    {
        foreach ([30, 60, 170] as $seconds) {
            $order = $this->approved();
            $this->travel($seconds)->seconds();
            $this->app()->postJson("/api/v1/store/orders/{$order->id}/confirm", ['preparation_minutes' => 20])->assertOk();
        }
        $this->approved(); // unanswered: left out
        $s = $this->report()->summary();
        $this->assertEqualsWithDelta(60, $s['median_response'], 1);
        $this->assertEqualsWithDelta(86.67, $s['durations']['response']['seconds'], 1);
        $this->assertSame([3, 4], [$s['durations']['response']['orders'], $s['orders']]);
        $this->assertEqualsWithDelta(60, $this->report()->breakdown('branch', page: 1)->items()[0]->median_response, 1);
    }

    public function test_filters_and_breakdown(): void
    {
        $o = $this->history();
        $count = fn (array $filters) => $this->report($filters)->summary()['orders'];
        $this->assertSame([3, 3, 1, 1, 3, 2], [
            $count(['store_id' => $this->store->id]), $count(['branch_id' => $this->branch->id]), $count(['branch_id' => $o['manual']->id]),
            $count(['mode' => 'manual']), $count(['mode' => 'app']), $count(['driver_id' => $this->courier->id]),
        ]);
        $this->assertSame([1, 0], [$count(['statuses' => [OrderStatus::Cancelled->value]]), $count(['from' => now()->subDays(3), 'until' => now()->subDays(2)])]);
        $empty = $this->report(['from' => now()->subDays(3), 'until' => now()->subDays(2)])->summary();
        $this->assertNull($empty['durations']['response']['seconds']);
        $this->assertNull($empty['median_response']);
        $this->assertCount(1, $this->report(['mode' => 'app'])->cancellations(), 'an order that was never approved has no mode');

        $stores = $this->report()->breakdown('store', page: 1);
        $this->assertSame([[$this->store->id, 3], [$o['manual']->store_id, 1]], collect($stores->items())->map(fn ($r) => [(int) $r->dimension_id, (int) $r->orders])->all());
        $this->assertNull($stores->items()[1]->response, 'a manual store has no answer time');
        $second = $this->report()->breakdown('store', perPage: 1, page: 2);
        $this->assertSame([2, 1, $o['manual']->store_id], [$second->total(), count($second->items()), (int) $second->items()[0]->dimension_id]);
        $this->assertSame([[$this->courier->id, 2]], collect($this->report()->breakdown('driver', page: 1)->items())->map(fn ($r) => [(int) $r->dimension_id, (int) $r->orders])->all());
    }

    public function test_page_and_export(): void
    {
        $o = $this->history();
        $this->actingAsAdmin($this->employee(['orders.view']))->get(FulfilmentReportPage::getUrl())->assertForbidden();
        $this->actingAsAdmin($this->employee(['orders.view', 'fulfilment.reports']));
        $page = Livewire::test(FulfilmentReportPage::class)->assertOk()->assertSee(__('fulfilment.report.metrics.response.label'))->assertDontSee('fulfilment.report.')
            ->assertSee(__('fulfilment.report.totals', ['orders' => 4, 'pickup' => 0, 'collected' => 2, 'cancelled' => 1]));
        $page->set('data.mode', 'manual')->assertSee(__('fulfilment.report.totals', ['orders' => 1, 'pickup' => 0, 'collected' => 0, 'cancelled' => 0]))->set('data.mode', null);
        $page->call('showBy', 'driver')->assertSee('=Courier')->call('showBy', 'nonsense')->assertSet('dimension', 'store');
        $page->set('data.from', 'not a date')->assertOk()->set('data.from', now()->subDays(5)->toDateString());

        ob_start();
        $page->callAction('export')->assertFileDownloaded();
        ob_end_clean();
        $csv = '';
        $this->report()->export(function (string $chunk) use (&$csv) {
            $csv .= $chunk;
        });
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $rows = array_map(fn ($line) => str_getcsv($line, escape: ''), explode("\n", trim(substr($csv, 3))));
        $this->assertCount(5, $rows);
        $this->assertSame([1], array_values(array_unique(array_map(fn ($row) => (int) (count($row) === count($rows[0])), $rows))));
        $this->assertSame([$o['a']->order_number, "'=Courier"], [$rows[1][0], $rows[1][3]]);

        app()->setLocale('ar');
        Livewire::test(FulfilmentReportPage::class)->assertSee('رد المتجر')->assertDontSee('fulfilment.report.');
    }

    public function test_page_cost_does_not_grow_with_the_orders(): void
    {
        $queries = function (): int {
            $this->actingAsAdmin($this->admin);
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(FulfilmentReportPage::class)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->history();
        $queries();
        $few = $queries();
        for ($i = 0; $i < 4; $i++) {
            $this->approved($this->branch($this->store, $this->city), minutes: 20);
        }
        $this->assertSame($few, $queries());
    }
}
