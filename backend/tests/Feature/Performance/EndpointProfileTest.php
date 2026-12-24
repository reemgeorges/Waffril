<?php

namespace Tests\Feature\Performance;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\StorePackage;
use Database\Seeders\Demo\DemoPeopleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 2026-12-24 (phase 5) — profile of the most used customer and driver
 * endpoints on synthetic demo data: queries, duplicate queries, writes,
 * time, memory and response size. Benchmark only (WAFFRLI_BENCHMARK=1,
 * output in WAFFRLI_BENCHMARK_OUT); never part of CI. Numbers depend on the
 * database engine: run it on MySQL for capacity work.
 */
class EndpointProfileTest extends PerformanceTestCase
{
    /** @return array{queries: int, duplicates: int, writes: int, jobs: ?int, ms: float, memory_kb: int, bytes: int, status: int} */
    protected function profile(callable $request): array
    {
        gc_collect_cycles();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $jobs = $this->queuedJobs();
        $memory = memory_get_usage();
        $start = hrtime(true);
        $response = $request();
        $ms = (hrtime(true) - $start) / 1e6;
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $signatures = array_map(fn ($q) => $q['query'].'|'.json_encode($q['bindings']), $log);

        return [
            'queries' => count($log),
            'duplicates' => count($signatures) - count(array_unique($signatures)),
            'writes' => count(array_filter($log, fn ($q) => preg_match('/^\s*(insert|update|delete)/i', $q['query']))),
            'jobs' => $jobs === null ? null : $this->queuedJobs() - $jobs,
            'ms' => round($ms, 1),
            'memory_kb' => (int) round(max(0, memory_get_usage() - $memory) / 1024),
            'bytes' => strlen((string) $response->getContent()),
            'status' => $response->status(),
        ];
    }

    /** Rows in the jobs table; null unless run with QUEUE_CONNECTION=database (which adds one insert per job). */
    protected function queuedJobs(): ?int
    {
        return config('queue.default') === 'database' ? DB::table('jobs')->count() : null;
    }

    public function test_profile(): void
    {
        if (! getenv('WAFFRLI_BENCHMARK')) {
            $this->markTestSkipped('Benchmark only (set WAFFRLI_BENCHMARK=1).');
        }
        $out = [];
        $customer = $this->demoCustomer(6);
        $token = $this->loginCustomer($customer);
        $this->packages(20, $this->products(2));
        $wrap = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $opt = fn (string $en) => ProductOption::where('product_id', $wrap->id)->where('name->en', $en)->valueOrFail('id');
        $c = fn ($method, $url, $body = []) => fn () => $this->api($token)->json($method, $url, $body);

        $out['customer GET branches'] = $this->profile($c('GET', '/api/v1/customer/branches?per_page=20'));
        $out['customer GET branches/{id}/products'] = $this->profile($c('GET', "/api/v1/customer/branches/{$this->branch->id}/products?per_page=50"));
        $out['customer GET branches/{id}/packages (20)'] = $this->profile($c('GET', "/api/v1/customer/branches/{$this->branch->id}/packages"));
        $this->api($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $this->branch->id, 'product_id' => $wrap->id, 'quantity' => 2,
            'options' => [['id' => $opt('Saj bread')], ['id' => $opt('Garlic sauce')]]])->assertOk();
        $this->fillCart($token, StorePackage::query()->limit(5)->pluck('id')->all());
        $out['customer GET carts (1 item + 5 packages)'] = $this->profile($c('GET', '/api/v1/customer/carts'));
        $cartId = $this->api($token)->getJson('/api/v1/customer/carts')->json('data.carts.0.id');
        $out['customer POST checkout'] = $this->profile(fn () => $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cartId}/checkout"));
        $out['customer GET orders'] = $this->profile($c('GET', '/api/v1/customer/orders?per_page=20'));
        $out['customer GET notifications'] = $this->profile($c('GET', '/api/v1/customer/notifications'));

        $driver = DemoPeopleSeeder::driver(1);
        $driverToken = $driver->createToken('profile', ['driver', '*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $d = fn ($method, $url, $body = []) => fn () => $this->withToken($driverToken)->json($method, $url, $body);
        $out['driver GET orders/active'] = $this->profile($d('GET', '/api/v1/driver/orders/active'));
        $out['driver GET trip'] = $this->profile($d('GET', '/api/v1/driver/trip'));
        $out['driver POST location'] = $this->profile($d('POST', '/api/v1/driver/location', ['lat' => 33.512, 'lng' => 36.29, 'accuracy_m' => 5, 'sample_id' => (string) Str::uuid(), 'recorded_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')]));
        $out['driver GET notifications'] = $this->profile($d('GET', '/api/v1/driver/notifications'));
        $out['_meta'] = ['driver' => DB::connection()->getDriverName(), 'orders' => Order::query()->count()];

        file_put_contents(getenv('WAFFRLI_BENCHMARK_OUT') ?: storage_path('logs/endpoint-profile.json'), json_encode($out, JSON_PRETTY_PRINT));
        $this->assertTrue(true);
    }
}
