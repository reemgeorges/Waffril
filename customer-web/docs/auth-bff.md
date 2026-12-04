# Customer web — authentication design (option B: BFF)

Status: **implemented in M0** (`bff/`, `src/shared/auth/`).

It is covered by:

- the BFF tests in `bff/app.test.ts`;
- client tests in `src/shared/api/http.test.ts` and `src/app/app.test.tsx`.

**Not deployed.** The production session store and hosting are decided after M1.

## Why a BFF

The Laravel customer API issues **Sanctum bearer tokens that do not expire**, one active device per customer (handoff 04 §2). A website must not keep such a token where JavaScript can read it, so `localStorage`, `sessionStorage` and readable cookies are all ruled out. Laravel's cookie/SPA mode would require backend changes, which are out of scope.

So a small server on the **same origin** as the website keeps the token and attaches it on the server side. It is the only component that talks to Laravel.

## Request flow

The browser only ever calls the website's own origin. Only the BFF talks to Laravel.

| Browser call (same origin)       | What the BFF does                                                                                            | Laravel call                 |
| -------------------------------- | ------------------------------------------------------------------------------------------------------------ | ---------------------------- |
| `GET /bff/session`               | Returns `{authenticated, registrationPending, csrfToken}` and issues the CSRF cookie. Never returns a token. | none                         |
| `POST /bff/auth/otp/verify`      | Calls Laravel, keeps the token server-side, returns `{status, user}`                                         | `auth/otp/verify` (E02)      |
| `POST /bff/auth/recovery/verify` | Same                                                                                                         | `auth/recovery/verify` (E05) |
| `POST /bff/auth/register`        | Injects the server-held registration token                                                                   | `auth/register` (E03)        |
| `POST /bff/auth/logout`          | Calls Laravel, then always destroys the local session                                                        | `auth/logout` (E06)          |
| `* /api/v1/customer/<path>`      | Adds `Authorization: Bearer <token>` from the session                                                        | `/api/v1/customer/<path>`    |
| `* /api/*` (anything else)       | Refuses with 404                                                                                             | none                         |

## Rules (all enforced in code and tests)

### Tokens

- The Sanctum token and the `registration_token` are stored only in the server-side session record.
- They are stripped from every response.
- They are never logged.
- `/api/v1/customer/auth/{otp/verify, register, recovery/verify, logout}` are **refused on the raw proxy (404)**, so a token-returning response can never pass through it.

### Session cookie

- `__Host-waffrli_session`: HttpOnly, Secure, SameSite=Lax, `Path=/`, no `Domain`.
- The value is a random 256-bit id with no meaning; the token is not in it.
- The session id is **rotated** whenever privilege changes (verify, register), which prevents session fixation.

### Session lifetime

- Idle timeout: 7 days (`BFF_SESSION_IDLE_SECONDS`).
- Absolute maximum: 30 days (`BFF_SESSION_MAX_SECONDS`), checked on every request.

### CSRF

Every unsafe method (POST/PUT/PATCH/DELETE) needs **both** of these, or it is refused with 403 before Laravel is called:

- an `Origin` that exactly matches `BFF_ALLOWED_ORIGINS`;
- a double-submit token: the `X-CSRF-Token` header must equal the `__Host-waffrli_csrf` cookie (random 256-bit, compared in constant time).

The SPA receives the token from `GET /bff/session` and keeps it in memory. `SameSite=Lax` is an extra layer on top of this, not the only protection.

### 401 handling

- When Laravel answers 401 (as HTTP 401, or HTTP 200 with `statusCode: 401`), the BFF deletes the session and clears the cookie. This happens when the token was revoked or replaced on another device.
- The SPA's global 401 handler then:
  1. marks the session anonymous;
  2. drops all cached customer data (public content stays);
  3. shows the app's `sessionEnded` message on the login page.

### Header allowlist

