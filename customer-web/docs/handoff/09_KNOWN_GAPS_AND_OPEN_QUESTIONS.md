# 09 — KNOWN GAPS AND OPEN QUESTIONS

Categories: **[D]** uncertain / needs confirmation, **GAP** = backend does not offer it (do not invent), **DATA** = backend data issue. Send questions to the mobile developer / backend owner; record answers here.

## 1. Browser-specific blockers (confirm BEFORE building auth and realtime)

| # | Question | Why it matters | Known so far |
|---|---|---|---|
| Q1 | Does the **deployed** API allow the website origin via CORS (`Authorization`, `Accept-Language`, `Idempotency-Key`, `Content-Type` headers; methods incl. PATCH/PUT/DELETE; preflight)? | A SPA calling the API directly fails without it | Local `config/cors.php`: `paths:['api/*','sanctum/csrf-cookie']`, `allowed_origins:['*']`, `allowed_headers:['*']`, `supports_credentials:false`, `exposed_headers:[]` [B]. Deployed unknown. |
| Q2 | Deployed Reverb `allowed_origins` (env `REVERB_ALLOWED_ORIGINS`) and the public host/port/key to use from a browser | Browsers always send `Origin`; mobile does not | `config/reverb.php` default is `*` (env-driven); mobile needs `REVERB_ALLOW_ORIGINLESS_CLIENTS=true` locally [B]. Deployed value unknown |
| Q3 | Is `POST broadcasting/auth` callable from a browser origin with Bearer? | Tracking sockets | Same CORS question |
| Q4 | Token storage policy: is a BFF/proxy acceptable, or may the SPA hold the non-expiring token? | Security | No cookie/Sanctum SPA support assumed |
| Q5 | Multiple devices: the API enforces **one active device**. Is a web session allowed to log the mobile app out? | UX/support | Rule exists; web impact unknown |
| Q6 | Dev/staging environments and test accounts for the web team (the remote QA account is **shared** and orders/cart change under you) | Contract & E2E testing | Ask for dedicated accounts |
| Q7 | Web Push / notifications outside the tab | Feature parity | Not supported (FCM only) |

## 2. Contract uncertainties

