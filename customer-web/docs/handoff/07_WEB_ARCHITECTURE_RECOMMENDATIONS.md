# 07 — WEB ARCHITECTURE RECOMMENDATIONS

These are recommendations, not requirements. The Flutter app is built with Riverpod, go_router, Dio, freezed, gen-l10n; none of that needs to be mirrored. What **must** carry over is behaviour (`02`, `05`) and the API contract (`04`).

## 1. Framework options and trade-offs

| Option | Pros | Cons | Fit |
|---|---|---|---|
| **Next.js (React, App Router)** + TanStack Query | SSR/SEO for public landing/terms/FAQ, huge ecosystem, good i18n (next-intl), easy deploy | The app is auth-gated (no guest browsing): SSR value is small; two runtime models (server/client) to reason about | Good if SEO/marketing pages matter |
| **React + Vite SPA** + React Router + TanStack Query | Simplest model for an auth-gated app; static hosting; fastest iteration | No SSR for landing pages unless added separately | **Good default for a pure customer app** |
| **Nuxt (Vue)** / **SvelteKit** | Excellent DX, built-in i18n/routing, small bundles | Smaller hiring pool for this team? (unknown) | Fine if the web dev prefers it |
| **Flutter Web** | Reuses the mobile code | Large payload, poor SEO/accessibility/RTL text selection, canvas rendering, not an independent codebase — **explicitly not what this project wants** | Not recommended |

**Recommendation:** TypeScript + a component framework of the developer's choice; **React + Vite or Next.js** are the safest. Decide with the question "do we need SEO/landing pages in this repo?" If yes → Next.js (public pages SSR, app pages client-rendered); if not → Vite SPA. Whatever is chosen: TypeScript strict, ESLint, Prettier.

## 2. Suggested structure (framework-agnostic)

```
src/
  app/ or routes/        route modules (see 03 route map)
  features/<name>/       auth, addresses, catalog, cart, checkout, orders, tracking, wallet, plus, notifications, profile, content
    api/                 endpoint functions + zod/valibot schemas + mappers
    components/  hooks/  state/
  shared/
    api/                 http client, envelope, errors, auth header, i18n header
    money/               decimal parse + format only (NO pricing logic)
    i18n/  theme/  ui/   design tokens + primitives
    realtime/            Reverb client wrapper
```
Mirror the Flutter rule: **UI never calls fetch directly**; features expose typed functions; no feature imports another feature's internals (go through `shared/`).

## 3. Authentication and session strategy (browser) — needs decisions

The mobile app uses `Authorization: Bearer <token>`; the token never expires; one active device. Browser options:

