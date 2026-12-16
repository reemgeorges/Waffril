<?php

namespace App\Services\Maps;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * WAFFRLI (2026-12-16) — road routes for the admin operations map.
 *
 * Server side only, so no routing credential ever reaches a browser. The
 * provider is an OSRM-compatible HTTP service (config waffrli.routing):
 * `driver=osrm` with `osrm_url` (self-hosted OSRM, or a hosted OSRM-API
 * service). `driver=none` (the default) draws no road route.
 *
 * - Results are cached. The origin is snapped to a grid (~110 m at 3
 *   decimals), so GPS updates of a driver standing or crawling reuse the
 *   cached route; a new request happens only when the driver really moved,
 *   or when the destination changes.
 * - Distance and duration come ONLY from the provider. When the provider is
 *   off or fails, the result is a straight line marked `approximate`, with
 *   the straight-line distance and NO travel time (never invented).
 */
class RoutePlanner
{
    /**
     * @param  array{0: float, 1: float}  $from  [lat, lng]
     * @param  array{0: float, 1: float}  $to  [lat, lng]
     * @return array{source: string, approximate: bool, points: list<array{0: float, 1: float}>, distance_m: ?int, duration_s: ?int}
     */
    public function plan(array $from, array $to): array
    {
        $driver = (string) config('waffrli.routing.driver', 'none');
        if ($driver === 'osrm' && filled(config('waffrli.routing.osrm_url'))) {
            $grid = max(2, min(5, (int) config('waffrli.routing.origin_precision', 3)));
            $origin = [round($from[0], $grid), round($from[1], $grid)];
            $dest = [round($to[0], 5), round($to[1], 5)];
            $key = 'waffrli:route:osrm:'.md5(json_encode([$origin, $dest]));

            // Only successful routes are cached; a failure is retried on the next real recalculation.
            $route = Cache::get($key);
            if ($route === null) {
                $route = $this->osrm($origin, $dest);
                if ($route !== null) {
                    Cache::put($key, $route, max(60, (int) config('waffrli.routing.cache_seconds', 900)));
                }
            }
            if ($route !== null) {
                return $route;
            }
        }

        return $this->straight($from, $to);
    }

    /** @return array{source: string, approximate: bool, points: list<array{0: float, 1: float}>, distance_m: ?int, duration_s: ?int}|null */
    protected function osrm(array $from, array $to): ?array
    {
        $base = rtrim((string) config('waffrli.routing.osrm_url'), '/');
        $profile = preg_replace('/[^a-z_-]/', '', (string) config('waffrli.routing.profile', 'driving')) ?: 'driving';
        // OSRM takes lng,lat.
        $coords = sprintf('%.6F,%.6F;%.6F,%.6F', $from[1], $from[0], $to[1], $to[0]);

        try {
            $response = Http::timeout(max(1, (int) config('waffrli.routing.timeout_seconds', 4)))
                ->acceptJson()
                ->get("{$base}/route/v1/{$profile}/{$coords}", ['overview' => 'full', 'geometries' => 'geojson', 'alternatives' => 'false', 'steps' => 'false']);
            $route = $response->successful() ? $response->json('routes.0') : null;
            $line = is_array($route) ? ($route['geometry']['coordinates'] ?? null) : null;
            if (! is_array($line) || count($line) < 2 || $response->json('code') !== 'Ok') {
                Log::warning('routing.failed', ['status' => $response->status(), 'code' => $response->json('code')]);

                return null;
            }
            $points = [];
            foreach ($line as $pair) {
                if (is_array($pair) && isset($pair[0], $pair[1]) && is_numeric($pair[0]) && is_numeric($pair[1])) {
                    $points[] = [round((float) $pair[1], 6), round((float) $pair[0], 6)];
                }
            }
            if (count($points) < 2) {
                return null;
            }

            return [
                'source' => 'osrm',
                'approximate' => false,
                'points' => $points,
                'distance_m' => isset($route['distance']) && is_numeric($route['distance']) ? (int) round((float) $route['distance']) : null,
                'duration_s' => isset($route['duration']) && is_numeric($route['duration']) ? (int) round((float) $route['duration']) : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('routing.failed', ['error' => class_basename($e)]);

            return null;
        }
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