- **Upstream:** only `Accept`, `Accept-Language`, `Content-Type` and `Idempotency-Key` are forwarded. Browser `Cookie` and `Authorization` headers are never forwarded. Nor are any client forwarding headers (`X-Forwarded-*`, `Forwarded`, `X-Real-IP`). The BFF adds its own single `X-Forwarded-For` (see [Visitor IP and the proxy chain](#visitor-ip-and-the-proxy-chain)).
- **Downstream:** Laravel's `Set-Cookie` is never forwarded. Only `Content-Type`, `Retry-After` and the rate-limit headers pass.

### Other safeguards

- **Device id:** the BFF generates `web-<random>` per browser session and sends it as `device_id`. A client-supplied value is ignored.
- **Pass-through only:** bodies and envelopes are forwarded unchanged, and the BFF contains no business logic. The only exception is that the auth endpoints replace `data` with `{status, user}` / `{status, expires_in}`.
- **Size and time limits:** a request body limit (`BFF_MAX_BODY_BYTES`, 6 MB for the avatar upload) and an upstream timeout (`BFF_UPSTREAM_TIMEOUT_MS`). Redirects are never followed.
- **Responses:** sent with `Cache-Control: no-store`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`.
- **Fail-closed configuration:** with `NODE_ENV=production`, the BFF refuses to start if any of these hold:
  - insecure cookies are enabled;
  - the upstream is not https;
  - the allowed origins are missing or not https;
  - only the in-memory session store is available (the case in M0).

## Visitor IP and the proxy chain

Laravel rate-limits per client IP:

- OTP request: 5/min per IP, plus 3/min per phone;
- OTP verify: 20/min per IP;
- public content: 60/min per IP.

The BFF is Laravel's only caller. Without help, Laravel would see one address for every website visitor, and all visitors would share those limits. This was reproduced in M1: the 6th OTP request from 6 different visitors got 429.

**Approved layout (staging and the first deployment):**

```
visitor ──HTTPS──▶ reverse proxy ──▶ BFF 127.0.0.1:8787 ──▶ Laravel (same host, private)
                   (same host)       trusts only the        trusts only 127.0.0.1 / ::1
                                     proxy's address        (bootstrap/app.php, unchanged)
```

- The BFF port is never exposed to the internet: it listens on `127.0.0.1` only.
- BFF → Laravel stays on the host.
- The current Windows Laragon machine and its Tailscale Funnel are temporary development infrastructure, not production hosting.

**Rules (`bff/client-ip.ts`, enforced in code and tests):**

1. A forwarding header is believed only when the TCP peer is listed in `BFF_TRUSTED_PROXIES`. From any other peer, the peer itself is the visitor, and every forwarding header is ignored.
2. From a trusted peer, the visitor is the **rightmost** `X-Forwarded-For` address that is not itself a trusted proxy. Addresses further left were written by someone untrusted and are ignored.
3. Each hop must be a bare IP. If a hop the BFF would rely on is malformed, it falls back to the peer. The worst case is a shared limit, never a bypass.
4. The BFF sends Laravel **exactly one** `X-Forwarded-For` value that it computed itself. It never appends to, or passes on, a client value.
5. `BFF_TRUSTED_PROXIES` takes exact IPs or CIDR ranges. `*` and `/0` are refused. In production it is **required**, and every entry must be loopback or private, so the BFF refuses to start otherwise.
6. Laravel's own limits are unchanged and stay authoritative. The BFF adds no rate limiting of its own.

**What the reverse proxy must do:**

- Set `X-Forwarded-For` to the socket peer. In nginx: `proxy_set_header X-Forwarded-For $remote_addr;`. Appending (`$proxy_add_x_forwarded_for`) is also safe because of rule 2, but overwriting is clearer.
- Behind a CDN, the reverse proxy itself must restore the visitor from the CDN's header, trusting only the CDN's published ranges (nginx `set_real_ip_from` + `real_ip_header`). The BFF still trusts only the local reverse proxy.

**What Laravel needs:** nothing, in the approved layout. The BFF connects from `127.0.0.1`, which `trustProxies` already trusts. If the BFF ever runs on another host, that host's exact private IP must be added to `trustProxies`. That is a Laravel change needing separate approval. Never `*`.

**Tests:**

- `bff/client-ip.test.ts`: parsing, normalisation, rightmost-untrusted resolution, malformed chains, production restrictions.
- `bff/app.test.ts`: the single upstream value, on the proxy and the auth endpoints; client `Forwarded` and `X-Real-IP` dropped; fail-closed config.
- `bff/proxy-chain.test.ts`: real TCP sockets, with visitor `127.0.0.9` → reverse proxy → BFF → recorder. It covers overwrite and append proxies, spoofed headers, direct access to the BFF port, and distinct visitors staying distinct.

## Development mode

`BFF_INSECURE_DEV_COOKIES=true` drops `Secure` and the `__Host-` prefix so that `http://localhost:5173` works. Vite proxies `/api` and `/bff` to the BFF (`:8787`), so even in development the browser makes no cross-origin calls.

## Open items before real integration (M1 gate)

These depend on the **shared backend**. None of them changes Laravel code. The first three come from the handoff's `09` Q1–Q4; the last is new.

1. **Server-to-server access.** The BFF calls Laravel from a server, so browser CORS does not apply to the API. Confirm that the deployed API accepts these calls: no IP allowlist or WAF rule blocking them. **Visitor IP: resolved** by [Visitor IP and the proxy chain](#visitor-ip-and-the-proxy-chain), using the approved same-host layout.
2. **Reverb (live tracking, a later milestone; compatibility checked in M1).** `REVERB_ALLOWED_ORIGINS` must include the website origin, and `broadcasting/auth` (E62) must be proxied by the BFF with the session token. Not built in M0.
3. **A test environment and test account** with a QA OTP method. Never the dev OTP endpoint, never production.
4. **Production session store.** A shared, persistent store (e.g. Redis with TTLs) behind the `SessionStore` interface, chosen together with hosting after M1.

## Out of scope

- Cookie or Sanctum SPA mode in Laravel: it requires backend changes.
- Web Push.
- Guest browsing.
- Storing anything sensitive in the browser.
