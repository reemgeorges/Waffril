<?php

namespace App\Support\Plus;

use App\Models\PlusCycle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * WAFFRLI (2026-12-23) — the single definition of an ACTIVE PLUS customer:
 * a PLUS cycle with status `active` whose window contains now. It is the
 * rule checkout pricing uses for PLUS benefits (OrderPricingService), and
 * the rule marketing audiences use. Expired, scheduled or cancelled cycles
 * and historical memberships never count.
 */
final class PlusEligibility
{
    /** Active cycles right now (optionally for one user). */
    public static function activeCycles(?int $userId = null): Builder
    {
        return PlusCycle::query()->where('status', PlusCycle::STATUS_ACTIVE)
            ->where('starts_at', '<=', now())->where('ends_at', '>', now())
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId));
    }

    /** Restrict a users query to customers with (true) or without (false) an active PLUS cycle. */
    public static function scopeUsers(Builder $users, bool $active): Builder
    {
        $exists = function (QueryBuilder $q) {
            $q->selectRaw('1')->from('plus_cycles')->whereColumn('plus_cycles.user_id', 'users.id')
                ->where('plus_cycles.status', PlusCycle::STATUS_ACTIVE)
                ->where('plus_cycles.starts_at', '<=', now())->where('plus_cycles.ends_at', '>', now());
        };

        return $active ? $users->whereExists($exists) : $users->whereNotExists($exists);
    }
}
