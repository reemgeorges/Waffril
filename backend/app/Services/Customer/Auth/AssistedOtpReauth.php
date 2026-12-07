<?php

namespace App\Services\Customer\Auth;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Services\Audit\AdminAudit;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * WAFFRLI (2026-12-07) — "recent admin reauthentication" for assisted OTP:
 * the operator re-types their own password; the confirmation lives in the
 * session for waffrli.assisted_otp.reauth_minutes and is checked on every
 * issuance. Failed attempts are limited per admin.
 */
final class AssistedOtpReauth
{
    public const SESSION_KEY = 'assisted_otp.reauth_at';

    public static function confirm(Admin $admin, string $password): void
    {
        $key = 'assisted-otp-reauth:'.$admin->getKey();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new BusinessRuleException(__('messages.assisted_otp.reauth_locked'), 429);
        }
        if (! Hash::check($password, (string) $admin->password)) {
            RateLimiter::hit($key, 900);
            AdminAudit::log('customer_otp.assisted_reauth_failed', null, [], $admin);
            throw new BusinessRuleException(__('messages.assisted_otp.reauth_failed'), 403);
        }
        RateLimiter::clear($key);
        session()->put(self::SESSION_KEY, now()->getTimestamp());
    }

    public static function fresh(): bool
    {
        $at = (int) session()->get(self::SESSION_KEY, 0);

        return $at > 0 && now()->getTimestamp() - $at <= max(1, (int) config('waffrli.assisted_otp.reauth_minutes', 5)) * 60;
    }

    public static function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }
}
