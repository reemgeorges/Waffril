# M1 — backend connectivity and integration verification

Date: 2026-12-04. Backend code checked: `main` at `f289cde` (merge of PR #13).

## Scope

- Read-only checks only.
- Nothing was deployed.
- Laravel, Flutter, production configuration and production databases were not touched.
- No real account, real OTP, order, payment or rating was created.
- The deployed server is not reachable from the build container: `curl` returns `CONNECT tunnel failed, response 403`. That network policy stays as it is.

Every finding below is in exactly one category:

- **A. Verified against a local throwaway Laravel + SQLite.** The real `main` code, run locally.
- **B. Verified by source-code inspection.** Read in the code at `f289cde`, not executed.
- **C. Not verified against the deployed backend.** Open until someone runs the checks in [Read-only checks you can run on Windows](#read-only-checks-for-the-windows-laragon-host).

GitHub code is not proof of what is deployed.

## Local setup used for category A

| Component | Setup                                                                                                                                                                                                                  |
| --------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Laravel   | `main` @ `f289cde`, `php artisan serve` on 127.0.0.1:8000. `APP_ENV=local`, throwaway SQLite (migrated and seeded), `OTP_DEFAULT_CHANNEL=fake`, broadcast and mail drivers `log`, FCM and WhatsApp off, no `.env` file |
| BFF       | `customer-web/bff/server.ts` on :8787, `BFF_API_ORIGIN=http://127.0.0.1:8000`, dev cookies                                                                                                                             |
| Website   | Vite on :5173, proxying `/api` and `/bff` to the BFF                                                                                                                                                                   |
| Tools     | `curl` and Playwright Chromium, always through the website origin                                                                                                                                                      |

## A. Verified against local throwaway Laravel + SQLite

| #   | Check                                                                          | Result                                                                                                                                                                                                        |
| --- | ------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| A1  | `GET content/faqs` through the BFF, in ar and en                               | 200 `{"data":{"faqs":[]},"status":true,"error":null,"statusCode":200}`. With one local test row added, the FAQ page rendered it in both languages                                                             |
| A2  | `GET content/terms`, not published                                             | 404 "This page is not published yet." The website shows its "not published" state                                                                                                                             |
| A3  | `GET me`, signed out                                                           | 401 "Please sign in to continue."                                                                                                                                                                             |
| A4  | `POST /bff/auth/otp/verify` with a wrong code (local fake channel)             | 422 "The code is invalid or expired.", passed through unchanged; no session created                                                                                                                           |
| A5  | `POST broadcasting/auth` through the BFF, signed out, with CSRF                | 401 from Laravel: the path is proxied                                                                                                                                                                         |
| A6  | The dev OTP path through the BFF                                               | 404 from the BFF; it never reaches Laravel                                                                                                                                                                    |
| A7  | **6 OTP requests for 6 different phones through the BFF** (local fake channel) | Requests 1–5 got 200; **request 6 got 429** "Too Many Attempts." The same 6 sent directly with a distinct `X-Forwarded-For` each all got 200. **Confirmed issue**                                             |
| A8  | Browser (Chromium, ar and en)                                                  | Only the CSRF cookie. `localStorage` holds only `waffrli.language`. Every call carries `Accept-Language`, none carries `Authorization`. No cross-origin calls. `/orders` redirects to `/login?next=%2Forders` |

The response envelope, status codes and localized messages match `src/shared/api/envelope.ts`. No contract change is needed.

## B. Verified by source-code inspection (`f289cde`)

| #   | Finding                                                                                                                                                                                                                                                                                                                                                                 |
| --- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| B1  | Rate limiters key on `$request->ip()` (`app/Providers/AppServiceProvider.php:170-189`): `customer-otp` 5/min per IP plus 3/min per phone; `customer-otp-verify` 20/min per IP; `customer-content` 60/min per IP; `customer-api` and `customer-checkout` fall back to IP only when signed out                                                                            |
| B2  | Laravel trusts forwarding headers only from `127.0.0.1` and `::1` (`bootstrap/app.php:28`)                                                                                                                                                                                                                                                                              |
| B3  | The BFF forwards only `accept`, `accept-language`, `content-type` and `idempotency-key` (`customer-web/bff/app.ts:38`), so it sends no `X-Forwarded-For` and drops any the browser sends. It listens on `127.0.0.1` only (`bff/server.ts:16`), so in production a TLS reverse proxy will sit in front of it                                                             |
| B4  | CORS (`config/cors.php`): `api/*`, origins `*`, no credentials. This doesn't matter for the website, because the browser never calls Laravel directly                                                                                                                                                                                                                   |
| B5  | Reverb (`config/reverb.php:93-95`): `REVERB_ALLOWED_ORIGINS` is a comma-separated list of **host names** (for example `shop.example.com`), not URLs. The default is `*`. Clients with no `Origin` header are admitted only if `REVERB_ALLOW_ORIGINLESS_CLIENTS=true`. Client events default to `none`. The browser connects to Reverb **directly**, not through the BFF |
| B6  | `broadcasting/auth` exists at `routes/api/v1/customer.php:50` and needs the bearer token, which the BFF adds                                                                                                                                                                                                                                                            |
| B7  | Outside `APP_ENV=testing`, `FakeOtpChannel` withholds the code. In `testing`, it keeps the code only in PHP process memory. So no signed-in session can be produced locally without the banned dev OTP endpoint                                                                                                                                                         |

## C. Not verified against the deployed backend

| #   | Open item                                                                                                                                                                                                                                                                                                                           |
| --- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| C1  | Reachability, TLS, and any IP allowlist or WAF rule on the deployed API                                                                                                                                                                                                                                                             |
| C2  | Whether the deployed code is `main` at `f289cde` or later, with no local edits                                                                                                                                                                                                                                                      |
| C3  | Deployed values: `APP_ENV`, OTP channel, broadcast driver, `REVERB_ALLOWED_ORIGINS`, CORS                                                                                                                                                                                                                                           |
| C4  | **How the deployed edge proxy handles `X-Forwarded-For`.** Laravel trusts `127.0.0.1`. A proxy on the same machine (such as the current tunnel) that passes a client's own `X-Forwarded-For` unchanged would let anyone spoof their IP and bypass the per-IP limits. That would affect the mobile app as well, not only the website |
| C5  | The deployed public endpoints (FAQ, terms, `me`) and their response headers                                                                                                                                                                                                                                                         |
| C6  | The Reverb WebSocket handshake from a website origin                                                                                                                                                                                                                                                                                |
| C7  | The signed-in BFF session against a real backend: login → session-id rotation → bearer token upstream → 401 after revocation. So far this is covered only by `bff/app.test.ts` with a mocked Laravel                                                                                                                                |

## Remaining blockers and proposals

### Blocker 1 — Per-IP limits are shared by every website visitor (confirmed, A7)

**Goal.** Laravel's `$request->ip()` must be the real visitor's IP, and no visitor may be able to choose it.

**Rule.** A forwarding header is believed only when the TCP peer that sent it is a proxy we configured. When a chain has several entries, the client is the **rightmost address that is not a trusted proxy**. Everything to its left is attacker-controllable and is ignored.

The request path, with each trust boundary:

```
visitor ──TLS──▶ edge proxy ──▶ BFF (127.0.0.1:8787) ──▶ Laravel
                 (Caddy/nginx/   trusts only the edge    trusts only the BFF
                  CDN/tunnel)    proxy's address         address (B2)
```

**1. Edge proxy (hosting configuration).**

- It **overwrites** `X-Forwarded-For` with the socket peer. In nginx: `proxy_set_header X-Forwarded-For $remote_addr;`. Caddy's `reverse_proxy` does the equivalent by default, unless upstream proxies are explicitly trusted.
- Behind a CDN, it trusts only the CDN's published ranges, and takes the client from the CDN's own header, after the CDN has validated it.

**2. BFF (customer-web code, proposed for approval).**

- New setting `BFF_TRUSTED_PROXIES`: exact IPs or CIDRs, for example `127.0.0.1,::1` when the edge proxy runs on the same machine.
- With `NODE_ENV=production`, the BFF refuses to start if the setting is missing (fail closed, like its other production checks).
- The client IP is worked out as follows:
  1. Take the socket peer address.
  2. If the peer is **not** a trusted proxy, the peer is the client, and any forwarding header is ignored.
  3. If the peer **is** trusted, read its `X-Forwarded-For` from right to left, skip trusted addresses, and take the first one that is not trusted. Every entry must pass `net.isIP`.
  4. If the header is malformed or empty, use the peer.
- Upstream, the BFF sends **exactly one** `X-Forwarded-For: <client-ip>`. It is set by the BFF, never appended to a client value. `Forwarded`, `X-Real-IP` and `X-Forwarded-Host`, `-Proto` and `-Port` are never forwarded (the header allowlist already enforces this).
- Optional extra safeguard: a BFF-side per-client-IP limit on `auth/otp/request` that mirrors Laravel's 5/min. It would hold even if Laravel's trust were misconfigured.
- Tests:
  - a spoofed `X-Forwarded-For` from an untrusted peer is ignored;
  - a chain from a trusted peer yields the rightmost untrusted address;
  - malformed values fall back to the peer;
  - exactly one value is sent upstream;
  - the production fail-closed check works.

**3. Laravel trust (no change in the recommended layout).**

- **Recommended:** run the BFF on the same machine as Laravel. It then connects from `127.0.0.1`, which Laravel already trusts (B2). Symfony's trusted-proxy handling picks the rightmost untrusted address, which is the single value the BFF sends.
- **Separate machines:** add the BFF's **exact private IP** to `trustProxies`. That is a Laravel change and needs separate approval. Never `*`, and never a public range.

**4. Verification.**

- Repeat A7 against the deployed setup: 6 phones from 6 test client IPs must not trip the per-IP limit.
- A spoofed `X-Forwarded-For` from one IP must not reset that IP's counter.
- Both runs use only the local fake channel or a staging backend, never real OTP delivery.

### Blocker 2 — Deployed backend unverified (C1–C6)

Run the [Windows Laragon checks](#read-only-checks-for-the-windows-laragon-host) and send me the output. I'll interpret it and move each item to verified, or to a finding with a fix.

### Blocker 3 — Signed-in session unverified (C7)

Needed: a **staging** Laravel instance (not production), with:

- a QA test customer;
- OTP delivery to a phone the team owns, through staging's normal OTP channel.

That means no hard-coded code, no bypass and no dev endpoint. Once it exists, the BFF runs against staging and the C7 flow is checked end to end. Setting up the staging instance is a backend operations task and needs your approval.

### Blocker 4 — Reverb origin for the website (C3, C6)

- If the deployed `REVERB_ALLOWED_ORIGINS` is not `*`, add the website's **host name**, for example `shop.example.com`. That is a deployment configuration change and needs separate approval.
- This is needed only for live tracking, a later milestone. It doesn't block M2.

### Not blocking

- **Production session store:** chosen with hosting.
- **429 message:** "Too Many Attempts." is Laravel's untranslated default. The website will show its own localized text and honour `Retry-After`.

## Read-only checks for the Windows Laragon host

These close C1–C6. They are written for **PowerShell** (5.1 or 7) on the Laragon machine.

**Rules for these commands:**

- Always type `curl.exe`. In Windows PowerShell 5.1, plain `curl` is an alias for `Invoke-WebRequest`.
- Every command is a GET, a WebSocket handshake, or a read of configuration or cache. None of them creates an account, requests an OTP, writes data or prints a secret.
- Don't paste `.env` contents.
- Send me the output. You can mask host names if you prefer.

### Setup (once per PowerShell window)

```powershell
$Api        = "https://YOUR-PUBLIC-API-HOST"     # public URL the apps use, no trailing slash
$ReverbUrl  = "wss://YOUR-PUBLIC-REVERB-HOST"    # public Reverb URL the apps use (wss://host[:port])
$Key        = "YOUR-PUBLIC-REVERB-APP-KEY"       # REVERB_APP_KEY: public, not the secret
$WebOrigin  = "https://YOUR-PLANNED-WEBSITE-HOST"
$Laravel    = "C:\laragon\www\YOUR-LARAVEL-FOLDER"
```

`php` and `git` must be on the PATH. If `php -v` fails, use Laragon's **Terminal** button, or turn on Laragon menu → Tools → Path → Add Laragon to Path, then open a new PowerShell window.

### W1. Reachability and TLS (C1)

```powershell
curl.exe -sS -o NUL -w "http=%{http_code} ip=%{remote_ip} tls_verify=%{ssl_verify_result} time=%{time_total}s\n" "$Api/api/v1/customer/content/faqs"
```

**Pass:** `http=200` and `tls_verify=0`.

### W2. Public endpoints, response format and headers (C5)

```powershell
curl.exe -sS -i -H "Accept: application/json" -H "Accept-Language: ar" "$Api/api/v1/customer/content/faqs"
```

```powershell
curl.exe -sS -i -H "Accept: application/json" -H "Accept-Language: en" "$Api/api/v1/customer/content/terms"
```

```powershell
curl.exe -sS -i -H "Accept: application/json" "$Api/api/v1/customer/me"
```

**Pass:**

- FAQ: 200 with `{"data":{"faqs":[...]},"status":true,...}`.
- Terms: 200 with content, or 404 "not published yet". Either way, the standard envelope.
- `me`: 401 with `"statusCode":401`.
- No HTML error pages and no stack traces.

### W3. Which IP the deployed Laravel sees, and whether it can be spoofed (C4)

**Step 1.** Run within 60 seconds of step 2:

```powershell
1..2 | ForEach-Object { curl.exe -sS -o NUL -D - -H "Accept: application/json" "$Api/api/v1/customer/content/faqs" | Select-String "X-RateLimit-Remaining" }
```

```powershell
curl.exe -sS -o NUL -D - -H "Accept: application/json" -H "X-Forwarded-For: 203.0.113.7" "$Api/api/v1/customer/content/faqs" | Select-String "X-RateLimit-Remaining"
```

`203.0.113.7` is a reserved documentation address.

**Step 2.** Ask Laravel whether those calls were counted against `127.0.0.1` or `::1`, which is the address it would see if the edge proxy sent no client IP. This only reads the rate-limit counter.

```powershell
Set-Location $Laravel; php artisan tinker --execute="echo 'loopback_hits=' . (Illuminate\Support\Facades\RateLimiter::attempts(md5('customer-content'.'customer-content:127.0.0.1')) + Illuminate\Support\Facades\RateLimiter::attempts(md5('customer-content'.'customer-content:::1')));"
```

**How to read it:**

| Result                                                                          | Meaning                                                                                                             |
| ------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------- |
| Remaining drops on every call, including the spoofed one, and `loopback_hits=0` | **Pass.** Laravel sees the real client IP and ignores spoofed headers                                               |
| Remaining jumps back to the limit (`59`) on the spoofed call                    | **Finding:** client-supplied `X-Forwarded-For` is trusted. Anyone can bypass the per-IP limits, mobile app included |
| `loopback_hits` ≥ 3                                                             | **Finding:** every visitor is counted as `127.0.0.1`, so mobile users already share the per-IP limits today         |

**Run W3 only against the public `$Api` URL, never against `localhost`.** Laravel trusts loopback, so a local call with a spoofed header is _expected_ to reset. Checked on the local copy (`f289cde`):

- two loopback calls gave Remaining 59 → 58;
- the spoofed call gave 59;
- `loopback_hits=2`.

This confirms both the reading above and that the commands work.

### W4. Reverb handshake from the website origin (C6)

```powershell
curl.exe -sS -i --http1.1 --max-time 5 -H "Connection: Upgrade" -H "Upgrade: websocket" -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" -H "Origin: $WebOrigin" "$($ReverbUrl -replace '^wss://','https://' -replace '^ws://','http://')/app/${Key}?protocol=7&client=m1-check&version=8.4.0"
```

**Pass:** `HTTP/1.1 101 Switching Protocols`, then a frame containing `pusher:connection_established`.

- `pusher:error` with code `4009`: the website origin is not in `REVERB_ALLOWED_ORIGINS` (Blocker 4).
- A 404 or other non-101: the public Reverb URL or key is wrong, or the edge doesn't pass WebSocket upgrades.
- curl exiting with code 28 (timeout) at the end is normal.

Optional local comparison, which isolates the edge from Reverb itself (default port from `.env.example`):

```powershell
curl.exe -sS -i --http1.1 --max-time 5 -H "Connection: Upgrade" -H "Upgrade: websocket" -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" -H "Origin: $WebOrigin" "http://127.0.0.1:8080/app/${Key}?protocol=7&client=m1-check&version=8.4.0"
```

### W5. Deployed revision and configuration (C2, C3)

```powershell
Set-Location $Laravel; git rev-parse HEAD; git status --short; git merge-base --is-ancestor f289cde4ce1c05c6556466e2315f378589c168eb HEAD; "includes_f289cde=$($LASTEXITCODE -eq 0)"
```

```powershell
Select-String -Path "$Laravel\bootstrap\app.php" -Pattern "trustProxies"
```

```powershell
Set-Location $Laravel; php artisan tinker --execute="echo json_encode(['env'=>app()->environment(),'debug'=>config('app.debug'),'cache'=>config('cache.default'),'broadcast'=>config('broadcasting.default'),'otp_channel'=>config('otp.default_channel'),'reverb_origins'=>config('reverb.apps.apps.0.allowed_origins'),'cors_origins'=>config('cors.allowed_origins')]);"
```

```powershell
Set-Location $Laravel; php artisan route:list --path=api/v1/customer/content; php artisan route:list --path=broadcasting
```

**Pass:**

- HEAD includes `f289cde`, or a deliberate later commit.
- `git status` is clean, or every change is explained.
- `trustProxies` lists loopback only.
- `debug` is `false`.
- `cache` is not `array` (otherwise the W3 step 2 result means nothing).
- The OTP channel is a real channel, not `fake`, if this is the live backend.
- The routes are listed.

Nothing in this output is a secret.

### What Windows cannot settle

- **C7, the signed-in session:** it needs the staging account from Blocker 3.
- **The BFF-host checks:** hosting is not chosen yet.

So W1–W5 complete M1 for the deployed backend's public surface. The signed-in session is handled by acceptance criterion 6.

## M1 acceptance criteria

M1 is **complete** when all of these hold:

| #   | Criterion                                                                                                                                                         | Status                    |
| --- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------- |
| 1   | Local integration A1–A8 pass against real Laravel `main`                                                                                                          | ✅ Done                   |
| 2   | Source findings B1–B7 recorded                                                                                                                                    | ✅ Done                   |
| 3   | W1–W2 pass on the deployed API                                                                                                                                    | ⏳ Needs your Windows run |
| 4   | W3: no spoofing and no shared loopback IP, **or** each finding recorded with an approved fix                                                                      | ⏳ Needs your Windows run |
| 5   | W4–W5: deployed revision and configuration recorded; the Reverb handshake passes for the website origin, **or** the config change is recorded as pending approval | ⏳ Needs your Windows run |
| 6   | The signed-in session (C7) is verified on staging, **or** you accept it as the M2 entry gate, with a staging account requested                                    | ⏳ Your decision          |
| 7   | Blocker 1's remediation design is approved and the hosting layout is chosen (question 2 below)                                                                    | ⏳ Your decision          |

## Questions for you

1. **Merge PR #14?** Resolved: approved and merged at `82b1bb9`.
2. **Hosting layout for the IP boundary.** Run the BFF on the same machine as Laravel, or add the BFF's IP to Laravel's `trustProxies`?
   **Recommendation: same machine.** Laravel already trusts loopback (B2), so no Laravel change is needed and no remote address is ever trusted. Revisit with an exact private IP (separate approval) only if the BFF must move to another machine.
3. **Signed-in session (criterion 6).** Verify on staging before M1 closes, or accept it as the M2 entry gate?
   **Recommendation: accept it as the M2 entry gate.** M2 can't ship without it anyway, and it needs a staging instance that doesn't exist yet. Request the staging instance and QA account now so they are ready.
