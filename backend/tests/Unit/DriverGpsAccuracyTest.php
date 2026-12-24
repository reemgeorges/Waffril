<?php

namespace Tests\Unit;

use App\Services\Driver\MovementTracker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\GpsSimulation;

/**
 * WAFFRLI phase 6 — distance accuracy on synthetic drives (see GpsSimulation).
 *
 * The full comparison behind docs/waffrli/driver-gps-accuracy.md, one process per noise model:
 *   WAFFRLI_GPS_REPORT=/tmp/gps WAFFRLI_GPS_SEEDS=100 vendor/bin/phpunit tests/Unit/DriverGpsAccuracyTest.php --filter 'full_report.*white'
 */
class DriverGpsAccuracyTest extends TestCase
{
    /** One reading as the service passes it. */
    private function fix(float $at, float $metersNorth, float $accuracy = 8, ?string $trip = null): array
    {
        return ['lat' => 33.5 + $metersNorth / 111194.92664, 'lng' => 36.3, 'acc' => $accuracy, 'at' => $at, 'trip' => $trip, 'day' => '2026-12-25', 'idle' => true, 'orders' => []];
    }

    /** @return array{int, list<array>} total metres and the credits */
    private function follow(array $fixes): array
    {
        [$track, $credits] = [null, []];
        foreach ($fixes as $fix) {
            $move = MovementTracker::advance($track, $fix);
            $track = $move['track'];
            array_push($credits, ...$move['credits']);
        }

        return [array_sum(array_column($credits, 'meters')), $credits];
    }

    private function median(string $scenario, int|string $accuracy, string $noise, callable $algorithm, int $seeds = 15): array
    {
        $meters = [];
        for ($seed = 1; $seed <= $seeds; $seed++) {
            $drive = GpsSimulation::drive($scenario, $accuracy, $noise, $seed);
            $meters[] = $algorithm(GpsSimulation::accepted($drive['readings']))['meters'];
        }
        sort($meters);

        return [$meters[intdiv($seeds, 2)], $drive['truth']];
    }

    public static function noises(): array
    {
        return array_combine(GpsSimulation::NOISES, array_map(fn ($n) => [$n], GpsSimulation::NOISES));
    }

    public function test_the_reported_undercount_is_reproduced_with_the_previous_rule(): void
    {
        // 4,680 m on foot, straight, 15.6 m per reading: every step is shorter than a 25 m accuracy.
        $steps = fn (float $accuracy) => array_map(fn ($i) => $this->fix(12 * $i, 15.6 * $i, $accuracy), range(0, 300));
        $this->assertEqualsWithDelta(4680, GpsSimulation::previous($steps(8))['meters'], 125);
        $this->assertSame(0, GpsSimulation::previous($steps(25))['meters']);
        $this->assertEqualsWithDelta(4680, GpsSimulation::current($steps(8))['meters'], 125); // 15.6 m counted as 16 m, as before
        $this->assertEqualsWithDelta(4680, GpsSimulation::current($steps(25))['meters'], 100);
    }

    #[DataProvider('noises')]
    public function test_moving_drivers_are_measured_within_known_limits(string $noise): void
    {
        foreach (['walk 4.68 km' => 0.10, 'slow motorcycle' => 0.12, 'normal motorcycle' => 0.12, 'city with lights' => 0.10, 'highway' => 0.05, 'congestion' => 0.15, 'frequent stops' => 0.12] as $scenario => $limit) {
            foreach ([8, 15, 25] as $accuracy) {
                [$meters, $truth] = $this->median($scenario, $accuracy, $noise, GpsSimulation::current(...));
                $this->assertEqualsWithDelta($truth, $meters, $truth * $limit, "$scenario at $accuracy m, $noise noise");
            }
        }
        // Turning about every 90 m: straight lines between 12 s readings already cut ~15% of the corners.
        [$meters, $truth] = $this->median('narrow streets', 25, $noise, GpsSimulation::current(...));
        $this->assertGreaterThan($truth * 0.78, $meters, "narrow streets, $noise noise");
    }

    #[DataProvider('noises')]
    public function test_a_parked_driver_earns_almost_nothing(string $noise): void
    {
        foreach ([5, 15, 25, 50, 'varying'] as $accuracy) {
            [$meters] = $this->median('parked 1 h', $accuracy, $noise, GpsSimulation::current(...));
            $this->assertLessThanOrEqual(60, $meters, "parked 1 h at $accuracy m, $noise noise");
        }
    }

    public function test_short_steps_add_up_and_a_standstill_does_not(): void
    {
        [$total, $credits] = $this->follow(array_map(fn ($i) => $this->fix(12 * $i, 10 * $i, 10), range(0, 20)));
        $this->assertGreaterThan(150, $total);
        $this->assertLessThanOrEqual(200, $total);
        $this->assertGreaterThan(3, count($credits));
        $this->assertSame(0, $this->follow(array_map(fn ($i) => $this->fix(12 * $i, 12 * ($i % 2), 10), range(0, 200)))[0]);
    }

    public function test_a_spike_after_a_standstill_is_dropped_and_a_real_departure_is_counted_once(): void
    {
        $parked = [$this->fix(0, 0), $this->fix(12, 1)];
        $this->assertSame(0, $this->follow([...$parked, $this->fix(24, 200), $this->fix(36, 2), $this->fix(48, 0)])[0]);
        // Held at 24 s, confirmed at 36 s; the totals never go down in between.
        $this->assertSame(0, $this->follow([...$parked, $this->fix(24, 100)])[0]);
        $this->assertSame(200, $this->follow([...$parked, $this->fix(24, 100), $this->fix(36, 200)])[0]);
        $this->assertSame(100, $this->follow([...$parked, $this->fix(24, 100), $this->fix(36, 101)])[0]);
    }

