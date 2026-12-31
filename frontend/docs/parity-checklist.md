# Customer web: parity matrix

This tracks the website against the Flutter app, using the handoff's
[02_FEATURE_INVENTORY.md](handoff/02_FEATURE_INVENTORY.md) and
[08_MOBILE_WEB_PARITY_CHECKLIST.md](handoff/08_MOBILE_WEB_PARITY_CHECKLIST.md).
The handoff copy stays read-only.

**How to read the evidence columns**

- **Built**: the feature exists in the website and is wired to the real
  endpoint shape.
- **Mocked tests**: Vitest (MSW) and Playwright, both on JSON captured from a
  **local, throwaway** Laravel. They prove the UI against real shapes, **not**
  integration with the deployed server.
- **Local chain**: exercised in a real browser through nginx (TLS) → BFF
  (`NODE_ENV=production`, Redis sessions) → the local throwaway Laravel, with
  local Reverb. Still **not** the deployed server.
- **Deployed**: run against `reem.tail182bf9.ts.net`. Apart from the public M1
  checks, everything is **⏳ staging-dependent**: it needs a staging backend, a
  QA customer and approved OTP delivery.

**Legend:** ✅ yes · ⏳ staging-dependent · ➖ not applicable · ⚠️ deviation
(explained below)

## Features

