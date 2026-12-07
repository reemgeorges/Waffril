<?php

namespace App\Services\Customer\Auth;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\Messaging\OtpDeliveryException;
use App\Models\Otp;
use App\Services\Messaging\TextMessenger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * WAFFRLI customer identity (2026-11-03) — OTPs bound to a PHONE NUMBER
 * (no account needed yet: registration starts from a phone).
 *
 * Same guarantees as App\Services\Auth\OtpService, on the same `otps`
 * table (verifiable_id NULL + destination_hash, allowed by the
 * chk_otps_binding constraint):
 *  - CSPRNG codes; only a bcrypt hash is stored; the phone is stored only
 *    as an HMAC (destination_hash);
 *  - expiry (otp.ttl_minutes), resend cooldown, per-code attempt ceiling,
 *    per-phone and per-IP send/verify rate limits;
 *  - single use: row lock + conditional consume;
 *  - purposes are isolated (`customer_login`, `customer_recovery`).
 * The code is never returned by any API.
 *
 * 2026-12-05 (LightOTP): the provider only DELIVERS the code generated here;
 * verification never leaves Laravel. Each send gets one idempotency key,
 * stored on the row and reused by every retry of that send. The provider's
 * message id and answered status are kept for tracking ("Pending"/"Sent" =
 * accepted, not delivered). A failed send invalidates the code and answers
 * with the existing error envelope: 422 invalid phone, 429 provider rate
 * limit or cooldown, 503 anything else (operator problems are logged as
 * critical).
 *
 * LightOTP's per-number cooldown is mirrored here so a request it would
 * refuse is never sent: after the n-th successful send to a number the next
 * one must wait 30 s * 2^(n-1) (30, 60, 120, 240 ... capped at 6 h), counted
 * across purposes; failed sends do not count and the chain resets after 6 h
 * without a send. The answer keeps its shape: `resend_in` is still an
 * integer number of seconds, now the real wait before the next code.
 */
class PhoneOtpService
{
    public const TYPE = 'customer_phone';

    public const PURPOSE_LOGIN = 'customer_login';

    public const PURPOSE_RECOVERY = 'customer_recovery';

    /** LightOTP cooldown: first wait, cap, and the quiet time that resets it. */
    public const PROVIDER_COOLDOWN_BASE = 30;

    public const PROVIDER_COOLDOWN_CAP = 21600;

    public const PROVIDER_COOLDOWN_RESET = 21600;

    /** Where a `retry_after` comes from (machine-readable, answers 429). */
    public const SOURCE_RESEND = 'resend_cooldown';          // our own resend cooldown (otp.resend_cooldown_seconds)

    public const SOURCE_PROVIDER_MIRROR = 'provider_cooldown_mirror'; // LightOTP's escalating per-number wait, computed from our own sends

    public const SOURCE_PROVIDER = 'provider_cooldown';       // LightOTP refused: wait given by the provider

    public const SOURCE_PROVIDER_RATE_LIMIT = 'provider_rate_limit'; // LightOTP HTTP 429 (Retry-After)

    public const SOURCE_RATE_LIMIT = 'rate_limit';            // our send/verify limits per phone and per IP

    public function __construct(protected TextMessenger $messenger) {}

    /**
     * Whole seconds from $now until $readyAt, from UNIX timestamps (no time
     * zone or DST involved), at least 1 while $readyAt is in the future and
     * never more than $cap: a created_at/delivered_at that lies in the future
     * (clock skew, wrong stored time) can never produce a wait longer than the
     * rule itself.
     */
    public static function secondsUntil(\DateTimeInterface $readyAt, \DateTimeInterface $now, int $cap): int
    {
        $wait = $readyAt->getTimestamp() - $now->getTimestamp();

        return $wait <= 0 ? 0 : min($wait, max(0, $cap));
    }

    public static function phoneHash(string $phone): string
    {
        return hash_hmac('sha256', $phone, (string) config('app.key'));
    }

