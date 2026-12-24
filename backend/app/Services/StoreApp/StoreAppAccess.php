<?php

namespace App\Services\StoreApp;

use App\Models\Branch;
use App\Models\OrderFulfilment;
use App\Models\StoreAccount;
use App\Support\Settings\PlatformSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * WAFFRLI (2026-12-26, phase 6) — which branches use the Store Application
 * and which branches an account may see.
 *
 * Inheritance, from the outside in; every level must say yes:
 *  1. platform setting `fulfilment.store_app_enabled` (kill switch);
 *  2. `stores.store_app_enabled` (master switch of the store: off = every
 *     branch is manual, whatever the branch says);
 *  3. `branches.store_app_enabled` (each branch on its own);
 *  4. at least one usable account covers the branch (otherwise nobody could
 *     confirm the order).
 * Any "no" means the manual workflow, with a reason the dashboard shows.
 */
class StoreAppAccess
{
    public const REASON_PLATFORM = 'platform_disabled';

    public const REASON_STORE = 'store_disabled';

    public const REASON_BRANCH = 'branch_disabled';

    public const REASON_NO_ACCOUNT = 'no_account';

    /** @return array{mode: string, reason: ?string} */
    public function modeFor(Branch $branch): array
    {
        $reason = $this->unavailableReason($branch);

        return ['mode' => $reason === null ? OrderFulfilment::MODE_APP : OrderFulfilment::MODE_MANUAL, 'reason' => $reason];
    }

    /** Why the store application cannot process this branch's orders, or null when it can. */
    public function unavailableReason(Branch $branch): ?string
    {
        return match (true) {
            ! PlatformSettings::get('fulfilment.store_app_enabled') => self::REASON_PLATFORM,
            ! $branch->store?->store_app_enabled => self::REASON_STORE,
            ! $branch->store_app_enabled => self::REASON_BRANCH,
            ! $this->accountsFor((int) $branch->store_id, (int) $branch->id)->exists() => self::REASON_NO_ACCOUNT,
            default => null,
        };
    }

    /** Usable accounts whose scope covers the branch. */
    public function accountsFor(int $storeId, int $branchId): Builder
    {
        return StoreAccount::query()->usable()->coveringBranch($storeId, $branchId);
    }

    /** Whether the store's application is on at all (sign-in and every request). */
    public function storeEnabled(StoreAccount $account): bool
    {
        return (bool) PlatformSettings::get('fulfilment.store_app_enabled') && (bool) $account->store?->store_app_enabled && ! $account->store->trashed();
    }

    /**
     * The branches this account works with: its scope, limited to branches of
     * its own store that use the application. The single authorization rule of
     * the store API (orders, catalog, pauses, realtime audience).
     */
    public function branches(StoreAccount $account): Collection
    {
        return $this->branchesQuery($account)->orderBy('id')->get();
    }

    public function branchesQuery(StoreAccount $account): Builder
    {
        return Branch::query()->where('store_id', $account->store_id)->where('store_app_enabled', true)
            ->unless($account->all_branches, fn (Builder $q) => $q->whereIn('id', $account->branches()->select('branches.id')));
    }

    /** @return list<int> */
    public function branchIds(StoreAccount $account): array
    {
        return $this->branchesQuery($account)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
