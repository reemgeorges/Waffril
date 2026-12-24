<?php

namespace Tests\Feature\StoreApp;

use App\Filament\Pages\FulfilmentReportPage;
use App\Filament\Pages\OrderOperationsPage;
use App\Jobs\Push\SendPushMessage;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\StoreAccount;
use App\Services\Fulfilment\DispatchAdvisor;
use App\Services\Fulfilment\FulfilmentMonitor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/**
 * WAFFRLI (2026-12-26, phase 6) — cost of the store screens, the operations
 * center, the deadline sweep, the reports, the notifications and the driver
 * advice. The first tests hold in CI (queries do not grow with the data);
 * the benchmark measures time on a large synthetic database and runs only
 * on request:
 *
 *   WAFFRLI_BENCHMARK=1 WAFFRLI_BENCHMARK_OUT=file.json php artisan test tests/Feature/StoreApp/FulfilmentPerformanceTest.php
 */
class FulfilmentPerformanceTest extends StoreAppTestCase
{
    /** Finished orders over the last 30 days plus open ones, copied from one real order without its side effects. */
    private function volume(int $finished, int $open): void
    {
        $template = $this->preparing();
        $order = collect(DB::table('orders')->find($template->id))->except('id')->all();
        $item = collect(DB::table('order_items')->where('order_id', $template->id)->first())->except('id')->all();
        $f = collect(DB::table('order_fulfilments')->where('order_id', $template->id)->first())->except('id')->all();
        $driver = $this->driver($this->city);
        $next = (int) DB::table('orders')->max('id') + 1;
        foreach (array_chunk(range(0, $finished + $open - 1), 500) as $chunk) {
            [$orders, $items, $rows] = [[], [], []];
            foreach ($chunk as $n) {
                $id = $next + $n;
                $done = $n < $finished;
                $at = $done ? now()->subMinutes(60 + (int) ($n * 43000 / max(1, $finished))) : now()->subMinutes($n % 15);
                $orders[] = ['id' => $id, 'order_number' => 'PERF'.$id, 'client_request_id' => 'perf-'.$id, 'status' => $done ? 'delivered' : 'accepted', 'driver_id' => $done ? $driver->id : null,
                    'created_at' => $at, 'updated_at' => $at, 'accepted_at' => $at, 'assigned_at' => $done ? $at : null, 'picked_up_at' => $done ? $at->copy()->addMinutes(25) : null, 'delivered_at' => $done ? $at->copy()->addMinutes(40) : null] + $order;
                $items[] = ['order_id' => $id] + $item;
                $rows[] = ['order_id' => $id, 'state' => $done ? 'collected' : 'preparing', 'approved_at' => $at, 'requested_at' => $at, 'confirmed_at' => $at->copy()->addMinute(), 'first_response_at' => $at->copy()->addMinute(),
                    'preparation_started_at' => $at->copy()->addMinute(), 'original_ready_at' => $at->copy()->addMinutes(21), 'current_ready_at' => $at->copy()->addMinutes(21), 'ready_at' => $done ? $at->copy()->addMinutes(20) : null,
                    'store_arrived_at' => $done ? $at->copy()->addMinutes(18) : null, 'collected_at' => $done ? $at->copy()->addMinutes(25) : null, 'next_due_at' => $done ? null : now()->addHour(), 'created_at' => $at, 'updated_at' => $at] + $f;
            }
            DB::table('orders')->insert($orders);
            DB::table('order_items')->insert($items);
            DB::table('order_fulfilments')->insert($rows);
        }
    }