    /** @return array{channel: string, expires_in: int, resend_in: int} */
    public function issue(string $phone, string $purpose, ?string $ip): array
    {
        $hash = self::phoneHash($phone);
        $this->guard('send-phone', $hash, $purpose, (int) config('otp.max_sends', 5), (int) config('otp.send_window_minutes', 60));
        if ($ip) {
            $this->guard('send-ip', $ip, $purpose, (int) config('otp.max_sends', 5) * 4, (int) config('otp.send_window_minutes', 60));
        }

        $cooldown = max(0, (int) config('otp.resend_cooldown_seconds', 60));
        $last = Otp::query()->where('verifiable_type', self::TYPE)->where('destination_hash', $hash)->where('purpose', $purpose)->latest('id')->first();
        if ($last && $cooldown > 0) {
            $wait = self::secondsUntil($last->created_at->copy()->addSeconds($cooldown), now(), $cooldown);
            if ($wait > 0) {
                throw new BusinessRuleException(__('messages.customer.otp_cooldown', ['seconds' => $wait]), 429, $wait, self::SOURCE_RESEND);
            }
        }
        [$providerWait, $chain] = $this->providerCooldown($hash);
        if ($providerWait > 0) {
            throw new BusinessRuleException(__('messages.customer.otp_cooldown', ['seconds' => $providerWait]), 429, $providerWait, self::SOURCE_PROVIDER_MIRROR);
        }

        // Local testing only: an allowlisted test phone gets the configured
        // fixed code instead of a random one (FixedTestOtp; never production).
        $fixed = FixedTestOtp::codeFor($phone);
        $length = max(4, (int) config('otp.code_length', 6));
        $code = $fixed ?? str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
        $ttl = max(1, (int) config('otp.ttl_minutes', 10));

        $otp = DB::transaction(function () use ($hash, $purpose, $code, $ttl, $ip, $fixed) {
            Otp::query()->where('verifiable_type', self::TYPE)->where('destination_hash', $hash)->where('purpose', $purpose)
                ->whereNull('consumed_at')->whereNull('invalidated_at')->update(['invalidated_at' => now()]);

            return Otp::create([
                'verifiable_type' => self::TYPE, 'verifiable_id' => null, 'purpose' => $purpose,
                'channel' => $fixed !== null ? FixedTestOtp::CHANNEL : config('waffrli.customer.otp_channel', 'sms'), 'destination_hash' => $hash,
                'code_hash' => Hash::make($code), 'attempts' => 0, 'max_attempts' => max(1, (int) config('otp.max_attempts', 5)),
                'expires_at' => now()->addMinutes($ttl), 'ip_hash' => $ip ? hash_hmac('sha256', $ip, (string) config('app.key')) : null,
            ]);
        });

        RateLimiter::hit($this->key('send-phone', $hash, $purpose), (int) config('otp.send_window_minutes', 60) * 60);
        if ($ip) {
            RateLimiter::hit($this->key('send-ip', $ip, $purpose), (int) config('otp.send_window_minutes', 60) * 60);
        }

        if ($fixed !== null) {
            // Nothing is sent. The answer keeps the normal channel name so the
            // apps behave exactly as with a real SMS; the row says test_fixed.
            Log::notice('otp.fixed_test_code_issued', ['purpose' => $purpose, 'phone_hash' => substr($hash, 0, 12)]);

            return ['channel' => $this->configuredChannel(), 'expires_in' => $ttl * 60, 'resend_in' => $cooldown, 'resend_in_source' => self::SOURCE_RESEND];
        }

        $idempotencyKey = (string) Str::uuid();
        $otp->forceFill(['delivery_idempotency_key' => $idempotencyKey])->save();

        try {
            $dispatch = $this->messenger->deliverOtp($phone, $code, __('messages.customer.otp_text', ['code' => $code, 'minutes' => $ttl]), $idempotencyKey);
            $channel = $dispatch->channel;
            $otp->forceFill([
                'channel' => $channel,
                'delivered_at' => now(),
                'delivery_provider' => $dispatch->provider,
                'provider_message_id' => $dispatch->messageId,
                'provider_status' => $dispatch->status !== null ? mb_substr($dispatch->status, 0, 32) : null,
            ])->save();
        } catch (Throwable $e) {
            $delivery = $e instanceof OtpDeliveryException ? $e : null;
            $otp->forceFill([
                'invalidated_at' => now(),
                'delivery_failed_at' => now(),
                // Safe text only: OtpDeliveryException messages never contain the code, phone or key.
                'last_delivery_error' => mb_substr($delivery ? $delivery->getMessage() : class_basename($e).': '.$e->getMessage(), 0, 500),
                'delivery_provider' => $delivery?->provider,
                'provider_message_id' => $delivery?->messageId,
            ])->save();

            throw match ($delivery?->reason) {
                OtpDeliveryException::INVALID_PHONE => new BusinessRuleException(__('messages.customer.invalid_phone'), 422),
                OtpDeliveryException::COOLDOWN => $delivery->retryAfterSeconds
                    ? new BusinessRuleException(__('messages.customer.otp_cooldown', ['seconds' => $delivery->retryAfterSeconds]), 429, $delivery->retryAfterSeconds, self::SOURCE_PROVIDER)
                    : new BusinessRuleException(__('messages.customer.otp_rate_limited'), 429),
                OtpDeliveryException::RATE_LIMITED => new BusinessRuleException(__('messages.customer.otp_rate_limited'), 429,
                    $delivery->retryAfterSeconds ? min($delivery->retryAfterSeconds, 21600) : null, $delivery->retryAfterSeconds ? self::SOURCE_PROVIDER_RATE_LIMIT : null),
                default => new BusinessRuleException(__('messages.customer.otp_delivery_failed'), 503),
            };
        }

        $mirrored = $dispatch->provider === 'lightotp' && config('otp.provider_mirror.enabled', true) ? self::providerWaitAfter($chain + 1) : 0;
        $resendIn = max($cooldown, $mirrored);

        // `resend_in` (seconds until the next code may be requested) says where
        // the number comes from, like `retry_after_source` on a 429.
        return ['channel' => $channel, 'expires_in' => $ttl * 60, 'resend_in' => $resendIn,
            'resend_in_source' => $mirrored > $cooldown ? self::SOURCE_PROVIDER_MIRROR : self::SOURCE_RESEND];
    }

