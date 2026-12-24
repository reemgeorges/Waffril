<?php

namespace App\Services\Driver;

use App\Services\Functional\Geo\GeoService;

/**
 * WAFFRLI (2026-12-24, phase 6) — turns one driver's consecutive GPS readings into travelled metres.
 *
 * Two references are kept, because they answer different questions:
 *  - `last`:   the last usable reading (continuity: gap, speed, trip and orders at that moment);
 *  - `anchor`: the last ACCEPTED movement position (how far the driver really went since then).
 * A step shorter than the noise of its two readings adds nothing and does NOT move the anchor, so slow
 * continuous movement adds up until it is certain, while a parked driver stays around the same anchor.
 * (Before, every reading replaced the only baseline and each short step was lost for good.)
 *
 * The first step after a standstill is held until the next reading confirms it: a reading that comes
 * back to the anchor was a GPS spike. Totals therefore only ever grow; nothing is subtracted.
 *
 * Pure and deterministic. The figures behind every constant are in docs/waffrli/driver-gps-accuracy.md.
 */
final class MovementTracker
{
    /** Reported accuracy is a 68% radius; two parked readings are further apart than twice their combined radius ~1% of the time. */
    public const NOISE_FACTOR = 2.0;

    /**
     * A driver already moving needs less proof. With the standstill factor, turning streets at 20-30 m accuracy
     * lost about 30% of the road; with 1.0, stop-and-go traffic was over-counted. This is the balance of the two.
     */
    public const MOVING_FACTOR = 1.25;

    public const MIN_STEP_M = 5.0;

    /** Within one trip a longer gap is bridged by its straight line, which is never longer than the road driven. */
    public const MAX_BRIDGE_SECONDS = 300;

    /**
     * @param  ?array  $track  the state returned by the previous call, null for a new baseline
     * @param  array{lat: float, lng: float, acc: float, at: float, trip: ?string, day: string, idle: bool, orders: array}  $fix
     * @return array{track: ?array, measured: bool, gap: bool, seconds: float, credits: list<array{meters: int, from: array, to: array}>}
     */
    public static function advance(?array $track, array $fix): array
    {
        if ($fix['acc'] <= 0 || $fix['acc'] > MovementMath::MAX_ACCURACY_M) {
            return self::result($track, gap: true); // too inaccurate to measure; both references stay
        }
        if ($track === null) {
            return self::result(self::baseline($fix), gap: true);
        }
        $last = $track['last'];
        $seconds = $fix['at'] - $last['at'];
        if ($seconds <= 0) {
            return self::result($track, gap: true);
        }
        $sameTrip = $fix['trip'] === $last['trip'];
        if ($seconds > ($sameTrip ? self::MAX_BRIDGE_SECONDS : MovementMath::MAX_GAP_SECONDS)) {
            return self::result(self::baseline($fix), gap: true);
        }
        if (self::meters($last, $fix) / $seconds > MovementMath::MAX_SPEED_MPS) {
            // One impossible jump is ignored; a second in a row means the driver really is elsewhere.
            return self::result($track['jumps'] > 0 ? self::baseline($fix) : ['jumps' => 1] + $track, gap: true);
        }

        $credits = [];
        $anchor = $track['anchor'];
        $resting = $track['resting'];
        $held = $track['held'];
        if ($held !== null && self::isNoise($anchor, $fix)) {
            $held = null; // back where it was parked: the held step was a spike
        } else {
            if ($held !== null) {
                $credits[] = ['meters' => $held['meters'], 'from' => $held['from'], 'to' => $last];
                $anchor = $last; // the held step ended at the previous reading
                [$held, $resting] = [null, false];
            }
            if (! $sameTrip) {
                $anchor = $last; // movement of the previous trip (or part) never reaches the next one
            }
        }

        if (self::isNoise($anchor, $fix, $resting ? self::NOISE_FACTOR : self::MOVING_FACTOR)) {
            $resting = true;
        } elseif ($resting) {
            $held = ['meters' => (int) round(self::meters($anchor, $fix)), 'from' => $last];
        } else {
            $credits[] = ['meters' => (int) round(self::meters($anchor, $fix)), 'from' => $last, 'to' => $fix];
            $anchor = $fix;
        }

        return self::result(
            ['anchor' => $anchor, 'last' => $fix, 'held' => $held, 'resting' => $resting, 'jumps' => 0],
            measured: true, gap: $seconds > MovementMath::MAX_GAP_SECONDS, seconds: $seconds, credits: $credits,
        );
    }

    /** A new reference point: no distance is counted to reach it. */
    public static function baseline(array $fix): array
    {
        return ['anchor' => $fix, 'last' => $fix, 'held' => null, 'resting' => false, 'jumps' => 0];
    }

    private static function isNoise(array $a, array $b, float $factor = self::NOISE_FACTOR): bool
    {
        return self::meters($a, $b) <= max(self::MIN_STEP_M, $factor * hypot($a['acc'], $b['acc']));
    }

    private static function meters(array $a, array $b): float
    {
        return GeoService::distanceInMeters($a['lat'], $a['lng'], $b['lat'], $b['lng']);
    }

    private static function result(?array $track, bool $measured = false, bool $gap = false, float $seconds = 0, array $credits = []): array
    {
        return compact('track', 'measured', 'gap', 'seconds', 'credits');
    }
}
