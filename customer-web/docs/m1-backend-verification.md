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

## Windows Laragon results (2026-12-04, run by the owner)

These items are now verified against the deployed development backend, the Laragon host behind the Tailscale Funnel (`https://reem.tail182bf9.ts.net`).

| Check                    | Item   | Result                                                                                                                                       | Status                        |
| ------------------------ | ------ | -------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------- |
| W1 reachability          | C1     | The Laravel API is publicly reachable through the Funnel                                                                                     | ✅ Verified                   |
| W1 `/up` + TLS           | C1     | HTTP 200, TLS verification successful                                                                                                        | ✅ Verified                   |
| W2 FAQ (ar)              | C5     | HTTP 200, valid envelope, empty FAQ list                                                                                                     | ✅ Verified, same as local A1 |
| W2 terms (en)            | C5     | HTTP 404, content not published                                                                                                              | ✅ Verified, same as local A2 |
| W2 `me` signed out       | C5     | HTTP 401                                                                                                                                     | ✅ Verified, same as local A3 |
| W4 Reverb                | C6     | **HTTP 502**: nothing was listening on port 8085. The owner then started Reverb on `127.0.0.1:8085`; the handshake has **not been retested** | ❌ **Not verified**           |
| W0 exposure map          | C1, C6 | Not reported yet                                                                                                                             | ⏳ Pending                    |
| W3 visitor IP / spoofing | C4     | Not reported yet                                                                                                                             | ⏳ Pending                    |
| W5 revision + config     | C2, C3 | Not reported yet                                                                                                                             | ⏳ Pending                    |

**Findings:**

- **Reverb port.** The deployed development host runs Reverb on **8085**, not the 8080 in the repository docs. The W0 and W4 commands below now use 8085.
- **Reverb was down.** The 502 came from the Funnel, because the Reverb process wasn't running. Anything that depends on live updates (order tracking, admin realtime) was unavailable while it was down. Reverb on this host is a manually started process, with no supervisor. That is acceptable only for temporary development infrastructure, and production needs a supervised service.
- **Still open:** W4 retest, W0, W3, W5.

## Decisions (approved 2026-12-04)

1. **BFF location:** the BFF runs on the same host as Laravel, for staging and the first deployment.
   - BFF → Laravel traffic stays private.
   - The BFF port is never exposed to the internet.
   - Windows Laragon and the Tailscale Funnel are temporary development infrastructure. Production needs a properly secured server and reverse proxy.