| ID  | Feature (priority)                        | Built | Mocked tests                  | Local chain | Deployed            | Web route / notes                                                                                                                                             |
| --- | ----------------------------------------- | ----- | ----------------------------- | ----------- | ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| F01 | Onboarding → landing (LATER)              | ✅    | ✅ e2e, axe                   | ✅          | ⏳                  | `/` signed out. App copy, no onboarding photos (rights unconfirmed)                                                                                           |
| F02 | Phone login (MUST)                        | ✅    | ✅                            | ➖ ¹        | ⏳                  | `/login`: country select, E.164 normaliser, inline invalid error without an API call                                                                          |
| F03 | OTP verify / resend (MUST)                | ✅    | ✅                            | ➖ ¹        | ⏳                  | One LTR input, `one-time-code` autofill, auto-submit at 6 digits, countdown, expiry, change number                                                            |
| F04 | Registration (MUST)                       | ✅    | ✅                            | ➖ ¹        | ⏳                  | Names step; 422 → "Verify again"; resumes when `registrationPending`                                                                                          |
| F05 | Recovery (SHOULD)                         | ✅    | ✅                            | ➖ ¹        | ⏳                  | 409 dialog → E04/E05                                                                                                                                          |
| F06 | Session, one active device (MUST)         | ✅    | ✅                            | ✅          | ⏳                  | BFF session in Redis; any 401 ends it with the "session ended" notice                                                                                         |
| F07 | Logout (MUST)                             | ✅    | ✅ (BFF)                      | ⏳          | ⏳                  | Account page, confirm dialog; BFF clears its session even if Laravel fails                                                                                    |
| F08 | Account and profile (MUST/SHOULD)         | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/account`, `/account/profile`: names, email (clearable)                                                                                                      |
| F09 | Avatar (SHOULD)                           | ✅    | ✅ (BFF multipart)            | ⏳          | ⏳                  | jpeg/png/webp ≤ 3 MB checked before upload; remove                                                                                                            |
| F10 | Email verification (SHOULD)               | ✅    | ✅ e2e render                 | ⏳          | ⏳                  | Send code, enter code                                                                                                                                         |
| F46 | Settings (MUST)                           | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/account/settings`: language (local + `PATCH me`), theme, display currency                                                                                   |
| F11 | Delivery location (MUST)                  | ✅    | ✅ e2e                        | ✅          | ⏳                  | Header location line; no address → call to action; Leaflet + OSM picker, fixed centre pin, GPS                                                                |
| F12 | Addresses (MUST)                          | ✅    | ✅                            | ✅          | ⏳                  | `/account/addresses`: Home/custom label, create, edit, default, delete; 422 outside cities shown                                                              |
| F13 | Cities and detection                      | ✅    | ✅                            | ✅          | ⏳                  | City chips; detect 404 = outside every city → Confirm disabled                                                                                                |
| F14 | Home (MUST)                               | ✅    | ✅ e2e                        | ✅          | ⏳                  | Search, sliders, categories, suggested and more stores, featured offers, discover sections                                                                    |
| F15 | Store categories                          | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/categories` → filtered store list; "Explore stores" card                                                                                                    |
| F16 | Suggested stores                          | ✅    | ✅ e2e                        | ✅          | ⏳                  | First page of `branches`, like the app (no ranking in the backend)                                                                                            |
| F17 | Store list and filtering (MUST)           | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/stores?category=&q=`, load more                                                                                                                             |
| F18 | Store details                             | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/stores/:id`: hours, sections with subsections (E22 tree), product search                                                                                    |
| F19 | Open / closed                             | ✅    | ✅ e2e                        | ✅          | ⏳                  | Open/closed chip; closed or non-accepting stores are shown, the server refuses checkout                                                                       |
| F20 | Product browsing (sections + subsections) | ✅    | ✅ e2e                        | ✅          | ⏳                  | Section and subsection chips (nested with the E22 tree), product search, availability                                                                         |
| F21 | Product details                           | ✅    | ✅                            | ✅          | ⏳                  | `/stores/:b/products/:p`: informational "Estimated total" like the app; the cart then shows the server total                                                  |
| F22 | Product options                           | ✅    | ✅ unit + UI                  | ✅          | ⏳                  | Radio/checkbox rules mirror the app; required single choice pre-selected; server is final                                                                     |
| F23 | Favorites                                 | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/favorites`, heart buttons (optimistic, state derived from E28)                                                                                              |
| F24 | Search                                    | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/search?q=`: 2–60 characters, stores and products                                                                                                            |
| F25 | Offers                                    | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/offers` and the home section                                                                                                                                |
| F26 | Cart (MUST)                               | ✅    | ✅                            | ✅          | ⏳                  | `/cart`: quantity, remove, clear; 404 → reload carts; server prices only                                                                                      |
| F27 | Grouping by store (MUST)                  | ✅    | ✅ e2e                        | ✅          | ⏳                  | One server cart per branch, grouped by store, checkout per cart; the badge counts stores                                                                      |
| F28 | Checkout (MUST)                           | ✅    | ✅                            | ✅ render ² | ⏳ never production | `/checkout/:cartId`: one Idempotency-Key per screen reused on retry; cart re-read; price-change stop; cash + optional wallet "max"; PLUS free delivery; notes |
| F29 | Delivery fee and minimum order            | ✅    | ✅                            | ✅          | ⏳                  | Server `preview` only; blockers in backend order                                                                                                              |
| F30 | Promotions and discounts                  | ✅    | ✅                            | ✅          | ⏳                  | Offer and PLUS discounts from the server; no coupons (no backend support)                                                                                     |
| F31 | PLUS membership (SHOULD)                  | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/plus`: plans, membership, program; only server-built `https://wa.me` links open                                                                             |
| F32 | PLUS requests                             | ✅    | ✅ e2e render                 | ⏳          | ⏳                  | History + new/renew/change/cancel/custom request                                                                                                              |
| F33 | PLUS eligible discounts                   | ✅    | ✅ e2e                        | ✅          | ⏳                  | Fixed amounts and caps shown as numbers (no currency in the API)                                                                                              |
| F34 | Wallet                                    | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/wallet`: balances, transactions; no top-up (none in the backend)                                                                                            |
| F35 | Payments and refunds                      | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/wallet` tabs                                                                                                                                                |
| F36 | Order history                             | ✅    | ✅ e2e                        | ✅          | ⏳                  | `/orders`: Active / Completed / Cancelled                                                                                                                     |
| F37 | Order details                             | ✅    | ✅                            | ✅          | ⏳                  | `/orders/:id`: items `{ar,en}`, amounts, payments, refunds, history, cancellation requests                                                                    |
| F38 | Status lifecycle                          | ✅    | ✅                            | ✅          | ⏳                  | Progress steps; "driver changed" event; no "preparing" status                                                                                                 |
| F39 | Cancel / cancellation request             | ✅    | ✅                            | ⏳          | ⏳                  | `can_cancel` → cancel; `can_request_cancellation` → request; optional reason                                                                                  |
| F40 | Live tracking (MUST/SHOULD)               | ✅    | ✅ unit                       | ✅ ³        | ⏳                  | Reverb `private-order.{id}` + REST re-read; polling fallback 10 s (60 s while live), meeting the app's "within 10 s" rule; driver map                         |
| F41 | Driver info                               | ✅    | ✅ e2e                        | ✅          | ⏳                  | First name and vehicle only (all the API has)                                                                                                                 |
| F42 | Order rating                              | ✅    | ✅                            | ⏳          | ⏳ ⁴                | `PUT orders/{id}/rating`; edit; never the removed product rating                                                                                              |
| F43 | Driver rating                             | ✅    | ✅                            | ⏳          | ⏳ ⁴                | `PUT orders/{id}/driver-rating`; auto-prompt once after a live delivery                                                                                       |
| F44 | Notifications inbox                       | ✅    | ✅                            | ✅          | ⏳                  | `/notifications`: by date, unread badge, routes by event, explicit mark-read                                                                                  |
| F45 | Push                                      | ➖ ⚠️ | ✅ (BFF blocks device-tokens) | ✅          | ⏳                  | In-page toasts from Reverb + unread polling; no Web Push (needs backend work)                                                                                 |
| F52 | Realtime connection                       | ✅    | ✅ unit                       | ✅ ³        | ⏳                  | Connected only while visible; dedupe; REST re-read on reconnect                                                                                               |
| F47 | Arabic / English                          | ✅    | ✅                            | ✅          | ⏳                  | App ARB copy; RTL/LTR; Latin digits; LTR isolation for phones, numbers, money                                                                                 |
| F48 | Light / dark                              | ✅    | ✅                            | ✅          | ⏳                  | No flash (pre-paint script); dark theme passes axe                                                                                                            |
| F49 | Currency presentation                     | ✅    | ✅                            | ✅          | ⏳                  | Server strings formatted only; no arithmetic                                                                                                                  |
| F50 | Loading / empty / error                   | ✅    | ✅                            | ✅          | ⏳                  | Skeletons, empty states, error + Try again on every query; rate-limit message                                                                                 |
| F51 | Terms / FAQ                               | ✅    | ✅                            | ✅          | ✅ M1 W2            | `/terms` (404 = not published), `/faq`                                                                                                                        |

