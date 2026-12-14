<?php

namespace App\Support\Catalog;

use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI (2026-12-14) — customer store display order.
 *
 * 1. Stores with sort_order > 0 come first, ascending (fixed positions).
 * 2. Stores with sort_order 0 / NULL follow:
 *    - with a `sort_seed`: in a pseudo-random order derived from the seed;
 *    - without one: by branch id (stable, the order before seeds existed).
 *
 * The seeded order is a keyed permutation computed in SQL, not ORDER BY
 * RAND(): key = (store_id * M + C) mod P with P = 2^31 - 1 (prime) and M, C
 * derived from the seed. Since 0 < M < P and P is prime, distinct store ids
 * get distinct keys (for ids < P), so the order is total, deterministic for a
 * seed (stable across pages: no duplicates, no gaps) and differs between
 * seeds. Plain integer arithmetic (largest product < 2^63) works the same on
 * MySQL and SQLite and costs one expression per row, no temp random column.
 */
final class StoreDisplayOrder
{
    public const PRIME = 2147483647;

    /** Accepted seed: what the app sends (an integer or a short token). */
    public const SEED_RULE = ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'];

    /** @return array{0: int, 1: int}|null [multiplier, offset] for the seed, null without one */
    public static function keys(?string $seed): ?array
    {
        if ($seed === null || $seed === '') {
            return null;
        }
        $hash = hash('sha256', 'waffrli-store-order:'.$seed);
        $multiplier = (int) (hexdec(substr($hash, 0, 8)) % (self::PRIME - 1)) + 1;   // 1 .. P-1
        $offset = (int) (hexdec(substr($hash, 8, 8)) % self::PRIME);                   // 0 .. P-1

        return [$multiplier, $offset];
    }

    /**
     * Order a branches query by its store's display order. Joins the store as
     * `display_store`; must run before limit/paginate.
     */
    public static function apply(Builder $query, ?string $seed = null): Builder
    {
        $query->join('stores as display_store', 'display_store.id', '=', 'branches.store_id')
            ->select('branches.*')
            ->orderByRaw('CASE WHEN display_store.sort_order IS NULL OR display_store.sort_order = 0 THEN 1 ELSE 0 END')
            ->orderByRaw('NULLIF(display_store.sort_order, 0)');

        $keys = self::keys($seed);
        if ($keys !== null) {
            // Integer literals computed above from a hash (never user text): inlined so both
            // engines do exact integer arithmetic (bound PDO strings make MySQL use DOUBLE).
            // Only zero-order stores get a key; positive ones are already fully ordered.
            [$multiplier, $offset] = [(int) $keys[0], (int) $keys[1]];
            $query->orderByRaw(sprintf(
                'CASE WHEN display_store.sort_order IS NULL OR display_store.sort_order = 0 THEN (display_store.id * %d + %d) %% %d ELSE 0 END',
                $multiplier, $offset, self::PRIME
            ));
        }

        return $query->orderBy('branches.id');
    }
}