2. **Shared-IP fix:** design and implement it in `customer-web/` only, with tests, on a dedicated branch and PR. → [PR #15](https://github.com/reemgeorges/Waffril/pull/15), not merged.
3. **Signed-in session:** moved to the **M2 entry gate**. M1 closes once W1–W5 are done, or their remaining limits are documented and accepted.

## Remaining blockers and proposals

### Blocker 1 — Per-IP limits shared by every website visitor (confirmed, A7) → fix in PR #15

**Rule.** A forwarding header is believed only when the TCP peer that sent it is a configured proxy. The visitor is the **rightmost address that is not a trusted proxy**. Everything to its left was written by someone untrusted and is ignored.

```
visitor ──HTTPS──▶ reverse proxy ──▶ BFF 127.0.0.1:8787 ──▶ Laravel (same host)
                   (same host)       trusts the proxy only   trusts 127.0.0.1/::1 (B2, unchanged)
```

**Implemented in PR #15 (`customer-web/bff/client-ip.ts`):**

- `BFF_TRUSTED_PROXIES` takes exact IPs or CIDRs. `*` and `/0` are refused. In production it is required, loopback or private only, and the BFF refuses to start otherwise.
- Untrusted peer: the peer is the visitor, and every client forwarding header is ignored.
- Trusted peer: the visitor is the rightmost untrusted `X-Forwarded-For` hop. A malformed hop falls back to the peer, which can only share a limit, never bypass one.
- The BFF sends exactly one `X-Forwarded-For`, computed by itself, on the proxy and the auth endpoints.
- Laravel's per-IP and per-phone limits are unchanged and authoritative.
- Laravel itself is unchanged: in the approved layout the BFF connects from `127.0.0.1`, which is already trusted.

**Evidence (local throwaway Laravel `main`, fake OTP channel, never a real OTP):**

| Scenario through the fixed BFF                                       | Result                                                |
| -------------------------------------------------------------------- | ----------------------------------------------------- |
| 6 visitors (127.0.0.60–65), 6 phones                                 | `200 200 200 200 200 200`: separate limits            |
| 1 visitor, 6 phones                                                  | `200 200 200 200 200 429`: 5/min per IP still applies |
| 1 visitor, 6 phones, a different spoofed `X-Forwarded-For` each time | `200 200 200 200 200 429`: no bypass                  |

**Automated tests (24 new or updated in PR #15):**

- `bff/client-ip.test.ts`: unit tests.
- `bff/app.test.ts`: app-level tests.
- `bff/proxy-chain.test.ts`: real TCP sockets, visitor → reverse proxy → BFF → recorder. These 5 tests fail without the fix.

**Hosting requirement (deployment time).** The reverse proxy sets `X-Forwarded-For` to its socket peer, for example nginx `proxy_set_header X-Forwarded-For $remote_addr;`. The BFF is then configured with `BFF_TRUSTED_PROXIES=127.0.0.1,::1`.

### Blocker 2 — Deployed backend unverified (C1–C6)

Run [W0–W5](#read-only-checks-for-the-windows-laragon-host) on the Laragon host and send the output. I'll interpret it and update this report.

### M2 entry gate (was Blocker 3) — Signed-in session (C7)

Before M2 starts:

- a separate **staging** environment;
- a dedicated QA customer;
- approved OTP delivery.

Then verify end to end through the BFF against staging:

- login;
- session cookies: HttpOnly, Secure, `__Host-`, rotation;
- token isolation: no token in the browser, in responses or in storage;
- logout, and 401 after revocation.

Never production OTP requests or real customer accounts.

### Blocker 4 — Reverb origin for the website (C3, C6)

If the deployed `REVERB_ALLOWED_ORIGINS` is not `*`, the website's **host name** must be added. That is a deployment configuration change, needing separate approval. It is needed only for live tracking, a later milestone, and doesn't block M2.

### Not blocking

- **Production session store:** chosen with production hosting.
- **429 message:** "Too Many Attempts." is Laravel's untranslated default. The website will show its own localized text and honour `Retry-After`.

## Read-only checks for the Windows Laragon host

These close C1–C6. Run them in **PowerShell** on the Laragon machine.

**Values already known from the repository and earlier sessions:**

- Laravel folder: `C:\laragon\www\Waffril`.
- Local API: `php artisan serve` on `127.0.0.1:8001`.
- Local Reverb: `127.0.0.1:8085`. Confirmed by the Windows run; the repository docs say `:8080`.
- Public URL (Tailscale Funnel): `https://reem.tail182bf9.ts.net`.

**Not recorded anywhere:** the public Reverb URL. W0 reads it from Tailscale and Laravel.

**Safety:**

- Every command is a GET, a WebSocket handshake, or a read of status, configuration or a counter.
- Nothing creates an account, requests an OTP or writes data.
- The Reverb app key is read into a variable and never printed. It is a public key, but there is no need to display it.
- No `.env` value or secret is printed.

Always type `curl.exe`: in Windows PowerShell 5.1, plain `curl` is `Invoke-WebRequest`.

### Setup (once per PowerShell window)

```powershell
$Api = "https://reem.tail182bf9.ts.net"
$Laravel = "C:\laragon\www\Waffril"
$CheckOrigin = "https://waffrli-web-check.invalid"   # a host that cannot exist: shows whether Reverb restricts origins at all
Set-Location $Laravel
php -v
```

If `php -v` fails, open the Laragon **Terminal** (or Laragon menu → Tools → Path → Add Laragon to Path, then open a new PowerShell window).

### W0. What is exposed, and where (C1, C6)

```powershell
tailscale funnel status
```

```powershell
tailscale serve status
```

```powershell
Get-NetTCPConnection -State Listen -LocalPort 8001,8085 -ErrorAction SilentlyContinue | Select-Object LocalAddress,LocalPort,OwningProcess
```

```powershell
php artisan tinker --execute="echo json_encode(config('reverb.apps.apps.0.options'));"
```

```powershell
$Key = (php artisan tinker --execute="echo config('reverb.apps.apps.0.key');" | Select-Object -Last 1).Trim(); "reverb key loaded: $([bool]$Key)"
```

What I'm looking for:

- Which Funnel paths map to `127.0.0.1:8001` (the API) and to `:8085` (Reverb).
- Whether 8001 or 8085 listen on `0.0.0.0`, which would mean anyone on the local network can reach them directly.
- The client-facing Reverb host, port and scheme. These are not secrets.

Then set the public Reverb URL from what W0 shows. For example, if Funnel serves Reverb on the same host:

```powershell
$ReverbUrl = "https://reem.tail182bf9.ts.net"   # adjust host/port to what W0 shows; use https:// for wss://
```

### W1. Reachability and TLS (C1)

```powershell
curl.exe -sS -o NUL -w "http=%{http_code} ip=%{remote_ip} tls_verify=%{ssl_verify_result} time=%{time_total}s\n" "$Api/api/v1/customer/content/faqs"
```

```powershell
curl.exe -sS -o NUL -w "up=%{http_code}\n" "$Api/up"
```

**Pass:** `http=200`, `tls_verify=0` and `up=200`.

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
- Terms: 200 with content, or 404 "not published yet", in the standard envelope.
- `me`: 401 with `"statusCode":401`.
- No HTML error page and no stack trace.

### W3. Which IP the deployed Laravel sees, and whether it can be spoofed (C4)

Run all three commands within 60 seconds. `203.0.113.7` is a reserved documentation address.

```powershell
1..2 | ForEach-Object { curl.exe -sS -o NUL -D - -H "Accept: application/json" "$Api/api/v1/customer/content/faqs" | Select-String "X-RateLimit-Remaining" }
```

```powershell
curl.exe -sS -o NUL -D - -H "Accept: application/json" -H "X-Forwarded-For: 203.0.113.7" "$Api/api/v1/customer/content/faqs" | Select-String "X-RateLimit-Remaining"
```

```powershell
php artisan tinker --execute="echo 'loopback_hits=' . (Illuminate\Support\Facades\RateLimiter::attempts(md5('customer-content'.'customer-content:127.0.0.1')) + Illuminate\Support\Facades\RateLimiter::attempts(md5('customer-content'.'customer-content:::1')));"
```

| Result                                                                          | Meaning                                                                                                                                      |
| ------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- |
| Remaining drops on every call, including the spoofed one, and `loopback_hits=0` | **Pass.** Laravel sees the real client IP and ignores spoofed headers                                                                        |
| Remaining jumps back to the limit (`59`) on the spoofed call                    | **Finding:** the Funnel passes client `X-Forwarded-For` through, and Laravel trusts it. Anyone can bypass per-IP limits, mobile app included |
| `loopback_hits` ≥ 3                                                             | **Finding:** every public visitor is counted as `127.0.0.1`, so mobile users already share per-IP limits                                     |

Run W3 **only against `$Api`**, never `localhost`: Laravel trusts loopback, so a local spoof is expected to reset. These commands were validated on the local copy of `f289cde`: loopback calls gave 59 → 58, a spoofed call gave 59, and `loopback_hits=2`.

### W4. Reverb handshake (C6)

```powershell
curl.exe -sS -i --http1.1 --max-time 5 -H "Connection: Upgrade" -H "Upgrade: websocket" -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" -H "Origin: $CheckOrigin" "$ReverbUrl/app/${Key}?protocol=7&client=m1-check&version=8.4.0"
```

Local comparison, which separates the Funnel from Reverb itself:

```powershell
curl.exe -sS -i --http1.1 --max-time 5 -H "Connection: Upgrade" -H "Upgrade: websocket" -H "Sec-WebSocket-Version: 13" -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" -H "Origin: $CheckOrigin" "http://127.0.0.1:8085/app/${Key}?protocol=7&client=m1-check&version=8.4.0"
```

How to read it:

| Result                                                      | Meaning                                                                                                                     |
| ----------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------- |
| `HTTP/1.1 101`, then `pusher:connection_established`        | Reverb is reachable, and it accepts **any** origin (`*`). Fine for development; production must list host names (Blocker 4) |
| `HTTP/1.1 101`, then `pusher:error` with code `4009`        | Reverb is reachable and origins are restricted. The website host must be added later (Blocker 4)                            |
| 404 or any other non-101 on the public URL, but 101 locally | The Funnel doesn't route or upgrade the Reverb path                                                                         |

A curl exit code 28 (timeout) at the end is normal. The URL contains the public key, so the command prints nothing secret. Mask the key if you paste the command line.

### W5. Deployed revision and configuration (C2, C3)

```powershell
git rev-parse HEAD; git status --short; git merge-base --is-ancestor f289cde4ce1c05c6556466e2315f378589c168eb HEAD; "includes_f289cde=$($LASTEXITCODE -eq 0)"
```

```powershell
Select-String -Path "$Laravel\bootstrap\app.php" -Pattern "trustProxies"
```

```powershell
php artisan tinker --execute="echo json_encode(['env'=>app()->environment(),'debug'=>config('app.debug'),'cache'=>config('cache.default'),'broadcast'=>config('broadcasting.default'),'otp_channel'=>config('otp.default_channel'),'reverb_origins'=>config('reverb.apps.apps.0.allowed_origins'),'cors_origins'=>config('cors.allowed_origins')]);"
```

```powershell
php artisan route:list --path=api/v1/customer/content; php artisan route:list --path=broadcasting
```

**Pass:**

- HEAD includes `f289cde`, or a deliberate later commit.
- `git status` is clean, or every change is explained.
- `trustProxies` lists loopback only.
- `debug` is `false`.
- `cache` is not `array` (otherwise W3's `loopback_hits` means nothing).
- The routes are listed.
- `otp_channel`: `fake` is acceptable only because this is development infrastructure.

All of this output is non-secret.

**If `git merge-base` fails** with "Not a valid commit name", the local checkout hasn't fetched `f289cde`. Run `git fetch origin main` first. It is read-only for the working tree.

### What Windows cannot settle

- **C7:** moved to the M2 entry gate (decision 3).
- **The BFF on its real host:** checked when staging exists.

## M1 acceptance criteria

M1 closes when all of these hold:

| #   | Criterion                                                                                  | Status                                                        |
| --- | ------------------------------------------------------------------------------------------ | ------------------------------------------------------------- |
| 1   | Local integration A1–A8 pass against real Laravel `main`                                   | ✅ Done                                                       |
| 2   | Source findings B1–B7 recorded                                                             | ✅ Done                                                       |
| 3   | The shared-IP fix is implemented with tests, in a separate PR                              | ✅ PR #15 (awaiting review, not merged)                       |
| 4   | W0–W2 pass on the deployed API, or each failure is recorded with a fix                     | 🟡 W1 and W2 ✅ verified; W0 pending                          |
| 5   | W3: no spoofing and no shared loopback IP, or each finding recorded with a proposed fix    | ⏳ Not reported yet                                           |
| 6   | W4–W5 recorded: Reverb reachability and origin policy, deployed revision and configuration | ❌ W4 502 (Reverb wasn't running), retest pending; W5 pending |
| 7   | Any limitation left from W0–W5 is documented here and accepted by you                      | ⏳ After the run                                              |
| —   | Signed-in session (C7)                                                                     | Moved to the M2 entry gate (decision 3)                       |
