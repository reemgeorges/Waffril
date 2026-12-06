# OTP cooldown "2313 seconds" — investigation and fix (2026-12-06)

## Report
The Flutter app received a resend wait of 2313 s where 60 s was expected.

## What the code does (verified by reading and by tests)
`PhoneOtpService::issue()` has **two different waits**:

1. Our own resend cooldown, `otp.resend_cooldown_seconds` (60 s) since the last code.
2. A mirror of LightOTP's escalating per-number wait: `30 · 2^(n-1)` s after
   the n-th successful send of a chain (capped at 6 h, failed sends do not
   count, the chain resets after 6 h without a send). It stops us calling
   LightOTP while it would refuse.

2313 s lies inside the 3840 s step: the **8th send** of a chain, 1527 s after it.
Repeated testing of one number therefore produces exactly this value.
Provider wait messages ("Please wait 00:38:33…" = 2313 s) are parsed the same way.

## Timezone and clock handling
Timestamps are stored and compared as UTC instants. The wait is now computed from
unix timestamps (`PhoneOtpService::secondsUntil`), so `app.timezone`, the PHP
timezone and MySQL session zones cannot change it; it is never negative and a
resend wait never exceeds the configured cooldown (a row dated in the future
cannot produce a long wait). No timezone defect was found in the code.

## Status: most probable cause, NOT verified on production
Nothing here was read from the VPS. The cause is "most probable" until the
read-only diagnostics below are run (the decisive check: last delivered send +
3840 − now ≈ 2313).

## Fix
* `429` responses for OTP now carry `retry_after` (seconds), `retry_after_source`
  (`resend_cooldown`, `provider_cooldown_mirror`, `provider_cooldown`,
  `provider_rate_limit`, `rate_limit`) and a `Retry-After` header. The envelope
  keys `data,status,error,statusCode` are unchanged (additive keys only).
* Provider 429 without a `Retry-After` header: no wait is invented.
* The channel reported is the real one: `whatsapp` for LightOTP.
* No security rule changed (hashing, expiry, attempts, single use, throttles).

## Read-only production diagnostics
Run on the VPS in `/srv/waffrli/app`; they print no secrets, codes or phone numbers.
```bash
alias dcp='docker compose -f compose.prod.yaml --env-file .env.production'
date -u; dcp exec app date -u
dcp exec app php -r 'echo date_default_timezone_get(), PHP_EOL;'
dcp exec app php artisan tinker --execute='echo config("app.timezone"),"|",config("otp.resend_cooldown_seconds"),"|",config("waffrli.messaging.driver"),"|",config("waffrli.customer.otp_channel"),PHP_EOL;'
dcp exec app php artisan tinker --execute='print_r(DB::selectOne("select now() n, utc_timestamp() u, @@global.time_zone g, @@session.time_zone s"));'
dcp exec app php artisan tinker --execute='print_r(App\Models\Otp::query()->where("created_at",">",now()->subHours(6))->orderBy("id")->get(["channel","delivery_provider","provider_status","created_at","delivered_at","delivery_failed_at"])->map(fn($o)=>$o->toArray())->all());'
dcp exec app sh -c 'grep -h "lightotp delivery failed" storage/logs/*.log | tail -20'
```
Compare the number of delivered sends in the chain and the age of the last one
with `30·2^(n-1)`.
