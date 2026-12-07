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

## Production evidence (2026-12-06, read-only diagnostics run by the operator)
* Server, Docker, Laravel and MySQL clocks all agree in UTC: **no clock or timezone mismatch**.
* Cached config: resend cooldown 60 s, `max_sends` 5, provider `lightotp`,
  configured channel `sms` (the config default, not the real channel).
* Anonymous phone 1: 9 successful sends in the chain, actual channel
  `whatsapp`, last send 7051 s ago; mirrored wait for the 9th send
  30·2^8 = 7680 s, so 629 s remained.
* Anonymous phone 2: 3 sends, mirrored wait 120 s, 0 remaining.

This **verifies that the escalating per-number wait is active in production**
and is computed as designed (30·2^(n-1) s). It also shows that `sms` in the
config differs from the real delivery channel (`whatsapp`), which the API now
reports correctly.

## What is NOT verified
* The historical **2313 s** response was not captured. That it was the 8th-send
  step (3840 s, 1527 s elapsed) or a provider wait message is a hypothesis
  consistent with the evidence, not a proven fact.
* The LightOTP schedule itself (30 s doubling, 6 h cap, 6 h reset, failed
  sends not counted, spans purposes) is the policy encoded in the project from
  the provider's documentation; the public docs could not be re-fetched from
  the build environment (host not reachable). The mirror is only a local
  pre-check: when LightOTP's real answer differs, the provider's own cooldown
  or 429 answer is still returned with its own `retry_after` and source, and
  nothing is bypassed. To avoid a needlessly long local wait the mirror is
  capped at 6 h and ignores failed sends.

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

## Review of 2026-12-07: provider policy and local waiting
* Re-verification was attempted: `api.lightotp.com` / `lightotp.com` are not reachable from the build environment and a web search found no public
  LightOTP documentation. **The 30 s doubling schedule, the 6 h cap and the 6 h reset therefore remain unverified.** Do not treat them as the provider's documented policy.
* To avoid an unnecessary or wrong local wait, the mirror is now configurable (`config/otp.php` → `provider_mirror`):
  `OTP_PROVIDER_MIRROR_ENABLED=false` removes every local provider wait (LightOTP's own cooldown message / HTTP 429 `Retry-After` still stop the send and are passed on
  as `retry_after` with `retry_after_source = provider_cooldown | provider_rate_limit`); `OTP_PROVIDER_MIRROR_CAP_SECONDS` lowers the longest mirrored wait.
  Defaults are unchanged (mirror on, 6 h cap) because the production diagnostics showed it active and no contradicting provider answer was seen.
  Recommended once you can read LightOTP's real answers: compare a provider cooldown message with `PhoneOtpService::providerWaitAfter(n)`; if they differ, switch the mirror off or lower the cap.
* Route-level throttles (`customer-otp`: 5/min per IP and 3/min per normalised phone; `customer-otp-verify`: 20/min per IP) now answer 429 with `retry_after`,
  `retry_after_source = route_throttle` and `Retry-After`. Service-level limits (5 sends/hour per phone, 20/hour per IP, 5 attempts per code, 10 verifies/15 min) are unchanged.
* Success answers add `resend_in_source`; `expires_in`, `resend_in` and `retry_after` are integer seconds.