Notes:

1. Login was not driven on the local chain. No OTP was requested anywhere,
   and the dev OTP endpoint is never used. The local-chain session was created
   by a scratch script that stores a token minted on the throwaway Laravel in
   the local Redis. That script is not committed.
2. The checkout page rendered with the real local cart and passed axe. No
   order was placed on the local chain. Idempotency and the price-change stop
   are covered by mocked tests only.
3. A status change on the local backend reached the open order page in about
   0.4 s: WebSocket through `/app` on the same origin, channel auth through
   the BFF, then one REST re-read.
4. The deployed backend's rating endpoints (backend PR #12) are unverified.

## Synchronised with the customer app on 2026-12-31

Compared screen by screen with the app's source and golden screenshots. The app's texts come from its
ARB files (`frontend/resources/l10n`, 662 keys).

- Home: section order, restaurant offers row, category wheel; `/restaurant-offers` and `/stores/:id/packages/:packageId`.
- Store: header card, category tabs with Offers, package cards, option quantities.
- Cart and checkout: `expected_total` is sent, recovery of a checkout whose answer was lost, delivery or
  self-pickup as the server offers it, PLUS hint.
- Orders: status and date filters (`status`, `from`, `to`), pickup code card with countdown and stages, tracking steps.
- Account: tiles and rows, contact information (`/contact`), settings with currency cards and the privacy section,
  notification ages, phone field, WhatsApp help on the code step, PLUS request tiles.

## Deviations (documented, not silent)

| Item              | Website behaviour                                             | Why                                                                              |
| ----------------- | ------------------------------------------------------------- | -------------------------------------------------------------------------------- |
| F45 push          | In-page toasts + unread polling                               | Web Push needs a backend subscription endpoint that does not exist               |
| Driver position   | Never shown (the old map was removed)                         | The backend stopped sending it to customers; the app has no driver map either    |
| Bottom bar        | Stays on inner pages                                          | A browser has no app shell; it keeps every section one tap away                  |
| Pickup code       | Needs a connection                                            | The app keeps an offline copy in secure storage; a browser has no equivalent     |
| Muted text colour | `#5d6c72` instead of the app's `#65747a` on light backgrounds | WCAG AA contrast (4.5:1); the app's value measures 4.32:1 on the page background |
| Onboarding photos | Not used                                                      | Image rights unconfirmed; licensed branding only                                 |

## Cross-cutting acceptance

| Item                                                                   | Status                                                                                                                    |
| ---------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| No "Under construction" placeholder                                    | ✅ placeholder page and keys removed; e2e asserts none on 20 signed-in pages                                              |
| No token in the browser (no bearer, no registration token, no storage) | ✅ BFF design + unit/e2e tests                                                                                            |
| No dev OTP bypass; dev endpoint never called                           | ✅ lint ban + BFF block + local check (404 through nginx)                                                                 |
| Server is the pricing authority                                        | ✅                                                                                                                        |
| No horizontal scroll at 360 / 390 / 768 / 1280 / 1440 px               | ✅ e2e (mocked) and local chain (120 page views)                                                                          |
| axe WCAG 2.1 A/AA                                                      | ✅ local chain: 0 violations of any impact on 120 page views (ar/en, light/dark, desktop/mobile); e2e: 0 serious/critical |
| 320 px, 200% zoom, full keyboard and screen-reader pass                | ⏳ manual pass still to do                                                                                                |
| Reduced motion respected                                               | ✅ global CSS                                                                                                             |
