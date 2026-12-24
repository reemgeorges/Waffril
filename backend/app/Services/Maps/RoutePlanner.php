<?php

namespace App\Services\Maps;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WAFFRLI (2026-12-16; driver navigation 2026-12-17) — road routes for the
 * admin operations map AND the driver app (one engine, one cache, so the
 * same origin and destination give the same route, distance and duration
 * on both).
 *
 * Server side only, so no routing credential and no internal router port
 * ever reaches a browser or a phone. The provider is an OSRM-compatible HTTP
 * service (config waffrli.routing): `driver=osrm` with `osrm_url` (the
 * self-hosted Syria OSRM on the internal Docker network,
 * http://waffrli-osrm:5000). `driver=none` (the default) draws no road route.
 *
 * - Successful results are cached. The origin is snapped to a grid
 *   (origin_precision decimals; 4 ≈ 11 m), so repeated requests from the same
 *   place reuse the cached route; a failure is never cached.
 * - Distance and duration come ONLY from the provider and are free-flow
 *   estimates (no live traffic). When the provider is off or fails, plan()
 *   returns a straight line marked `approximate` with the straight-line
 *   distance and NO travel time; road() returns null instead (callers that
 *   must never show a straight line as a road, such as driver navigation).
 * - `$detailed` adds turn-by-turn steps and per-segment distance/duration
 *   annotations (route progress and remaining-time calculations).
 */
class RoutePlanner
{
    /**
     * Road route when available, otherwise a flagged straight line.
     *
     * @param  array{0: float, 1: float}  $from  [lat, lng]
     * @param  array{0: float, 1: float}  $to  [lat, lng]
     * @return array<string, mixed>
     */
    public function plan(array $from, array $to, bool $detailed = false): array
    {
        return $this->road($from, $to, $detailed) ?? $this->straight($from, $to);
    }

    /**
     * Road route from the provider, or null when routing is off or failed.
     *
     * @return array<string, mixed>|null
     */
    public function road(array $from, array $to, bool $detailed = false): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $grid = max(2, min(6, (int) config('waffrli.routing.origin_precision', 4)));
        $origin = [round($from[0], $grid), round($from[1], $grid)];
        $dest = [round($to[0], 5), round($to[1], 5)];
        $key = 'waffrli:route:osrm:'.md5(json_encode([$origin, $dest, $detailed, (string) config('waffrli.routing.profile', 'driving')]));

        $route = Cache::get($key);
        if ($route === null) {
            $route = $this->osrm($origin, $dest, $detailed);
            if ($route !== null) {
                Cache::put($key, $route, max(60, (int) config('waffrli.routing.cache_seconds', 900)));
            }
        }

        return $route;
    }

    private const TIMES_DOWN = 'waffrli:route:times-down';

    /**
     * 2026-12-26 (phase 6) — road travel time from several places to ONE
     * destination with a single provider request (OSRM `table`). Used only for
     * operational dispatch advice, never for distances that are paid.
     * Positions are snapped and cached like road(); an origin without a road
     * route is null; the whole result is null when routing is off or failed.
     *
     * @param  array<int|string, array{0: float, 1: float}>  $origins  key => [lat, lng]
     * @param  array{0: float, 1: float}  $to
     * @return array<int|string, ?int>|null key => seconds
     */
    public function travelSeconds(array $origins, array $to): ?array
    {
        if (! $this->enabled() || $origins === []) {
            return null;
        }
        $grid = max(2, min(6, (int) config('waffrli.routing.origin_precision', 4)));
        $dest = [round($to[0], 5), round($to[1], 5)];
        $profile = preg_replace('/[^a-z_-]/', '', (string) config('waffrli.routing.profile', 'driving')) ?: 'driving';
        $snapped = array_map(fn (array $o) => [round($o[0], $grid), round($o[1], $grid)], $origins);
        $cacheKey = fn (array $o) => 'waffrli:route:time:'.md5(json_encode([$o, $dest, $profile]));

        $result = [];
        $missing = [];
        foreach ($snapped as $key => $origin) {
            $cached = Cache::get($cacheKey($origin));
            is_int($cached) ? $result[$key] = $cached : $missing[$key] = $origin;
        }
        if ($missing === []) {
            return $result;
        }

        // A router that just failed is not asked again for a moment (advice is rendered in dialogs).
        if (Cache::has(self::TIMES_DOWN)) {
            return null;
        }

        // Destination first, then the origins: durations come back as one column.
        $coords = implode(';', array_map(fn (array $p) => sprintf('%.6F,%.6F', $p[1], $p[0]), [$dest, ...array_values($missing)]));
        try {
            $response = Http::timeout(max(1, (int) config('waffrli.routing.timeout_seconds', 4)))->acceptJson()
                ->get(rtrim((string) config('waffrli.routing.osrm_url'), '/')."/table/v1/{$profile}/{$coords}", [
                    'destinations' => '0', 'sources' => implode(';', range(1, count($missing))), 'annotations' => 'duration',
                ]);
            $rows = $response->successful() && $response->json('code') === 'Ok' ? $response->json('durations') : null;
            if (! is_array($rows) || count($rows) !== count($missing)) {
                Log::warning('routing.failed', ['service' => 'table', 'status' => $response->status(), 'code' => $response->json('code')]);
                Cache::put(self::TIMES_DOWN, true, 30);

                return null;
            }
        } catch (\Throwable $e) {
            Log::warning('routing.failed', ['service' => 'table', 'error' => class_basename($e)]);
            Cache::put(self::TIMES_DOWN, true, 30);

            return null;
        }
        foreach (array_keys($missing) as $i => $key) {
            $seconds = $rows[$i][0] ?? null;
            $result[$key] = is_numeric($seconds) ? (int) round((float) $seconds) : null;
            if ($result[$key] !== null) {
                Cache::put($cacheKey($missing[$key]), $result[$key], max(60, (int) config('waffrli.routing.cache_seconds', 900)));
            }
        }

        return $result;
    }

    public function enabled(): bool
    {
        return config('waffrli.routing.driver') === 'osrm' && filled(config('waffrli.routing.osrm_url'));
    }

    /** @return array<string, mixed>|null */
    protected function osrm(array $from, array $to, bool $detailed): ?array
    {
        $base = rtrim((string) config('waffrli.routing.osrm_url'), '/');
        $profile = preg_replace('/[^a-z_-]/', '', (string) config('waffrli.routing.profile', 'driving')) ?: 'driving';
        // OSRM takes lng,lat.
        $coords = sprintf('%.6F,%.6F;%.6F,%.6F', $from[1], $from[0], $to[1], $to[0]);
        $query = ['overview' => 'full', 'geometries' => 'geojson', 'alternatives' => 'false', 'steps' => $detailed ? 'true' : 'false'];
        if ($detailed) {
            $query['annotations'] = 'distance,duration';
        }

        try {
            $response = Http::timeout(max(1, (int) config('waffrli.routing.timeout_seconds', 4)))
                ->acceptJson()
                ->get("{$base}/route/v1/{$profile}/{$coords}", $query);
            $route = $response->successful() ? $response->json('routes.0') : null;
            $line = is_array($route) ? ($route['geometry']['coordinates'] ?? null) : null;
            if (! is_array($line) || count($line) < 2 || $response->json('code') !== 'Ok') {
                Log::warning('routing.failed', ['status' => $response->status(), 'code' => $response->json('code')]);

                return null;
            }
            $points = $this->points($line);
            if (count($points) < 2) {
                return null;
            }

            $result = [
                'source' => 'osrm',
                'approximate' => false,
                'points' => $points,
                'distance_m' => isset($route['distance']) && is_numeric($route['distance']) ? (int) round((float) $route['distance']) : null,
                'duration_s' => isset($route['duration']) && is_numeric($route['duration']) ? (int) round((float) $route['duration']) : null,
            ];
            if ($detailed) {
                $result['steps'] = $this->steps($route['legs'] ?? []);
                $result['annotations'] = $this->annotations($route['legs'] ?? [], count($points));
            }

            return $result;
        } catch (\Throwable $e) {
            Log::warning('routing.failed', ['error' => class_basename($e)]);

            return null;
        }
    }

    /** @return list<array{0: float, 1: float}> [lat, lng] */
    protected function points(array $line): array
    {
        $points = [];
        foreach ($line as $pair) {
            if (is_array($pair) && isset($pair[0], $pair[1]) && is_numeric($pair[0]) && is_numeric($pair[1])
                && abs((float) $pair[1]) <= 90 && abs((float) $pair[0]) <= 180) {
                $points[] = [round((float) $pair[1], 6), round((float) $pair[0], 6)];
            }
        }

        return $points;
    }

    /** @return list<array<string, mixed>> turn-by-turn steps (structured; the app localises the text) */
    protected function steps(array $legs): array
    {
        $steps = [];
        foreach ($legs as $leg) {
            foreach (($leg['steps'] ?? []) as $step) {
                $m = is_array($step['maneuver'] ?? null) ? $step['maneuver'] : [];
                $loc = $m['location'] ?? null;
                $steps[] = [
                    'type' => is_string($m['type'] ?? null) ? $m['type'] : 'continue',
                    'modifier' => is_string($m['modifier'] ?? null) ? $m['modifier'] : null,
                    'name' => is_string($step['name'] ?? null) && $step['name'] !== '' ? $step['name'] : null,
                    'exit' => is_numeric($m['exit'] ?? null) ? (int) $m['exit'] : null,
                    'bearing_after' => is_numeric($m['bearing_after'] ?? null) ? (int) $m['bearing_after'] : null,
                    'location' => is_array($loc) && isset($loc[0], $loc[1]) && is_numeric($loc[0]) && is_numeric($loc[1]) ? [round((float) $loc[1], 6), round((float) $loc[0], 6)] : null,
                    'distance_m' => is_numeric($step['distance'] ?? null) ? round((float) $step['distance'], 1) : null,
                    'duration_s' => is_numeric($step['duration'] ?? null) ? round((float) $step['duration'], 1) : null,
                ];
            }
        }

        return $steps;
    }

    /**
     * Per-segment distance (m) and duration (s) between consecutive geometry
     * points, so the app can compute remaining distance and time from route
     * progress instead of scaling the total.
     *
     * @return array{distance: list<float>, duration: list<float>}|null
     */
    protected function annotations(array $legs, int $pointCount): ?array
    {
        $distance = [];
        $duration = [];
        foreach ($legs as $leg) {
            $a = $leg['annotation'] ?? [];
            foreach (($a['distance'] ?? []) as $v) {
                $distance[] = is_numeric($v) ? round((float) $v, 1) : 0.0;
            }
            foreach (($a['duration'] ?? []) as $v) {
                $duration[] = is_numeric($v) ? round((float) $v, 1) : 0.0;
            }
        }
        // One value per segment; anything else is unusable (malformed answer).
        if (count($distance) !== $pointCount - 1 || count($duration) !== $pointCount - 1) {
            return null;
        }

        return ['distance' => $distance, 'duration' => $duration];
    }

    /** Straight line, clearly approximate: straight-line distance only, never a travel time. */
    public function straight(array $from, array $to): array
    {
        return [
            'source' => 'straight_line',
            'approximate' => true,
            'points' => [[(float) $from[0], (float) $from[1]], [(float) $to[0], (float) $to[1]]],
            'distance_m' => (int) round(self::haversine($from, $to)),
            'duration_s' => null,
        ];
    }

    public static function haversine(array $a, array $b): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($b[0] - $a[0]);
        $dLng = deg2rad($b[1] - $a[1]);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($h)));
    }
}