    /** @return array{queries: int, ms: float, bytes: int} the second of two runs (warm caches), as a worker serves it */
    private function cost(callable $run, bool $twice = true): array
    {
        if ($twice) {
            $run();
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = hrtime(true);
        $result = $run();
        $ms = (hrtime(true) - $start) / 1e6;
        $log = collect(DB::getQueryLog());
        DB::disableQueryLog();
        $cost = ['queries' => $log->count(), 'ms' => round($ms, 1), 'bytes' => $result instanceof TestResponse ? strlen((string) $result->getContent()) : 0];
        if (getenv('WAFFRLI_BENCHMARK')) {
            $cost['slowest'] = $log->sortByDesc('time')->take(2)->map(fn ($q) => round($q['time'], 1).' ms '.mb_substr($q['query'], 0, 420))->values()->all();
        }

        return $cost;
    }

    private function roads(): void
    {
        config(['waffrli.routing.driver' => 'osrm', 'waffrli.routing.osrm_url' => 'http://waffrli-osrm:5000']);
        Http::fake(fn (Request $r) => Http::response(['code' => 'Ok', 'durations' => array_fill(0, substr_count((string) parse_url(urldecode($r->url()), PHP_URL_PATH), ';'), [300.0])]));
    }

    /** @return array<string, array{queries: int, ms: float, bytes: int}> */
    private function screens(string $token): array
    {
        $get = fn (string $url) => fn () => $this->api($token)->getJson($url)->assertOk();
        $out = [
            'store: dashboard' => $this->cost($get('/api/v1/store/dashboard')),
            'store: orders in progress (20)' => $this->cost($get('/api/v1/store/orders?per_page=20')),
            'store: all orders, first page (20)' => $this->cost($get('/api/v1/store/orders?status=all&per_page=20')),
            'store: search by number' => $this->cost($get('/api/v1/store/orders?search=PERF1')),
        ];
        $this->app['auth']->forgetGuards();
        $this->actingAsAdmin($this->admin);
        $out['admin: operations center'] = $this->cost(fn () => Livewire::test(OrderOperationsPage::class)->assertOk());
        $out['admin: preparation report, 31 days'] = $this->cost(fn () => Livewire::test(FulfilmentReportPage::class)->assertOk());

        return $out;
    }

    public function test_queries_do_not_grow_with_the_number_of_orders(): void
    {
        $token = $this->manager->createToken('perf', ['store'])->plainTextToken;
        $this->volume(20, 8);
        $few = $this->screens($token);
        $this->volume(400, 60);
        $many = $this->screens($token);
        foreach ($few as $name => $cost) {
            $this->assertLessThanOrEqual($cost['queries'] + 3, $many[$name]['queries'], $name);
            $this->assertLessThanOrEqual(75, $many[$name]['queries'], $name);
        }
        $this->assertLessThan(120_000, $many['store: orders in progress (20)']['bytes'], 'a list row is small');
        $this->assertLessThanOrEqual(25, $many['store: dashboard']['queries']);
    }

    public function test_the_sweep_reads_only_what_is_due_and_writes_no_countdown(): void
    {
        $this->volume(50, 30);
        OrderFulfilment::query()->whereNotNull('next_due_at')->update(['next_due_at' => now()->addHour()]);
        $before = OrderFulfilment::query()->pluck('updated_at', 'id')->all();
        $idle = $this->cost(fn () => app(FulfilmentMonitor::class)->sweep(), twice: false);
        $this->assertSame(1, $idle['queries'], 'nothing due: one indexed read, no writes');
        $this->travel(5)->minutes();
        $this->assertSame(1, $this->cost(fn () => app(FulfilmentMonitor::class)->sweep(), twice: false)['queries']);
        $this->assertEquals($before, OrderFulfilment::query()->pluck('updated_at', 'id')->all(), 'countdowns come from timestamps, not from writes');

        // A backlog is worked off in bounded batches.
        OrderFulfilment::query()->where('state', 'preparing')->update(['next_due_at' => now()->subMinute()]);
        $this->assertSame(10, app(FulfilmentMonitor::class)->sweep(10)['processed']);
    }

    public function test_one_event_queues_one_push_per_device_and_one_live_message_per_kind(): void
    {
        config(['waffrli.push.enabled' => true]);
        Queue::fake([SendPushMessage::class]);
        foreach (range(1, 5) as $n) {
            $account = $n === 1 ? $this->manager : $this->account($this->store, 'employee');
            foreach ([1, 2] as $d) {
                (new DeviceToken)->forceFill(['tokenable_type' => $account->getMorphClass(), 'tokenable_id' => $account->id, 'token' => "perf-{$n}-{$d}", 'platform' => 'android', 'device_id' => "d{$d}", 'is_active' => true])->save();
            }
        }
        $order = $this->order($this->customer(), $this->branch, '12');
        $this->orders()->accept($order, $this->admin);
        Queue::assertPushed(SendPushMessage::class, 10);
        $this->assertCount(1, $this->live($this->manager));
    }

    public function test_benchmark(): void
    {
        if (! getenv('WAFFRLI_BENCHMARK')) {
            $this->markTestSkipped('Benchmark only (set WAFFRLI_BENCHMARK=1).');
        }
        Queue::fake([SendPushMessage::class]);
        [$finished, $open] = [(int) (getenv('WAFFRLI_BENCHMARK_ORDERS') ?: 40000), 300];
        $this->volume($finished, $open);
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ANALYZE TABLE orders, order_fulfilments, order_items');
        }
        $out = $this->screens($this->manager->createToken('perf', ['store'])->plainTextToken);

        foreach (range(1, 9) as $n) {
            $this->account($this->store, 'employee');
        }
        $orders = collect(range(1, 5))->map(fn () => $this->order($this->customer(), $this->branch, '12'));
        $costs = $orders->map(fn (Order $order) => $this->cost(fn () => $this->orders()->accept($order, $this->admin), twice: false));
        $out['notify: approve an order for 10 employees'] = ['queries' => $costs->max('queries'), 'ms' => round($costs->median('ms'), 1), 'bytes' => 0];

        $out['sweep: nothing due'] = $this->cost(fn () => app(FulfilmentMonitor::class)->sweep());
        OrderFulfilment::query()->where('state', 'preparing')->update(['next_due_at' => now()->subSecond()]);
        $sweep = $this->cost(fn () => app(FulfilmentMonitor::class)->sweep(200), twice: false);
        $out['sweep: 200 orders due at once'] = $sweep;

        foreach (range(1, 300) as $n) {
            $this->driver($this->city)->forceFill(['last_lat' => 33.4 + $n / 2000, 'last_lng' => 36.3, 'last_location_at' => now()])->save();
        }
        $this->roads();
        $order = Order::query()->whereHas('fulfilment', fn ($q) => $q->where('state', 'preparing'))->with('branch')->orderByDesc('id')->firstOrFail();
        $advise = function () use ($order) {
            Cache::flush();

            return app(DispatchAdvisor::class)->advise($order, OrderFulfilment::query()->where('order_id', $order->id)->firstOrFail());
        };
        $out['advice: 300 drivers, 10 compared (router faked)'] = $this->cost($advise);
        $this->assertCount(DispatchAdvisor::MAX_CANDIDATES, $advise()['candidates']);
        $this->assertSame(300, Driver::query()->whereNotNull('last_lat')->count());

        $plan = DB::getDriverName() === 'mysql' ? collect(DB::select('EXPLAIN SELECT order_id FROM order_fulfilments WHERE next_due_at IS NOT NULL AND next_due_at <= NOW() ORDER BY next_due_at LIMIT 200'))->map(fn ($r) => ['key' => $r->key, 'rows' => $r->rows, 'type' => $r->type])->all() : [];
        file_put_contents(getenv('WAFFRLI_BENCHMARK_OUT') ?: sys_get_temp_dir().'/fulfilment-benchmark.json', json_encode(['database' => DB::getDriverName().' '.DB::selectOne(DB::getDriverName() === 'mysql' ? 'select version() v' : 'select sqlite_version() v')->v,
            'finished_orders' => $finished, 'open_orders' => $open, 'accounts' => StoreAccount::query()->count(), 'sweep_plan' => $plan, 'results' => $out], JSON_PRETTY_PRINT));
        $this->addToAssertionCount(1);
    }
}
