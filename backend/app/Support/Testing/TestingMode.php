<?php

namespace App\Support\Testing;

use App\Models\Order;
use App\Models\User;
use App\Support\Settings\PlatformSettings;

/**
 * WAFFRLI (2026-12-07) — TESTING MODE: lets explicitly authorised, EXISTING
 * customer accounts exercise the whole app with the demo catalogue.
 *
 * Authorisation is entirely server side: the platform switch
 * (`testing.mode_enabled`, set in Filament by an admin with `testing.manage`)
 * AND the per-customer mark `users.is_test_account` (same permission). The
 * clients send nothing. With the switch off, every restriction is exactly as
 * before (a test account is then a normal customer: it cannot order demo
 * products).
 *
 * What a test account's order is:
 *  - numbered `DEMO-…` (the existing demo marker), so it is delivered by DEMO
 *    drivers only and left out of dashboards and finance reports;
 *  - cash on delivery only (no wallet debit), no refund to a wallet: nothing
 *    real is captured, credited or settled;
 *  - may bypass the branch's open / accepting-orders state while testing
 *    (`testing.bypass_branch_availability`, explicit opt-in only) because the demo
 *    catalogue sits on real stores whose hours are real.
 */
final class TestingMode
{
    public const MODE_KEY = 'testing.mode_enabled';

    public const BYPASS_KEY = 'testing.bypass_branch_availability';

    public static function enabled(): bool
    {
        return (bool) PlatformSettings::get(self::MODE_KEY);
    }

    /** Branch bypass must be explicitly enabled by an authorised administrator. */
    public static function branchBypassConfigured(): bool
    {
        return (bool) PlatformSettings::get(self::BYPASS_KEY);
    }

    public static function bypassesBranchAvailability(): bool
    {
        return self::enabled() && self::branchBypassConfigured();
    }

    /** An authorised test account right now: mode on, marked, and allowed to sign in. */
    public static function isActiveTestAccount(?User $user): bool
    {
        return $user !== null && self::enabled() && (bool) $user->is_test_account
            && ! $user->trashed() && $user->is_active && ! $user->isSuspended();
    }

    /** The account is, or ever was, authorised for testing (the history survives revocation). */
    public static function everTestAccount(?User $user): bool
    {
        return $user !== null && ((bool) $user->is_test_account || $user->test_authorized_at !== null);
    }

    /**
     * The order was placed by a test account. Historical: it stays a test order
     * after the mode is switched off AND after the customer's authorisation is
     * revoked, because the DEMO- number is permanent and the account's
     * `test_authorized_at` history is never cleared.
     */
    public static function isTestOrder(Order $order): bool
    {
        return str_starts_with((string) $order->order_number, 'DEMO-') && self::everTestAccount($order->user);
    }
}
