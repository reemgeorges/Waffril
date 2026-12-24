<?php

namespace Tests\Support;

use App\Services\Driver\MovementMath;
use App\Services\Driver\MovementTracker;
use App\Services\Functional\Geo\GeoService;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * WAFFRLI phase 6 — SYNTHETIC GPS drives with a known true distance, reproducible from a seed.
 * They compare algorithms on identical input; they do not replace a drive with a real phone.
 *
 * Noise: `white` = independent per reading, `correlated` = slow drift (90 s), `mixed` = 20% / 80%.
 * The reported accuracy is the 68% radius, as Android defines it; one reading every ~12 s (±1 s).
 */
final class GpsSimulation
{
    public const NOISES = ['white', 'correlated', 'mixed'];

    /** Constant reported accuracies (m), then a phone whose accuracy wanders between 5 and 65 m. */
    public const ACCURACIES = [3, 5, 8, 10, 15, 20, 25, 30, 50, 75, 100, 'varying'];

    private const VARYING = [5, 8, 15, 25, 40, 65];

    private const ORIGIN = [33.5, 36.3];

    private const M_PER_DEGREE = 111194.92664; // on GeoService's sphere (6,371 km)

    /** name => [legs [[seconds, m/s], …], metres between turns (0 = straight), options] */
    public static function scenarios(): array
    {
        $repeat = fn (int $times, array ...$legs) => array_merge(...array_fill(0, $times, $legs));

        return [
            'parked 15 min' => [[[900, 0]], 0, []],
            'parked 1 h' => [[[3600, 0]], 0, []],
            'parked 4 h' => [[[14400, 0]], 0, []],
            'walk 4.68 km' => [[[3600, 1.3]], 250, []],
            'slow motorcycle' => [[[1200, 3.0]], 250, []],
            'normal motorcycle' => [[[900, 9.0]], 350, []],
            'city with lights' => [$repeat(12, [60, 10.0], [25, 0]), 400, []],
            'highway' => [[[900, 25.0]], 4000, []],
            'congestion' => [$repeat(40, [15, 2.5], [20, 0]), 400, []],
            'frequent stops' => [$repeat(20, [40, 7.0], [60, 0]), 300, []],
            'short delivery 600 m' => [[[60, 0], [100, 6.0], [120, 0]], 200, []],
            'long delivery 20 km' => [$repeat(20, [100, 10.0], [15, 0]), 600, []],
            'narrow streets' => [[[900, 6.0]], 90, ['multipath' => 1.5]],
            'GPS loss 3 x 60 s' => [[[900, 9.0]], 350, ['lost' => [[200, 260], [450, 510], [700, 760]]]],
            'tunnel 150 s' => [[[900, 9.0]], 350, ['lost' => [[400, 550]]]],
            'network out 4 min' => [[[900, 9.0]], 350, ['offline' => [[300, 540]]]],
            'uploads 30 s late' => [[[900, 9.0]], 350, ['delay' => 30]],
            'out of order 10%' => [[[900, 9.0]], 350, ['swap' => 0.10]],
            'duplicates 10%' => [[[900, 9.0]], 350, ['duplicate' => 0.10]],
            'repeated locations' => [[[900, 9.0]], 350, ['frozen' => 0.20]],
            'jumps 2%, driving' => [[[900, 9.0]], 350, ['jump' => 0.02]],
            'jumps 2%, parked 1 h' => [[[3600, 0]], 0, ['jump' => 0.02]],
        ];
    }

    /**
     * @return array{truth: float, readings: list<array{id: int, at: float, arrives: float, lat: float, lng: float, acc: float}>} in arrival order
     */
    public static function drive(string $scenario, int|string $accuracy, string $noise, int $seed): array
    {
        [$legs, $turn, $options] = self::scenarios()[$scenario];
        $random = new Randomizer(new Mt19937(crc32("$scenario|$accuracy|$noise|$seed")));
        [$path, $truth] = self::path($legs, $turn, $random);

        $keep = exp(-12 / 90);
        [$white, $slow] = ['white' => [1, 0], 'correlated' => [0, 1], 'mixed' => [sqrt(0.2), sqrt(0.8)]][$noise];
        [$driftX, $driftY] = [self::normal($random), self::normal($random)];
        $level = $random->getInt(0, count(self::VARYING) - 1);
        $readings = [];
        $previous = null;
        for ($t = 0.0; $t < count($path); $t += 12 + $random->getFloat(-1, 1)) {
            $level = max(0, min(count(self::VARYING) - 1, $level + $random->getInt(-1, 1)));
            $reported = max(1, round(($accuracy === 'varying' ? self::VARYING[$level] : $accuracy) * $random->getFloat(0.85, 1.15), 1));
            $sigma = $reported / 1.515 * ($options['multipath'] ?? 1);
            $x = $path[(int) $t][0] + $sigma * ($white * self::normal($random) + $slow * $driftX);
            $y = $path[(int) $t][1] + $sigma * ($white * self::normal($random) + $slow * $driftY);
            $driftX = $keep * $driftX + sqrt(1 - $keep ** 2) * self::normal($random);
            $driftY = $keep * $driftY + sqrt(1 - $keep ** 2) * self::normal($random);
            if (self::chance($random, $options['jump'] ?? 0)) {
                [$angle, $length] = [$random->getFloat(0, 2 * M_PI), $random->getFloat(60, 300)];
                [$x, $y] = [$x + $length * cos($angle), $y + $length * sin($angle)];
            }
            if ($previous !== null && self::chance($random, $options['frozen'] ?? 0)) {
                [$x, $y] = $previous; // the phone repeats its cached position with a new time
            }
            $previous = [$x, $y];
            if (self::within($options['lost'] ?? [], $t)) {
                continue;
            }
            $arrives = $t + ($options['delay'] ?? 0);
            foreach ($options['offline'] ?? [] as [$from, $to]) {
                $arrives = $t >= $from && $t < $to ? $to : $arrives; // queued on the phone, sent when back online
            }
            $reading = [
                'id' => count($readings), 'at' => round($t, 3), 'arrives' => $arrives, 'acc' => $reported,
                'lat' => round(self::ORIGIN[0] + $y / self::M_PER_DEGREE, 7),
                'lng' => round(self::ORIGIN[1] + $x / (self::M_PER_DEGREE * cos(deg2rad(self::ORIGIN[0]))), 7),
            ];
            $readings[] = $reading;
            if (self::chance($random, $options['duplicate'] ?? 0)) {
                $readings[] = $reading;
            }
        }
        usort($readings, fn ($a, $b) => $a['arrives'] <=> $b['arrives']); // stable
        for ($i = 1; $i < count($readings); $i++) {
            if (self::chance($random, $options['swap'] ?? 0)) {
                [$readings[$i - 1], $readings[$i]] = [$readings[$i], $readings[$i - 1]];
                $i++;
            }
        }

        return ['truth' => $truth, 'readings' => $readings];
    }

