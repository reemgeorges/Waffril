<?php

namespace Tests\Feature\Customer;

use App\Models\BranchProduct;
use App\Models\Currency;
use App\Models\Order;
use App\Models\UserAddress;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\WaffrliFixtures;
use Tests\TestCase;

/**
 * 2027-01-05 — REAL concurrent checkouts on MySQL: every order gets its own
 * WF number. 2027-01-06: the numbers are random; the competitors draw from
 * only 30 of them, one of which an older order already has. Disposable test databases only; skipped on
 * SQLite.
 */
#[Group('mysql')]
class OrderNumberConcurrencyTest extends TestCase
{
    use WaffrliFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'mysql' || ! in_array(DB::connection()->getDatabaseName(), ['waffrli_test', 'waffrli_testing'], true)) {
            $this->markTestSkipped('NOT RUN: requires an isolated MySQL 8 test database.');
        }
        // Separate connections only see committed rows: no test transaction, and a fresh schema again afterwards.
        $this->artisan('migrate:fresh')->assertSuccessful();
        RefreshDatabaseState::$migrated = false;
        $this->usd = Currency::query()->where('code', 'USD')->first();
        $this->usd();
    }

    public function test_simultaneous_checkouts_never_share_a_number(): void
    {
        $city = $this->city();
        $branch = $this->branch($this->store(), $city);
        $product = $this->product($branch->store);
        $row = BranchProduct::query()->create(['branch_id' => $branch->id, 'product_id' => $product->id, 'price' => '5', 'is_available' => true]);
        DB::table('delivery_fee_rules')->insert(['city_id' => $city->id, 'distance_from_km' => 0, 'distance_to_km' => 5, 'base_fee' => 1, 'per_km_fee' => 0]);
        // An old reference among the 30 the workers draw from.
        $old = $this->order($this->customer(), $branch, '10');
        DB::table('orders')->where('id', $old->id)->update(['order_number' => 'WF100007']);

        $at = microtime(true) + 3.0;
        $workers = [];
        foreach (range(1, 6) as $i) {
            $user = $this->customer();
            UserAddress::query()->create(['user_id' => $user->id, 'city_id' => $city->id, 'label' => 'Home', 'address_line' => 'Street', 'lat' => $branch->lat, 'lng' => $branch->lng, 'is_default' => true]);
            $process = proc_open([PHP_BINARY, base_path('tests/Support/Concurrency/checkout_race_worker.php'), (string) $user->id, (string) $branch->id, (string) $row->id, '4', sprintf('%.6F', $at)],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $workers[] = [$process, $pipes];
        }
        $numbers = [];
        $spans = [];
        foreach ($workers as [$process, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            proc_close($process);
            $result = json_decode(trim((string) collect(explode("\n", trim((string) $out)))->last()), true);
            $this->assertTrue($result['ok'] ?? false, "Worker: {$out} {$err}");
            array_push($numbers, ...$result['numbers']);
            $spans[] = $result;
        }
        $this->assertLessThan(min(array_column($spans, 'finished')), max(array_column($spans, 'started')), 'The workers did not overlap.');

        $this->assertCount(24, array_unique($numbers));
        foreach ($numbers as $number) {
            $this->assertMatchesRegularExpression('/^WF[1-9]\d{5,9}$/', $number);
        }
        $this->assertNotContains('WF100007', $numbers);
        $this->assertSame('WF100007', $old->fresh()->order_number, 'The old order keeps its reference.');
        $this->assertSame(25, Order::query()->count());
        $this->assertSame(25, Order::query()->distinct()->count('order_number'));
    }
}
