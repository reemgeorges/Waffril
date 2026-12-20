<?php

namespace App\Support\Catalog;

use Illuminate\Database\Eloquent\Builder;

/**
 * WAFFRLI (2026-12-14) — customer store display order.
 *
 * 2026-12-20 — FAIR ORDER: no store is permanently first. Every store
 * (whatever its sort_order, featured flag or creation date) is placed by a
 * seeded permutation; a new seed is drawn for every app launch / home
 * session, and the same seed keeps the order stable across pages (no
 * duplicates, no gaps). stores.sort_order no longer affects customers.
 *
 * The seeded order is a keyed permutation computed in SQL, not ORDER BY
 * RAND(): key = (store_id * M + C) mod P with P = 2^31 - 1 (prime) and M, C
 * derived from the seed. Since 0 < M < P and P is prime, distinct store ids
 * get distinct keys (for ids < P), so the order is total, deterministic for a
 * seed (stable across pages: no duplicates, no gaps) and differs between
 * seeds. Plain integer arithmetic (largest product < 2^63) works the same on
 * MySQL and SQLite and costs one expression per row, no temp random column.
 * Several branches of one store stay adjacent, by branch id.
 */
final class StoreDisplayOrder
{
    public const PRIME = 2147483647;

    /** Accepted seed: what the app sends (an integer or a short token). */
    public const SEED_RULE = ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'];

    /** How long a server-drawn session seed is remembered for a customer (pages 2+ without a seed). */
    public const SESSION_TTL_MINUTES = 120;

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

    /** A fresh random seed (12 hex characters). */
    public static function newSeed(): string
    {
        return bin2hex(random_bytes(6));
    }

    /**
     * The seed for this request. An explicit seed always wins (the app sends
     * the one it got with page 1). Without one, page 1 starts a NEW session
     * order and later pages reuse the customer's current session seed, so
     * older apps that never send a seed still page without duplicates.
     */
    public static function sessionSeed(int|string|null $customerId, ?string $seed, int $page = 1): string
    {
        if ($seed !== null && $seed !== '') {
            return $seed;
        }
        $key = 'store-order-seed:'.($customerId ?? 'guest');
        if ($page > 1 && $customerId !== null && is_string($cached = cache()->get($key)) && $cached !== '') {
            return $cached;
        }
        $fresh = self::newSeed();
        if ($customerId !== null) {
            cache()->put($key, $fresh, now()->addMinutes(self::SESSION_TTL_MINUTES));
        }

        return $fresh;
    }

    /** The current session seed of a customer, if any (search reuses it). */
    public static function currentSeed(int|string|null $customerId): ?string
    {
        $cached = $customerId === null ? null : cache()->get('store-order-seed:'.$customerId);

        return is_string($cached) && $cached !== '' ? $cached : null;
    }

    /**
     * Order a branches query by its store's display order. Joins the store as
     * `display_store`; must run before limit/paginate. Without a seed the
     * order is the plain branch id (internal callers only; customer
     * endpoints always pass a session seed).
     */
    public static function apply(Builder $query, ?string $seed = null): Builder
    {
        $query->join('stores as display_store', 'display_store.id', '=', 'branches.store_id')
            ->select('branches.*');

        $keys = self::keys($seed);
        if ($keys !== null) {
            // Integer literals computed above from a hash (never user text): inlined so both
            // engines do exact integer arithmetic (bound PDO strings make MySQL use DOUBLE).
            [$multiplier, $offset] = [(int) $keys[0], (int) $keys[1]];
            $query->orderByRaw(sprintf('(display_store.id * %d + %d) %% %d', $multiplier, $offset, self::PRIME));
        }

        return $query->orderBy('branches.id');
    }
}