    public function test_one_impossible_jump_is_ignored_and_a_second_restarts_from_there(): void
    {
        $drive = [$this->fix(0, 0), $this->fix(12, 100), $this->fix(24, 200)];
        $this->assertSame(400, $this->follow([...$drive, $this->fix(36, 5000), $this->fix(48, 400)])[0]);
        $this->assertSame(300, $this->follow([...$drive, $this->fix(36, 5000), $this->fix(48, 5100), $this->fix(60, 5200)])[0]);
    }

    public function test_an_inaccurate_reading_neither_counts_nor_loses_the_reference(): void
    {
        $this->assertSame(300, $this->follow([$this->fix(0, 0), $this->fix(12, 100), $this->fix(24, 900, 60), $this->fix(36, 300)])[0]);
        $this->assertSame(0, $this->follow([$this->fix(0, 0, 75), $this->fix(12, 200, 75), $this->fix(24, 400, 100)])[0]);
    }

    public function test_a_gap_is_bridged_by_its_straight_line_only_up_to_the_limit_and_within_one_trip(): void
    {
        $gap = fn (float $seconds, ?string $after = '1|active|') => $this->follow([$this->fix(0, 0, 8, '1|active|'), $this->fix(12, 100, 8, '1|active|'), $this->fix(12 + $seconds, 1100, 8, $after)])[0];
        $this->assertSame(1100, $gap(300));
        $this->assertSame(100, $gap(301));
        $this->assertSame(1100, $gap(90, '2|active|'));
        $this->assertSame(100, $gap(91, '2|active|'));
        $this->assertSame(100, $this->follow([$this->fix(0, 0), $this->fix(12, 100), $this->fix(12, 200), $this->fix(5, 300)])[0]); // no time passed / backwards
    }

    public function test_slow_movement_before_a_trip_change_is_not_carried_into_the_next_trip(): void
    {
        // 60 m crept during trip 1 (below the 71 m noise of 25 m readings), then 100 m driven in trip 2.
        $fixes = [...array_map(fn ($i) => $this->fix(12 * $i, 15 * $i, 25, '1|active|'), range(0, 4)), $this->fix(60, 160, 25, '2|active|'), $this->fix(72, 260, 25, '2|active|')];
        [, $credits] = $this->follow($fixes);
        $this->assertSame([100, 100], array_column($credits, 'meters'));
        $this->assertSame(['2|active|', '2|active|'], array_map(fn ($c) => $c['to']['trip'], $credits));
        // A departure held at the end of trip 1 stays in trip 1 although trip 2 confirms it.
        [, $credits] = $this->follow([$this->fix(0, 0, 8, '1|active|'), $this->fix(12, 1, 8, '1|active|'), $this->fix(24, 101, 8, '1|active|'), $this->fix(36, 201, 8, '2|active|')]);
        $this->assertSame([[101, '1|active|'], [100, '2|active|']], array_map(fn ($c) => [$c['meters'], $c['to']['trip']], $credits));
    }

    public function test_the_same_seed_gives_the_same_drive(): void
    {
        $this->assertSame(GpsSimulation::drive('city with lights', 25, 'mixed', 7), GpsSimulation::drive('city with lights', 25, 'mixed', 7));
        $this->assertNotSame(GpsSimulation::drive('city with lights', 25, 'mixed', 7), GpsSimulation::drive('city with lights', 25, 'mixed', 8));
    }

    #[DataProvider('noises')]
    public function test_full_report(string $noise): void
    {
        $out = getenv('WAFFRLI_GPS_REPORT');
        if (! $out) {
            $this->markTestSkipped('Set WAFFRLI_GPS_REPORT to a path prefix to write the full comparison.');
        }
        $seeds = (int) (getenv('WAFFRLI_GPS_SEEDS') ?: 100);
        $rows = [];
        foreach (array_keys(GpsSimulation::scenarios()) as $scenario) {
            foreach (GpsSimulation::ACCURACIES as $accuracy) {
                $runs = [];
                for ($seed = 1; $seed <= $seeds; $seed++) {
                    $drive = GpsSimulation::drive($scenario, $accuracy, $noise, $seed);
                    $accepted = GpsSimulation::accepted($drive['readings']);
                    foreach (['previous' => GpsSimulation::previous(...), 'current' => GpsSimulation::current(...)] as $name => $algorithm) {
                        $runs[$name][] = $algorithm($accepted) + ['sent' => count($drive['readings']), 'refused' => count($drive['readings']) - count($accepted)];
                    }
                }
                $row = compact('scenario', 'accuracy', 'noise', 'seeds') + ['truth' => (int) round($drive['truth'])];
                foreach ($runs as $name => $list) {
                    $meters = array_column($list, 'meters');
                    $errors = array_map(fn ($m) => (int) abs(round($m - $drive['truth'])), $meters);
                    sort($meters);
                    sort($errors);
                    $row[$name] = ['median' => $meters[intdiv($seeds, 2)], 'error_median' => $errors[intdiv($seeds, 2)], 'error_p95' => $errors[(int) ceil(0.95 * $seeds) - 1], 'error_worst' => end($errors)]
                        + array_map(fn ($key) => round(array_sum(array_column($list, $key)) / $seeds, 1), array_combine($k = ['sent', 'refused', 'counted', 'ignored', 'unmeasured'], $k));
                }
                $rows[] = $row;
            }
        }
        file_put_contents("$out-$noise.json", json_encode($rows, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->assertCount(count(GpsSimulation::scenarios()) * count(GpsSimulation::ACCURACIES), $rows);
    }
}