| Strategy | How | Pros | Cons / risks |
|---|---|---|---|
| **A. Bearer token in memory + `localStorage`/`sessionStorage`** | same API, no backend change | works today if CORS allows; simplest | XSS can steal the token; long-lived non-expiring token = high impact |
| **B. Token in memory only** (re-login on refresh) | safest client-side | poor UX | |
| **C. HttpOnly cookie session via a thin BFF** (the web project's own Node/edge proxy stores the token server-side and proxies `/api`) | token never reaches JS; **no CORS issues** (same origin) | extra infrastructure; the BFF must not add business logic | **Best security without backend changes** |
| **D. Laravel cookie/Sanctum SPA auth** | standard | **requires backend changes** (CSRF, stateful domains) — not available | do not assume |

**Recommendation:** start with **C (BFF/reverse proxy)** if deployment allows; otherwise **A with a strict CSP**, no third-party scripts, and short-lived storage (`sessionStorage`). Do not try mobile-only mechanisms: **FCM**, secure-storage plugins, and the dev OTP peek are not usable. **Open questions (`09` Q1–Q3): deployed CORS policy, allowed origins for Reverb, and whether the API will accept the website origin.** The local Laravel config is `allowed_origins:['*']`, `supports_credentials:false` — fine for Bearer headers, useless for cookies.

* `device_id`: generate a UUID once per browser profile and persist (needed by E02/E03/E05/E06); `device_name`: e.g. `Web · Chrome`. **A browser login ends the customer's mobile session (one active device).** Tell users; this is a backend rule, not a bug.
* Handle `401` globally: clear session, redirect to `/login`, show "session ended".
* Persist OTP challenge/registration token only in memory or `sessionStorage`; redirect to `/login` if missing.

## 4. API client layer
* One `http` module: base URL from env, sets `Accept: application/json`, `Accept-Language` from the current UI language, `Authorization` if present. Parse the envelope in **one place** (`status` can be `true|false|1|0`; real status = `statusCode` when HTTP is 200). Throw typed errors: `Unauthorized`, `Validation(fields?)`, `Business(status,message)`, `Server`, `Network`.
* Validate responses at the boundary with a schema library (zod/valibot) **tolerantly** (unknown fields ignored, missing optional fields allowed) — the deployed API differs from the local source. Log (dev only) when a response violates the schema.
* Money: parse as strings; centralise formatting (`shared/money`). Never `Number()` an amount.
* Pagination helper for `{key:[…], pagination}`.
* Idempotency: generate the checkout UUID when the checkout page mounts (as the app does) and reuse it for every retry from that page; do not invent other regeneration rules (server behaviour on key reuse with a changed payload is undocumented, `09` C13).
* No automatic retries on non-idempotent POSTs except the checkout (same key). No retry loops on OTP endpoints (429).

## 5. Server state and caching
* Use a query cache (TanStack Query / SWR / RTK Query). Suggested keys and invalidation:

| Data | Key | Invalidate on |
|---|---|---|
| profile | `me` | profile PATCH, address change, language change |
| addresses | `addresses` | address mutations (then `me` + catalog) |
| catalog (categories, branches, products, offers, sliders) | include **default address/city id** + language | address default change, language change |
| carts | `carts` | any cart mutation, checkout, 404 on a line |
| wallet | `wallet` | after checkout / refunds |
| orders | `orders:{scope}`, `order:{id}` | status events, cancel, rating |
| notifications | `notifications`, `unread` | read actions, realtime events |
| currencies | `currencies` | login/language |

* Language change: refetch everything localized; session change: clear the whole cache.

## 6. Cart state and server synchronisation
* **The server cart is the only cart.** Keep no local cart model beyond the cached `GET carts` response. Every mutation returns the updated cart: replace it in the cache; optionally optimistic UI for quantity (roll back on error).
* Show prices **only from the server** (preview / line prices); when PR #11 line prices are `null`, show no line price. Never compute subtotal/total/discount/delivery.
* Before checkout re-fetch carts and compare `preview.total` to the displayed total (as the app does).
* Cart badge = number of distinct stores (`storeId`) across carts.
* Poll `GET carts` on window focus; handle 404 (cart checked out in the mobile app).

## 7. Forms and validation
* Mirror client validations from `05` §4.9 (phone E.164, OTP length, names required, address label/line limits) **for UX only**; always display server errors (400 first-message / 422 `errors` map). Use react-hook-form/zod or similar. Never block on a client rule the server doesn't have.

## 8. RTL/LTR and i18n
* Library: next-intl / i18next / vue-i18n / Paraglide. Convert the Flutter ARB files (included: `web-handoff-resources/l10n/app_{ar,en}.arb`, 549 keys each, JSON with ICU placeholders `{phone}`, `{time}`, `{city}`, `{amount}`; skip mobile-only keys) — **do not retranslate**.
* Set `<html lang dir>`; Arabic default; persist choice; send `PATCH me {language}` when signed in so server-side messages follow.
* CSS logical properties; Tailwind `rtl:`/`ltr:` or logical utilities; mirror icons with a utility class; keep LTR isolates for phone/OTP/amount/order number.
* Fonts: Cairo (self-host, `font-display: swap`, subset Arabic + Latin).

## 9. Theme handling
* CSS variables for the tokens in `06`; `[data-theme="light|dark"]` plus `prefers-color-scheme` default; avoid flash of wrong theme (inline script before paint); persist in `localStorage`.

## 10. Browser geolocation and maps
* `navigator.geolocation.getCurrentPosition` **only on a user action or first open of the picker**, ask once, never re-prompt automatically (mirror the app); handle denied/unavailable with an explanation and keep the map usable. HTTPS required.
* Map library: **Leaflet** or **MapLibre GL** with **OpenStreetMap raster tiles** `https://tile.openstreetmap.org/{z}/{x}/{y}.png`; keep attribution "© OpenStreetMap contributors"; follow OSM tile usage policy (no heavy bulk use; consider a tile provider for production traffic). Fixed centre pin, drag to select, city check by E15 (404 = not served). Never save an address until the user confirms.

## 11. Realtime order tracking and notifications
* Reverb speaks the **Pusher protocol 7**: use `pusher-js` (or Laravel Echo + pusher-js) configured with the public app key, host, port, `forceTLS`, and `authEndpoint = {API}/api/v1/customer/broadcasting/auth` with header `Authorization: Bearer …` (the response is the raw `{auth}` JSON, not an envelope). Channels: `private-user.{id}`, `private-order.{id}`; events in `04` §12.
* On `order.status_changed`: **refetch `orders/{id}`**; apply `driver.location` to the map; dedupe events; leave `order.{id}` on delivered/cancelled; connect when the tab is visible, disconnect on `visibilitychange` hidden (the mobile rule); reconnect with exponential backoff and refetch REST state after reconnect.
* **Fallback:** if the socket cannot connect (origin policy, firewall), poll `GET orders/{id}` every 5–10 s while active and `GET notifications/unread-count` every 30–60 s. Tracking has no REST driver position, so the map shows "Waiting for driver location" without sockets.
* Notifications: in-page toasts from `BroadcastNotificationCreated` + inbox. **Web Push (VAPID/service worker) needs new backend support** — do not build until the backend offers it.
* Browser prerequisite to confirm with the backend team: Reverb `allowed_origins` include the website origin (browsers always send `Origin`; the mobile app does not).

## 12. Responsive design, accessibility, performance
* Breakpoints (suggested): 360 / 600 / 900 / 1200 / 1440. Mobile-first, then enhance for tablet/desktop (`06` §12).
* WCAG AA contrast with the tokens; focus rings; keyboard-operable carousels/modals; `aria-live` for form errors (as `AuthMessage` does); `prefers-reduced-motion` respected.
* Images: lazy-load, intrinsic sizes to avoid layout shift, SVG handled via `<img>`; fallback tiles.
* Performance: route-level code splitting, cache lists, virtualise long lists only if needed.

## 13. Error boundaries and states
* Route-level error boundary with Retry; query-level error + skeleton + empty states per `02` F50. Global handler for `Unauthorized`. Offline banner on `NetworkFailure`. Show the server `error` text verbatim (it is localized); never match on it.

## 14. Testing strategy
* **Unit:** money formatting, phone normaliser, envelope/error mapper, option-group validation, schema parsers against the fixtures in `04`.
* **Component:** forms (login/OTP/register/address/checkout), cart, option picker, in RTL+LTR and light+dark.
* **Contract tests:** run against a staging API with a **dedicated test account** (read-only paths first). Do not run destructive/real-order tests on production; never place real orders or payments in automated tests.
* **E2E (Playwright):** login (using the OTP method the QA environment provides — the dev OTP peek is local-only and must not ship), browse, add to cart, checkout on staging, track.
* **Visual:** Playwright screenshots in ar/en × light/dark at 3 widths.
* **Accessibility:** axe in CI.

## 15. Build, environments, deployment
* Env vars (public): `API_BASE_URL`, `REVERB_APP_KEY`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`. Obtain real values from the mobile/backend owners; **never commit secrets**; the Reverb app key is public, the app secret is server-only.
* Environments: local (against a local Laravel), staging, production. Production must use HTTPS/WSS.
* Hosting: static hosting/CDN for an SPA, or Node/edge for Next.js/BFF. Security headers + CSP (`connect-src` for API/Reverb/OSM tiles, `img-src` for backend images and tiles). Cache-busting hashed assets.
* CI: typecheck, lint, unit/component tests, build, Playwright on preview deployments.

## 16. Avoiding incompatible pricing/checkout logic (checklist)
1. No function in the web code multiplies price × quantity for anything the customer pays.
2. Totals shown = server fields, verbatim.
3. A feature that "needs" a calculation must first request a field from the backend.
4. Checkout always: reload cart → compare total → POST with `Idempotency-Key`.
5. Do not cache cart/preview beyond a few seconds without revalidation.
6. Cross-check any web/mobile numeric discrepancy against the server response, not against each other.

## 17. Parallel-development rules (summary — full text in `10`, section "Parallel-development rules")
Separate repos; shared existing API; **no unilateral breaking API changes**; no backend edits from the website project; agree versioned contract changes in writing; keep currency/business rules consistent; share changes to models and flows; independent UI implementations; the backend is the source of truth. **Handling endpoint discrepancies:** (1) reproduce with the exact request/response (redacted); (2) check `04`/OpenAPI/Flutter source; (3) write it up in `09` format (what you sent, what you got, what you expected); (4) **do not invent a field or silently change the request** — use the documented behaviour and raise it with the owner; (5) feature-flag any workaround and mark it temporary.
