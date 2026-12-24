<?php

namespace App\Support\StoreApp;

use App\Models\StoreAccount;
use App\Support\Settings\PlatformSettings;

/**
 * WAFFRLI (2026-12-26, phase 6) — what a store account may do. A closed
 * list: nothing here can change prices, discounts, payments, order lines or
 * accounts. An account has its role's defaults or an explicit subset set by
 * an administrator; two of them are additionally limited platform-wide
 * (settings `fulfilment.extension_policy` and `fulfilment.pause_policy`).
 */
final class StorePermissions
{
    /** Confirm, reject and report problems. */
    public const ORDERS_CONFIRM = 'orders.confirm';

    /** Change the preparation estimate. */
    public const ORDERS_ESTIMATE = 'orders.estimate';

    public const ORDERS_READY = 'orders.ready';

    /** Make products and packages (un)available at the branch. */
    public const CATALOG_AVAILABILITY = 'catalog.availability';

    /** Pause and resume new orders. */
    public const BRANCH_PAUSE = 'branch.pause';

    /** @return list<string> */
    public static function all(): array
    {
        return [self::ORDERS_CONFIRM, self::ORDERS_ESTIMATE, self::ORDERS_READY, self::CATALOG_AVAILABILITY, self::BRANCH_PAUSE];
    }

    /**
     * Granted to the account (null = everything, for both roles) AND allowed by the platform policies,
     * which are what limits employees by default: only managers may pause new orders.
     *
     * @return list<string>
     */
    public static function of(StoreAccount $account): array
    {
        $granted = $account->permissions === null
            ? self::all()
            : array_values(array_intersect(self::all(), (array) $account->permissions));

        return array_values(array_filter($granted, fn (string $permission) => match ($permission) {
            self::ORDERS_ESTIMATE => self::policyAllows('fulfilment.extension_policy', $account),
            self::BRANCH_PAUSE => self::policyAllows('fulfilment.pause_policy', $account),
            default => true,
        }));
    }

    private static function policyAllows(string $setting, StoreAccount $account): bool
    {
        return match (PlatformSettings::get($setting)) {
            'all' => true,
            'managers' => $account->isManager(),
            default => false,
        };
    }
}