    /** What DriverMovementService accepts: no duplicate, never backwards, at most 45 s old. */
    public static function accepted(array $readings): array
    {
        $last = null;

        return array_values(array_filter($readings, function (array $r) use (&$last): bool {
            if (($last !== null && $r['at'] <= $last) || $r['arrives'] - $r['at'] > 45) {
                return false;
            }
            $last = $r['at'];

            return true;
        }));
    }

    /** The production tracker. @return array{meters: int, counted: int, ignored: int, unmeasured: int} */
    public static function current(array $accepted): array
    {
        $track = null;
        $out = ['meters' => 0, 'counted' => 0, 'ignored' => 0, 'unmeasured' => 0];
        foreach ($accepted as $r) {
            $move = MovementTracker::advance($track, ['lat' => $r['lat'], 'lng' => $r['lng'], 'acc' => $r['acc'], 'at' => $r['at'], 'trip' => null, 'day' => '', 'idle' => true, 'orders' => []]);
            $track = $move['track'];
            $out['meters'] += array_sum(array_column($move['credits'], 'meters'));
            $out[$move['credits'] !== [] ? 'counted' : ($move['measured'] ? 'ignored' : 'unmeasured')]++;
        }

        return $out;
    }

    /** The rule used until phase 5 (one baseline replaced by every reading), kept only to compare with. */
    public static function previous(array $accepted): array
    {
        $base = null;
        $out = ['meters' => 0, 'counted' => 0, 'ignored' => 0, 'unmeasured' => 0];
        foreach ($accepted as $r) {
            $meters = null;
            if ($base !== null && max($base['acc'], $r['acc']) <= MovementMath::MAX_ACCURACY_M && $r['at'] - $base['at'] <= 90) {
                $distance = GeoService::distanceInMeters($base['lat'], $base['lng'], $r['lat'], $r['lng']);
                $meters = $distance / ($r['at'] - $base['at']) > MovementMath::MAX_SPEED_MPS ? null : ($distance <= max(5, $base['acc'], $r['acc']) ? 0 : (int) round($distance));
            }
            $base = $r;
            $out['meters'] += (int) $meters;
            $out[$meters === null ? 'unmeasured' : ($meters > 0 ? 'counted' : 'ignored')]++;
        }

        return $out;
    }

    /** Points per second along a road that turns 90° left or right about every $turn metres. */
    private static function path(array $legs, float $turn, Randomizer $random): array
    {
        $x = $y = $heading = $driven = 0.0;
        $next = $turn;
        $points = [[0.0, 0.0]];
        foreach ($legs as [$seconds, $speed]) {
            for ($i = 0; $i < $seconds; $i++) {
                $left = (float) $speed;
                while ($turn > 0 && $driven + $left >= $next) {
                    $step = $next - $driven;
                    [$x, $y, $driven, $left] = [$x + $step * cos($heading), $y + $step * sin($heading), $next, $left - $step];
                    $heading += ($random->getInt(0, 1) ? 1 : -1) * M_PI / 2;
                    $next += $turn * $random->getFloat(0.6, 1.4);
                }
                [$x, $y, $driven] = [$x + $left * cos($heading), $y + $left * sin($heading), $driven + $left];
                $points[] = [$x, $y];
            }
        }

        return [$points, $driven];
    }

    private static function normal(Randomizer $random): float
    {
        return sqrt(-2 * log(max(1e-12, $random->getFloat(0, 1)))) * cos(2 * M_PI * $random->getFloat(0, 1));
    }

    private static function chance(Randomizer $random, float $probability): bool
    {
        return $probability > 0 && $random->getFloat(0, 1) < $probability;
    }

    private static function within(array $windows, float $t): bool
    {
        foreach ($windows as [$from, $to]) {
            if ($t >= $from && $t < $to) {
                return true;
            }
        }

        return false;
    }
}
