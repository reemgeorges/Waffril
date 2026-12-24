<?php

namespace App\Services\Driver;

/** GPS sampling limits and order attribution; the distance itself is measured by MovementTracker. */
final class MovementMath
{
    public const MAX_ACCURACY_M = 50;

    public const MAX_GAP_SECONDS = 90; // longer = counted as an interruption (see MovementTracker::MAX_BRIDGE_SECONDS)

    public const MAX_SPEED_MPS = 35; // 126 km/h; review with field tests.

    /** Same order AND same assignment AND same phase at both GPS observations. */
    public static function commonOrders(array $before, array $after): array
    {
        return array_filter($after, function ($value, $id) use ($before): bool {
            if (! isset($before[$id])) {
                return false;
            }

            // MySQL JSON objects may return keys in a different order than SQLite.
            // Normalize key order without weakening strict value/type comparison.
            $previous = $before[$id];
            ksort($previous, SORT_STRING);
            ksort($value, SORT_STRING);

            return $previous === $value;
        }, ARRAY_FILTER_USE_BOTH);
    }
}