| # | Item | Detail |
|---|---|---|
| C1 | **Local backend and its OpenAPI (2026-11-15) are outdated.** Routes used by Flutter but missing in the local checkout and OpenAPI: `GET sliders`, `PUT orders/{id}/rating`, `PUT orders/{id}/driver-rating`, per-line cart prices (PR #11). Local still has `POST products/{id}/rating`. | Contracts for those come from the Flutter parsers only. Confirm with the deployed OpenAPI. |
| C2 | Deployment of PR #11 (line prices) and PR #12 (order/driver ratings) on the live server was **unverified** at the last check (backend was offline) [memory notes]. Build both behind "field present?" checks. |
| C3 | Product option `quantity`: the app sends `1`; `max_quantity` exists. Multi-quantity options (e.g. extra cheese ×2) — are they intended? |
| C4 | Closed branch / `is_accepting_orders=false`: does the server refuse **add to cart** or only **checkout**? The app only relies on checkout refusal. |
| C5 | `orders` list `type` values beyond `scheduled`; scheduling UI does not exist in the app. |
| C6 | Payment `status` full value list (`pending, paid, …`) is not enumerated in the app; use `status_label`. |
| C7 | Terms `body` format (plain/Markdown/HTML) unknown → sanitise. |
| C8 | ~~Avatar constraints unknown~~ **Resolved [B]:** jpg/jpeg/png/webp, max 3072 KB, max 4000×4000 px. |
| C9 | `GET context`, `GET carts/{id}`, `DELETE me`: exist locally, unused by Flutter, unverified. |
| C10 | Exact rate limits (`customer-otp`, `customer-api`, `customer-checkout`) are server config; handle 429 gracefully. |
| C11 | Image hosts: demo URLs may point at `localhost`/`127.0.0.1` on dev servers; in the **local flavor only** the app rewrites those hosts to the configured API host, and **relative image URLs are resolved against the API base** (`lib/core/network/image_url.dart`); staging/prod URLs are used unchanged. Implement the same relative-URL resolution and check that production returns public absolute URLs. |
| C12 | Checkout `wallet_amount`: the app only sends the literal `"max"`. The server also accepts a decimal string (typed in the displayed denomination, converted server-side), `currency_id`, `scheduled_for` and `checkout_key`; none of these are exercised by the app → unverified from clients. |
| C13 | Idempotency window/behaviour when the same key is reused after a **different** payload: unknown. |

## 3. Backend GAPS (do not build around by inventing APIs)
No error codes · no app-config/force-update · no support/contact endpoint · no ETA and no REST driver position · no `is_favorite` · no branch distance/sort/open-now filter · no delivery-fee estimate before a cart exists · no guest browsing · **no coupons/promo codes · no reorder · no tips · no online payment gateway · no wallet top-up/withdrawal** · PLUS cannot be purchased in-app · no driver phone/plate · no order scheduling UI.
Backend proposal docs exist in the Flutter repo: `docs/backend-proposals/` (e.g. `2026-11-22-cart-line-prices.md`).

## 4. Data issues (backend data, not app bugs)
* **PLUS store-discount limits** (`max_discount`, `min_order`) for some stores look like pre-redenomination amounts (e.g. "6 SYP"); the app shows them as received.
* The remote QA account is used concurrently by someone else; carts/orders/PLUS state can change independently of your tests.

## 5. Deliberate product decisions that look like bugs
* **Minimum order text is not shown on Home store cards** (removed 2026-12) — the **rule still applies at checkout**.
* **Order "preparing" step does not exist** (not a status).
* **One order per branch cart** (no combined multi-store payment).
* **Order/driver ratings replaced product ratings** in the UI.
* **Address "Work" removed from new-address choices** (legacy labels still readable/editable).
* Search under 2 characters does nothing.
* Opening the notifications screen does not mark everything read.

## 6. Mobile-only items with no web equivalent (skip or adapt)
FCM push (E58/E59), secure storage plugins, Android notification channels, system back/gestures, onboarding photo carousel, the dev OTP peek (`X-Dev-Token`) — **never ship**.

## 7. Things this package cannot give you
* The OpenAPI spec and `examples.json` (real sample payloads) — in the Laravel repo.
* Fonts, icons, illustrations, auth artwork, onboarding photos — in the Flutter repo `assets/`.
* ARB translation files — in the Flutter repo.
* Staging/prod URLs, Reverb key/host — from the owners (not committed; they live in git-ignored `env/*.json`).
* A working backend and a test account.

## 8. How to report a discrepancy
```
Endpoint:        <ID, method, path>
Environment:     <local|staging|prod>, date
Request sent:    <headers (no token), body>
Response got:    <status, redacted body>
Expected (doc):  <section in 04/05>
Impact:          <screen/feature>
Workaround:      <temporary, flagged, reversible>  (never an invented field)
```

## 9. Browser-specific requirements checklist (audit 2026-12-03)

| Area | Requirement for the website | Verified? |
|---|---|---|
| **Auth** | Bearer token in `Authorization`; token never expires; one active device; no cookie/Sanctum SPA flow assumed. Choose BFF (best) or SPA storage (`07` §3). | Mechanism [A,B]; browser strategy undecided (Q4) |
| **CORS** | Preflight must allow origin of the website, headers `Authorization, Accept, Accept-Language, Content-Type, Idempotency-Key`, methods `GET POST PUT PATCH DELETE`. Local config: `api/*`, origins `*`, headers `*`, credentials false, no exposed headers. | Local only [B]; deployed unknown (Q1) |
| **Reverb / WebSocket** | `wss` to the Reverb host with the public app key; `pusher-js` (Pusher protocol 7) with `authEndpoint = {API}/api/v1/customer/broadcasting/auth` + Bearer header; browser sends `Origin` → must be allowed by `REVERB_ALLOWED_ORIGINS`; auth response is the raw `{auth}` JSON. Channels `private-user.{id}`, `private-order.{id}`. | Protocol [A,B]; deployed origin policy, host/port unknown (Q2, Q3) |
| **Geolocation** | `navigator.geolocation` needs HTTPS and a user gesture/consent; ask once; handle denied/unavailable; never auto-save a location; point must pass `POST cities/detect`. | Mobile behaviour [A]; browser behaviour is a recommendation |
| **Maps** | OSM raster tiles `https://tile.openstreetmap.org/{z}/{x}/{y}.png` + attribution "© OpenStreetMap contributors"; CSP `img-src` must allow the tile host; respect OSM tile policy. | [A] mobile uses same tiles |
| **Notifications** | No FCM in browsers. Use Reverb `BroadcastNotificationCreated` + polling (`notifications/unread-count`). Web Push would need backend work (not available). | Backend has no web-push route [B] |
| **Images** | Backend image URLs may be relative (resolve against API base) or SVG; allow in CSP `img-src`. | [A] |
| **Cookies / CSRF** | None used by the API; do not enable credentials mode. | [B] |
| **Rate limits** | Handle 429 on OTP, checkout, search; no automatic retries. | Routes [B]; limits unknown |

## 10. Audit log (2026-12-03)
* All 62 endpoint paths/methods were re-checked against Flutter repositories and `routes/api/v1/customer.php`; 59 also appear in the local OpenAPI. E27, E52, E53 are absent from the OpenAPI and local routes.
* Server validation limits were added to `04` from the Laravel FormRequests/controllers (read-only).
* Fixture-based corrections: order `type_label`, `currency{symbol,decimals}`, `status_history[].from_label`, checkout `message`.
* ARB key count corrected to 549 (was "~616").
* The "one UUID per attempt" wording was corrected to match the code (one UUID per checkout screen instance).
* Feature-to-endpoint cross references (02 ↔ 04 ↔ 08 ↔ 10) were checked; no feature without an endpoint mapping other than the client-only ones (F01, F45–F52 partly).