    /** The channel real sends use with the configured provider (LightOTP delivers on WhatsApp; the others as configured). */
    protected function configuredChannel(): string
    {
        return config('waffrli.messaging.driver') === 'lightotp' ? 'whatsapp' : (string) config('waffrli.customer.otp_channel', 'sms');
    }

    /** LightOTP: seconds required after the n-th send of a chain (30, 60, 120 ... 6 h). */
    public static function providerWaitAfter(int $sends): int
    {
        if ($sends < 1) {
            return 0;
        }

        return (int) min(max(0, (int) config('otp.provider_mirror.cap_seconds', self::PROVIDER_COOLDOWN_CAP)), self::PROVIDER_COOLDOWN_BASE * (2 ** min(20, $sends - 1)));
    }

    /**
     * LightOTP per-number cooldown, computed from our own successful sends to
     * this number (every purpose). Only rows LightOTP accepted count: failed
     * sends are excluded, as LightOTP excludes them.
     *
     * @return array{0: int, 1: int} [seconds still to wait, sends in the current chain]
     */
    protected function providerCooldown(string $hash): array
    {
        if (config('waffrli.messaging.driver') !== 'lightotp' || ! config('otp.provider_mirror.enabled', true)) {
            return [0, 0];
        }

        // 12 sends already reach the 6 h cap; older ones cannot change the answer.
        $sends = Otp::query()->where('verifiable_type', self::TYPE)->where('destination_hash', $hash)
            ->where('delivery_provider', 'lightotp')->whereNotNull('delivered_at')->whereNull('delivery_failed_at')
            ->orderByDesc('delivered_at')->limit(12)->pluck('delivered_at');

        $now = now();
        if ($sends->isEmpty() || $now->getTimestamp() - $sends->first()->getTimestamp() >= self::PROVIDER_COOLDOWN_RESET) {
            return [0, 0];
        }

        $chain = 1;
        for ($i = 1; $i < $sends->count(); $i++) {
            if ($sends[$i - 1]->getTimestamp() - $sends[$i]->getTimestamp() >= self::PROVIDER_COOLDOWN_RESET) {
                break;
            }
            $chain++;
        }

        // Timestamps only (no time zone maths). A delivered_at in the future
        // (clock skew) is counted as "now", so the wait never exceeds the rule.
        $wait = self::providerWaitAfter($chain);
        $last = min($sends->first()->getTimestamp(), $now->getTimestamp());

        return [max(0, $last + $wait - $now->getTimestamp()), $chain];
    }

    public function verify(string $phone, string $purpose, string $code, ?string $ip): bool
    {
        $hash = self::phoneHash($phone);
        $this->guard('verify-phone', $hash, $purpose, (int) config('otp.max_verifies', 10), (int) config('otp.verify_window_minutes', 15), true);
        if ($ip) {
            $this->guard('verify-ip', $ip, $purpose, (int) config('otp.max_verifies', 10) * 4, (int) config('otp.verify_window_minutes', 15), true);
        }

        return DB::transaction(function () use ($hash, $purpose, $code) {
            $otp = Otp::query()->where('verifiable_type', self::TYPE)->where('destination_hash', $hash)->where('purpose', $purpose)
                ->whereNull('consumed_at')->whereNull('invalidated_at')->where('expires_at', '>', now())
                ->lockForUpdate()->latest('id')->first();
            if (! $otp) {
                return false;
            }
            if ($otp->attempts >= $otp->max_attempts) {
                $otp->update(['invalidated_at' => now()]);

                return false;
            }
            $otp->increment('attempts');
            if (! Hash::check($code, $otp->code_hash)) {
                return false;
            }

            return Otp::query()->whereKey($otp->id)->whereNull('consumed_at')->update(['consumed_at' => now()]) === 1;
        });
    }

    protected function guard(string $bucket, string $subject, string $purpose, int $max, int $windowMinutes, bool $hit = false): void
    {
        $key = $this->key($bucket, $subject, $purpose);
        if (RateLimiter::tooManyAttempts($key, max(1, $max))) {
            throw new BusinessRuleException(__('messages.customer.otp_rate_limited'), 429, max(1, RateLimiter::availableIn($key)), self::SOURCE_RATE_LIMIT);
        }
        if ($hit) {
            RateLimiter::hit($key, max(1, $windowMinutes) * 60);
        }
    }

    protected function key(string $bucket, string $subject, string $purpose): string
    {
        return "customer-otp:{$bucket}:{$purpose}:".hash('sha256', $subject);
    }
}
