<?php

namespace Tests\Feature\StoreApp;

use App\Models\Driver;
use App\Models\Order;
use App\Services\Fulfilment\DispatchAdvisor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * WAFFRLI (2026-12-26, phase 6) — road-based dispatch advice with a fake
 * OSRM: recommended time = ready − travel − buffer, the fixed ten-minute
 * alert always stays, nothing is estimated without a road answer, and
 * nobody is ever assigned by it.
 */
class DispatchAdviceTest extends StoreAppTestCase
{
    /** @var array<string, int|null> "lng,lat" => seconds */
    private array $roads = [];

    private int $calls = 0;

    private string $mode = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['waffrli.routing.driver' => 'osrm', 'waffrli.routing.osrm_url' => 'http://waffrli-osrm:5000']);
        $this->branch->forceFill(['lat' => 33.5, 'lng' => 36.3])->saveQuietly();
        Http::fake(function (Request $request) {
            if (! str_contains($request->url(), '/table/v1/')) {
                return Http::response(['code' => 'NoRoute'], 400);
            }
            $this->calls++;
            if ($this->mode === 'down') {
                return Http::response('bad gateway', 502);
            }
            preg_match('#/table/v1/driving/([^?]+)#', urldecode($request->url()), $m);
            $points = explode(';', $m[1]);
            array_shift($points); // the store

            return Http::response(['code' => 'Ok', 'durations' => array_map(function (string $p) {
                [$lng, $lat] = array_map('floatval', explode(',', $p));

                return [$this->roads[round($lat, 4).','.round($lng, 4)] ?? null];
            }, $points)]);
        });
    }

    private function driverAt(float $lat, float $lng, ?int $seconds, int $minutesOld = 0): Driver
    {
        $this->roads[round($lat, 4).','.round($lng, 4)] = $seconds;

        $driver = $this->driver($this->city);
        $driver->forceFill(['last_lat' => $lat, 'last_lng' => $lng, 'last_location_at' => now()->subMinutes($minutesOld)])->save();

        return $driver->fresh();
    }

    private function advice(Order $order): array
    {
        return app(DispatchAdvisor::class)->advise($order->fresh(['branch']), $this->f($order));
    }

    public function test_the_recommended_time_is_ready_minus_travel_minus_buffer(): void
    {
        $far = $this->driverAt(33.6, 36.4, 25 * 60);
        $near = $this->driverAt(33.51, 36.31, 6 * 60);
        $order = $this->preparing(30);
        $ready = $this->f($order)->current_ready_at;
        $a = $this->advice($order);

        $this->assertTrue($a['available']);
        $this->assertSame($near->id, $a['best_driver_id']);
        $this->assertSame($ready->copy()->subMinutes(6 + 3)->toIso8601String(), $a['recommended_dispatch_at']);
        $this->assertSame($ready->copy()->subMinutes(10)->toIso8601String(), $a['fixed_alert_at'], 'the fixed rule is still shown');
        [$first, $second] = $a['candidates'];
        $this->assertSame([$near->id, 6, true, 24, 0], [$first['driver_id'], $first['travel_minutes'], $first['location_fresh'], $first['waiting_minutes'], $first['late_minutes']]);
        $this->assertSame([$far->id, 25, 5, 0], [$second['driver_id'], $second['travel_minutes'], $second['waiting_minutes'], $second['late_minutes']]);

        // Advice only: nobody was assigned or offered the order.
        $this->assertNull($order->fresh()->driver_id);
        $this->assertSame(0, $order->deliveryOffers()->count());

        // A driver who can no longer arrive in time is shown as late, not hidden.
        $this->travel(10)->minutes();
        Driver::query()->update(['last_location_at' => now()]);
        $this->assertSame(5, collect($this->advice($order)['candidates'])->firstWhere('driver_id', $far->id)['late_minutes']);
    }

    public function test_a_far_driver_raises_the_alert_before_the_fixed_ten_minutes(): void
    {
        $this->driverAt(33.6, 36.4, 20 * 60);
        $order = $this->preparing(40);
        // 40 − 20 − 3 = 17 minutes from now, 13 minutes before the fixed rule.
        $this->assertTrue($this->f($order)->recommended_dispatch_at->equalTo(now()->addMinutes(17)));
        $this->travel(16)->minutes();
        Driver::query()->update(['last_location_at' => now()]);
        $this->sweep();
        $this->assertSame([], $this->alerts($order));
        $this->travel(61)->seconds();
        $this->sweep();
        $this->assertSame(['driver_required'], $this->alerts($order));
    }

    public function test_a_near_driver_never_delays_the_fixed_alert(): void
    {
        $this->driverAt(33.501, 36.301, 60);
        $order = $this->preparing(30);
        $this->travel(20)->minutes();
        $this->travel(1)->seconds();
        $this->sweep();
        $this->assertSame(['driver_required'], $this->alerts($order), 'ten minutes before ready, although the road takes one minute');
    }

    public function test_without_a_road_answer_nothing_is_invented(): void
    {
        $driver = $this->driverAt(33.51, 36.31, 300);
        $this->mode = 'down';
        $order = $this->preparing(30);
        $a = $this->advice($order);
        $this->assertSame([false, 'routing_unavailable', null, null], [$a['available'], $a['reason'], $a['recommended_dispatch_at'], $a['best_driver_id']]);
        $row = collect($a['candidates'])->firstWhere('driver_id', $driver->id);
        foreach (['travel_minutes', 'travel_seconds', 'arrival_at', 'waiting_minutes', 'late_minutes', 'recommended_dispatch_at'] as $field) {
            $this->assertNull($row[$field], $field);
        }
        // A router that is down is not asked again by every screen that opens.
        $before = $this->calls;
        $this->advice($order);
        $this->advice($order);
        $this->assertSame($before, $this->calls);
        // The order is not affected: the fixed alert comes at its time.
        $this->travel(20)->minutes();
        $this->travel(1)->seconds();
        $this->sweep();
        $this->assertSame(['driver_required'], $this->alerts($order));

        // It works again: the advice returns by itself.
        $this->mode = 'ok';
        Driver::query()->update(['last_location_at' => now()]);
        $this->assertTrue($this->advice($order)['available']);
    }

    public function test_old_positions_no_drivers_and_the_switch_are_said_as_they_are(): void
    {
        $order = $this->preparing(30);
        $this->assertSame('no_driver', $this->advice($order)['reason']);
        $driver = $this->driverAt(33.51, 36.31, 300, minutesOld: 60);
        $a = $this->advice($order);
        $this->assertSame('no_fresh_location', $a['reason']);
        $this->assertSame([$driver->id, false, null], [$a['candidates'][0]['driver_id'], $a['candidates'][0]['location_fresh'], $a['candidates'][0]['travel_minutes']]);
        $this->assertSame(0, $this->calls, 'no request without a usable position');
        $driver->forceFill(['last_location_at' => now()])->save();
        $this->settings(['fulfilment.smart_dispatch' => false]);
        $this->assertSame('disabled', $this->advice($order)['reason']);
        $this->assertSame(0, $this->calls);
    }

    public function test_one_bounded_and_cached_request_serves_all_candidates(): void
    {
        foreach (range(1, 14) as $i) {
            $this->driverAt(33.5 + $i / 100, 36.3, $i * 60);
        }
        $order = $this->preparing(45);
        $this->assertSame(1, $this->calls);
        $a = $this->advice($order);
        $this->assertCount(DispatchAdvisor::MAX_CANDIDATES, $a['candidates']);
        $this->assertSame(1, $this->calls, 'the same positions are answered from the cache');
        Http::assertSent(fn (Request $r) => substr_count(urldecode($r->url()), ',') === DispatchAdvisor::MAX_CANDIDATES + 1 && $r->body() === '');
    }

    public function test_the_assigned_drivers_arrival_is_estimated_and_ends_with_the_arrival(): void
    {
        $driver = $this->driverAt(33.51, 36.31, 420);
        $order = $this->preparing(30);
        $this->assign($order, $driver);
        $estimate = $this->f($order)->dispatch_estimate;
        $this->assertSame(['arrival', true, 420, $driver->id], [$estimate['kind'], $estimate['available'], $estimate['travel_seconds'], $estimate['driver_id']]);
        $this->assertNull($this->f($order)->recommended_dispatch_at, 'no dispatch advice once somebody is on the way');

        $this->driverApi($driver)->postJson("/api/v1/driver/orders/{$order->id}/arrived-at-store")->assertOk();
        $before = $this->calls;
        $this->travel(6)->minutes();
        $this->sweep();
        $this->assertSame($before, $this->calls, 'no more estimates after the arrival');

        // Another driver: the old estimate does not survive.
        $other = $this->preparing(30);
        $this->assign($other, $this->driverAt(33.52, 36.32, null));
        $estimate = $this->f($other)->dispatch_estimate;
        $this->assertSame([false, 'routing_unavailable', null], [$estimate['available'], $estimate['reason'], $estimate['arrival_at']]);
    }
}
