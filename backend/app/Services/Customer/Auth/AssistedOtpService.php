<?php

namespace App\Services\Customer\Auth;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Otp;
use App\Models\User;
use App\Services\Audit\AdminAudit;
use App\Support\Auth\AdminPermissions;
use App\Support\Phone\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * WAFFRLI (2026-12-07) — ADMIN-ASSISTED customer OTP.
 *
 * For a customer whose WhatsApp/SMS delivery fails, an authorised operator may
 * issue ONE login/registration code, displayed once to the operator, who passes
 * it to the customer after INDEPENDENTLY verifying who they are (see
 * docs/security/assisted-otp.md). Guarantees:
 *  - off unless waffrli.assisted_otp.enabled; dedicated permission
 *    `customers.assist_otp`; the active admin session and explicit independent
 *    ownership verification attestation are required; support metadata is optional;
 *  - a new CSPRNG code; only its bcrypt hash is stored (same `otps` table,
 *    same attempt ceiling, single use and verification as a delivered code);
 *    short expiry; earlier outstanding codes of the phone are invalidated;
 *  - rate limited per admin and per phone;
 *  - suspended, deleted/closed or inactive accounts are refused; no token is
 *    issued here — the customer still signs in with the code in the app;
 *  - it is NOT a provider delivery: delivery_provider is `admin_assisted`
 *    with no delivered_at, so LightOTP's mirrored cooldown never counts it;
 *  - the audit entry has the admin, attestation and a MASKED target,
 *    never the code or the full phone.
 * No fixed or universal code exists, and existing codes cannot be read back.
 */
class AssistedOtpService
{
    public const CHANNEL = 'admin_assisted';

    public static function enabled(): bool
    {
        return (bool) config('waffrli.assisted_otp.enabled', false);
    }

    /** @return list<string> */
    public static function methods(): array
    {
        return array_values((array) config('waffrli.assisted_otp.verification_methods', []));
    }

    public static function mask(string $e164): string
    {
        return substr($e164, 0, 4).str_repeat('•', max(0, strlen($e164) - 7)).substr($e164, -3);
    }

    /**
     * @param  array{phone: string, attested: bool, method?: string, case_reference?: string, reason?: string}  $input
     * @return array{code: string, expires_in: int, phone_masked: string, registered: bool}
     */
    public function issue(Admin $admin, array $input, ?string $ip = null): array
    {
        if (! self::enabled()) {
            throw new BusinessRuleException(__('messages.assisted_otp.disabled'), 403);
        }
        if (! AdminPermissions::allows($admin, 'customers.assist_otp')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
        if (AdminPermissions::current()?->getKey() !== $admin->getKey()) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }

        $method = (string) ($input['method'] ?? '');
        $case = trim((string) ($input['case_reference'] ?? ''));
        $reason = trim((string) ($input['reason'] ?? ''));
        if (($input['attested'] ?? false) !== true
            || ($method !== '' && ! in_array($method, self::methods(), true))
            || ($case !== '' && ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]{2,63}$/', $case))
            || ($reason !== '' && (mb_strlen($reason) < 10 || mb_strlen($reason) > 500))) {
            throw new BusinessRuleException(__('admin.assisted_otp.attest'), 422);
        }
        $phone = PhoneNumber::normalize((string) ($input['phone'] ?? ''));
        if ($phone === null) {
            throw new BusinessRuleException(__('messages.customer.invalid_phone'), 422);
        }

        $hash = PhoneOtpService::phoneHash($phone);
        $user = User::withTrashed()->where('phone', $phone)->first();
        try {
            $this->assertAccountAllowed($user);
        } catch (BusinessRuleException $e) {
            AdminAudit::log('customer_otp.assisted_refused', $user, ['reason_code' => 'account_state', 'target' => self::mask($phone), 'case_reference' => $case], $admin);
            throw $e;
        }

        $adminKey = 'assisted-otp:admin:'.$admin->getKey();
        $phoneKey = 'assisted-otp:phone:'.$hash;
        if (RateLimiter::tooManyAttempts($adminKey, (int) config('waffrli.assisted_otp.per_admin_per_hour', 10))
            || RateLimiter::tooManyAttempts($phoneKey, (int) config('waffrli.assisted_otp.per_phone_per_hour', 3))) {
            AdminAudit::log('customer_otp.assisted_refused', $user, ['reason_code' => 'rate_limited', 'target' => self::mask($phone), 'case_reference' => $case], $admin);
            throw new BusinessRuleException(__('messages.customer.otp_rate_limited'), 429);
        }
        RateLimiter::hit($adminKey, 3600);
        RateLimiter::hit($phoneKey, 3600);

        $length = max(4, (int) config('otp.code_length', 6));
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
        $ttl = max(1, (int) config('waffrli.assisted_otp.ttl_minutes', 5));

        DB::transaction(function () use ($hash, $code, $ttl) {
            Otp::query()->where('verifiable_type', PhoneOtpService::TYPE)->where('destination_hash', $hash)->where('purpose', PhoneOtpService::PURPOSE_LOGIN)
                ->whereNull('consumed_at')->whereNull('invalidated_at')->update(['invalidated_at' => now()]);
            Otp::create([
                'verifiable_type' => PhoneOtpService::TYPE, 'verifiable_id' => null, 'purpose' => PhoneOtpService::PURPOSE_LOGIN,
                'channel' => self::CHANNEL, 'destination_hash' => $hash, 'code_hash' => Hash::make($code),
                'attempts' => 0, 'max_attempts' => max(1, (int) config('otp.max_attempts', 5)),
                'expires_at' => now()->addMinutes($ttl), 'ip_hash' => null,
            ])->forceFill(['delivery_provider' => self::CHANNEL])->save();
        });

        // The code is never part of the audit entry.
        AdminAudit::log('customer_otp.assisted_issued', $user, [
            'target' => self::mask($phone), 'target_hash' => substr($hash, 0, 12), 'registered' => $user !== null,
            'purpose' => PhoneOtpService::PURPOSE_LOGIN, 'verification_attested' => true,
            'verification_method' => $method !== '' ? $method : null, 'case_reference' => $case !== '' ? $case : null,
            'reason' => $reason !== '' ? $reason : null, 'expires_in' => $ttl * 60,
        ], $admin);

        return ['code' => $code, 'expires_in' => $ttl * 60, 'phone_masked' => self::mask($phone), 'registered' => $user !== null];
    }

    /** Suspended, deleted/closed or inactive accounts keep their restriction: no code is issued for them. */
    protected function assertAccountAllowed(?User $user): void
    {
        if ($user === null) {
            return; // registration assistance for a number with no account yet
        }
        if ($user->trashed()) {
            throw new BusinessRuleException(__('messages.assisted_otp.account_not_eligible'), 409);
        }
        if ($user->isSuspended() || ! $user->is_active || $user->anonymized_at) {
            throw new BusinessRuleException(__('messages.assisted_otp.account_not_eligible'), 403);
        }
    }
}
