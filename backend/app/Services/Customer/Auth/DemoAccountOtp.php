<?php

namespace App\Services\Customer\Auth;

use App\Models\User;
use App\Support\Demo\DemoData;
use App\Support\Phone\PhoneNumber;

/**
 * WAFFRLI (2026-12-06) — login code for the DEMO customer accounts, so the
 * apps can be tested on a server with demo data without sending a code to
 * anyone (config waffrli.demo.login).
 *
 * It replaces only the randomly generated code, and only when ALL hold:
 *  - WAFFRLI_DEMO_LOGIN_ENABLED=true and WAFFRLI_DEMO_LOGIN_CODE has 6–8 digits;
 *  - the purpose is login (never recovery);
 *  - the phone is a fictional +1 202 555 number AND belongs to an existing
 *    customer whose e-mail is at the reserved demo domain (a demo account).
 * Real customers are never affected. Everything else in PhoneOtpService
 * stays as it is: hashed storage, expiry, cooldown, rate limits, attempt
 * ceiling, purpose isolation, single atomic use. Nothing is sent: the
 * numbers are fictional. The code is never logged or returned.
 */
final class DemoAccountOtp
{
    public const CHANNEL = 'demo_account';

    /** The demo login code for this phone, or null when the normal random code must be used. */
    public static function codeFor(string $phone, string $purpose): ?string
    {
        if (! (bool) config('waffrli.demo.login.enabled') || $purpose !== PhoneOtpService::PURPOSE_LOGIN) {
            return null;
        }
        $code = (string) config('waffrli.demo.login.code', '');
        if (! preg_match('/^\d{6,8}$/', $code)) {
            return null;
        }
        $normalized = PhoneNumber::normalize($phone);
        if (! DemoData::isDemoPhone($normalized)) {
            return null;
        }
        $user = User::query()->where('phone', $normalized)->first();

        return DemoData::isDemoUser($user) ? $code : null;
    }
}
