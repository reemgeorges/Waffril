<?php

namespace App\Support\Auth;

use App\Models\Driver;
use App\Models\StoreAccount;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI (stale sessions) — how long an unused app session lasts, per kind
 * of account (config waffrli.sessions). "Unused" means no API request at
 * all: every request renews the session, so nobody who uses the app is ever
 * signed out. The push pause is on; ending sessions is off until switched on:
 * docs/waffrli/stale-sessions.md. Admin sessions are not covered.
 */
class SessionPolicy
{
    public const ACCOUNTS = ['customer' => User::class, 'driver' => Driver::class, 'store' => StoreAccount::class];

    /** A configuration mistake must not sign everyone out or silence active phones. */
    public const MIN_SESSION_DAYS = 30;

    public const MIN_PUSH_DAYS = 7;

    public static function morph(string $account): string
    {
        return (new (self::ACCOUNTS[$account]))->getMorphClass();
    }

    public static function cleanupEnabled(): bool
    {
        return (bool) config('waffrli.sessions.cleanup_enabled', false);
    }

    /** Sessions last used before this are ended by the cleanup. */
    public static function sessionCutoff(string $account): Carbon
    {
        return now()->subDays(max(self::MIN_SESSION_DAYS, (int) config("waffrli.sessions.idle_days.{$account}")));
    }

    /** Sessions last used before this get no push (they stay signed in). Null: the rule is off or not for this account. */
    public static function pushCutoff(string $morph): ?Carbon
    {
        if (! config('waffrli.sessions.push_pause_enabled', true)) {
            return null;
        }
        foreach (array_keys(self::ACCOUNTS) as $account) {
            if (self::morph($account) === $morph) {
                return now()->subDays(max(self::MIN_PUSH_DAYS, (int) config("waffrli.sessions.push_idle_days.{$account}")));
            }
        }

        return null;
    }
}
