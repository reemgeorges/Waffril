# M1 — backend connectivity and integration verification

Date: 2026-12-04. Backend revision checked: `main` at `f289cde` (merge of PR #13).

**Scope.** Read-only checks. Nothing was deployed. Laravel, Flutter and every database outside a disposable local SQLite file were left untouched. No real account, production OTP, order, payment or rating was created.

## Verdict

M1 is **partly verified**. Everything that can be checked against the real Laravel code passed, with one exception: a **rate-limit blocker**, which needs a decision before M2. The deployed server itself could not be reached from the build container (section 1). Its deployed configuration is therefore **unverified**: GitHub code does not prove what is live.

| #   | Area                                      | Result                                                       |
| --- | ----------------------------------------- | ------------------------------------------------------------ |
| 1   | Network reachability of the deployed API  | ⚠️ Not verifiable from here                                  |
| 2   | BFF ↔ Laravel contract (public endpoints) | ✅ Verified against real Laravel                             |
| 3   | Session and auth endpoints                | ✅ Signed-out paths / 🟡 signed-in path pending a QA account |
| 4   | Per-IP rate limits behind the BFF         | ❌ **Blocker** (reproduced)                                  |
| 5   | CORS                                      | ✅ Not needed (server-to-server)                             |
| 6   | Reverb / `broadcasting/auth`              | ✅ Proxy path / ⚠️ deployed origins unverified               |
| 7   | Browser security properties               | ✅ Verified in Chromium                                      |

## Method

| Component | What ran                                                                                                                                                                                                               |
| --------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Laravel   | `main` @ `f289cde` in a scratch worktree, `php artisan serve` on 127.0.0.1:8000. `APP_ENV=local`, SQLite, migrated and seeded, `OTP_DEFAULT_CHANNEL=fake`, broadcast/mail `log`, FCM and WhatsApp off. No `.env` file. |
| BFF       | `customer-web/bff/server.ts` on :8787, `BFF_API_ORIGIN=http://127.0.0.1:8000`, dev cookies                                                                                                                             |
| Website   | Vite on :5173, proxying `/api` and `/bff` to the BFF                                                                                                                                                                   |
| Tools     | `curl` and Playwright Chromium, against the website origin only                                                                                                                                                        |

## 1. Network

- The deployed host (the temporary Tailscale Funnel URL, which is not production hosting) is **blocked by the build container's network policy**: `curl` gives `CONNECT tunnel failed, response 403`. Changing that policy was declined, so no request reached the live server.
- **Required:** run the same read-only checks (section 2 table) from the machine that will host the BFF, against the real API host. Confirm there is no IP allowlist or WAF rule blocking server-to-server calls.

## 2. Public endpoints through the BFF

All requests went browser origin → Vite → BFF → Laravel.

| Request                                              | Result                                                                                                                                                   |
| ---------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `GET /api/v1/customer/content/faqs` (ar, en)         | 200, `{"data":{"faqs":[]},"status":true,"error":null,"statusCode":200}` with no FAQ rows; with one local test row, the FAQ page rendered it in ar and en |
| `GET /api/v1/customer/content/terms` (not published) | 404, "This page is not published yet." The web shows the not-published state                                                                             |
| `GET /api/v1/customer/me` signed out                 | 401, "Please sign in to continue."                                                                                                                       |
| Dev OTP path through the BFF                         | 404 (refused by the BFF; never sent to Laravel)                                                                                                          |

The envelope, status codes and localized messages match what `src/shared/api/envelope.ts` expects. No contract changes are needed.

## 3. Session

| Check                                                                        | Result                                                                              |
| ---------------------------------------------------------------------------- | ----------------------------------------------------------------------------------- |
| `GET /bff/session`                                                           | Issues only the CSRF cookie; no token in the body                                   |
| `POST /bff/auth/otp/verify` with a wrong code                                | 422, "The code is invalid or expired." passed through unchanged; no session created |
| `/orders` signed out (browser)                                               | Redirects to `/login?next=%2Forders`                                                |
| Signed-in flow (verify → session rotation → bearer upstream → 401 on revoke) | 🟡 **Not verified live.** Covered by `bff/app.test.ts` with a mocked Laravel        |

**Why the signed-in flow is pending.** Outside `APP_ENV=testing`, Laravel's `FakeOtpChannel` withholds the code. In `testing` it keeps the code only in the PHP process's memory. The only other route is the dev OTP endpoint, which is banned.

**Required:** a test environment with a QA test account and a QA OTP method (handoff `09`, item 3). Never production, never the dev endpoint.

## 4. Blocker: per-IP rate limits are shared by all visitors

**Evidence.** Six `POST auth/otp/request` calls, each for a **different** phone number:

| Path                                                               | Result                                                                                    |
| ------------------------------------------------------------------ | ----------------------------------------------------------------------------------------- |
| Through the BFF                                                    | Requests 1–5 → 200; request 6 → **429** `{"error":"Too Many Attempts.","statusCode":429}` |
| Directly from 127.0.0.1 with a distinct `X-Forwarded-For` per call | All 6 → 200                                                                               |

**Cause.** These Laravel limiters key on `$request->ip()` (`app/Providers/AppServiceProvider.php:170-189`):

| Limiter                              | Limit                            |
| ------------------------------------ | -------------------------------- |
| `customer-otp`                       | 5/min per IP + 3/min per phone   |
| `customer-otp-verify`                | 20/min per IP                    |
| `customer-content`                   | 60/min per IP                    |
| `customer-api` / `customer-checkout` | IP fallback only when signed out |

The BFF sends no `X-Forwarded-For`, so every visitor shares the BFF's IP. **At launch, five OTP requests per minute would serve the whole website.**

**Required changes.** Two parts, both needed:

1. **BFF (customer-web, no approval needed):** set `X-Forwarded-For` to the real client socket address. Overwrite, never append to, a client-supplied value, so it cannot be spoofed. Planned as the first M2 change, with tests.
2. **Laravel trust (deployment config, needs approval):** Laravel trusts proxies only at `127.0.0.1` and `::1` (`bootstrap/app.php:28`). Either:
   - **(a)** host the BFF on the same machine as Laravel, with no Laravel change; or
   - **(b)** add the BFF host's address to `trustProxies`, which is a Laravel code change and needs your approval.

**Minor.** The 429 message "Too Many Attempts." is Laravel's default, not localized. The web will show its own localized text for 429 and honour `Retry-After`.

## 5. CORS

`config/cors.php` allows `*` without credentials. The browser never calls Laravel directly, so CORS is irrelevant to the API. No change is needed.

## 6. Reverb (live tracking, a later milestone)

| Check                                                                             | Result                                                                                                                                                                                                                       |
| --------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `POST /api/v1/customer/broadcasting/auth` through the BFF (signed out, with CSRF) | 401 from Laravel. The path is proxied and the BFF will attach the session token when signed in. Route: `routes/api/v1/customer.php:50`                                                                                       |
| WebSocket origin                                                                  | The browser connects to Reverb **directly**, not through the BFF. `config/reverb.php:93-95` allows `REVERB_ALLOWED_ORIGINS` (`.env.example`: `*`), plus origin-less clients only if `REVERB_ALLOW_ORIGINLESS_CLIENTS` is set |
| Client events                                                                     | `accept_client_events_from` defaults to `none` (good)                                                                                                                                                                        |

**Required (deployment config, unverified):**

- If the deployed `REVERB_ALLOWED_ORIGINS` is a list rather than `*`, add the website's production origin.
- The website needs the public `REVERB_APP_KEY`, host, port and scheme. These are public values, never the secret.
- The deployed values could not be read (section 1).

## 7. Browser security properties (Chromium, ar and en)

- Cookies: only the CSRF cookie (non-HttpOnly, by design). No session cookie while signed out.
- `localStorage`: only `waffrli.language`.
- Every API call carries `Accept-Language`, and none carries `Authorization`.
- No cross-origin requests.

## Configuration changes required

| #   | Change                                                                  | Where                                  | Approval                                |
| --- | ----------------------------------------------------------------------- | -------------------------------------- | --------------------------------------- |
| 1   | Forward the real client IP as `X-Forwarded-For` (overwrite)             | `customer-web/bff`                     | Not needed (web code) — first M2 change |
| 2   | Trust the BFF as a proxy: same host **or** add its IP to `trustProxies` | Hosting decision / `bootstrap/app.php` | **Needed**                              |
| 3   | QA test environment, account and OTP method                             | Backend operations                     | **Needed**                              |
| 4   | Read-only checks from the BFF host against the real API                 | BFF host                               | Run when hosting is chosen              |
| 5   | Website origin in `REVERB_ALLOWED_ORIGINS` (if not `*`)                 | Deployed env                           | Later milestone                         |
| 6   | Production session store (e.g. Redis)                                   | Hosting                                | Decided with hosting                    |
