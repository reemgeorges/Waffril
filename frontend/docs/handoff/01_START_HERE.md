# 01 — START HERE

> WAFFRLI customer website: handoff package. Written from the **Flutter customer app source** (repo `waffrli_customer`, branch `main`) and a **read-only** inspection of the Laravel backend source. No live server was contacted while writing it.

## 1. What WAFFRLI is

WAFFRLI is a multi-store food and goods **delivery platform for Syria** (cities such as Damascus, Homs, Hama are configured server-side). A customer picks a delivery address, browses **stores → branches → products**, fills **one cart per branch**, pays **cash on delivery and/or from a wallet**, and follows the order until a **driver** delivers it. Optional **WAFFRLI PLUS** membership gives free deliveries and store/delivery discounts.

There are three clients of one Laravel API: the customer app (Flutter, this repo), a driver app (separate repo, out of scope), and an admin panel (Laravel, out of scope).

## 2. Purpose of the website

Build a **customer website** with the same customer-facing features as the Flutter app, on the **same Laravel backend**. It is a separate frontend project. It must **not** rebuild the backend and must **not** duplicate business rules (pricing, fees, discounts, eligibility): the server decides, the browser displays.

## 3. System architecture

```
 Flutter customer app ─┐                         ┌─ MySQL (system of record)
                       ├─ HTTPS JSON ─►  Laravel 12 API  ─┤  Reverb (WebSocket, Pusher protocol 7)
 Customer website ─────┘  /api/v1/customer/...            └─ FCM (push, mobile only)
 (new, separate repo)        envelope {data,status,error,statusCode}
```

| Piece | Fact | Evidence |
|---|---|---|
| API base | `{API_BASE_URL}/api/v1/customer/…` (the app appends the path; the host comes from a git-ignored build define) | `lib/core/network/network_providers.dart`, `lib/app/config/app_config.dart` [A] |
| Auth | Phone OTP → Bearer token (Laravel guard `auth:user`) | `routes/api/v1/customer.php`, `lib/features/auth/data/auth_remote_data_source.dart` [A][B] |
| Language | Header `Accept-Language: ar\|en`; server returns localized strings | `DefaultHeadersInterceptor` [A] |
| Realtime | Reverb (Pusher protocol 7), private channels authorised through `POST broadcasting/auth` | `lib/core/realtime/realtime_transport.dart` [A] |
| Push | FCM, mobile only. The website cannot use it as-is | `lib/core/push/*` [A] |
| Images | Absolute URLs from the API; some demo images are **SVG** | `lib/core/widgets/remote_image.dart`, `lib/core/network/image_url.dart` [A] |

## 4. Evidence labels used in every document

| Tag | Meaning |
|---|---|
| **[A]** | Verified directly in the current Flutter source (this is what the app actually sends and parses). |
| **[B]** | Confirmed in the local Laravel source at `C:\laragon\www\Waffril` (read-only). **That checkout and its OpenAPI (2026-11-15) are OUTDATED** relative to the deployed server (no `sliders` route, no order/driver rating routes, which the app uses). |
| **[O]** / **[F]** | Confirmed in the local OpenAPI file / in Flutter test fixtures (captured payloads). |
| **[C]** | Documented in repo docs/comments but not independently verified. |
| **[D]** | Missing, uncertain, or needs backend confirmation. See `09_KNOWN_GAPS_AND_OPEN_QUESTIONS.md`. |

**Rule: where Flutter and the local backend disagree, Flutter wins** (it targets the deployed server). Do not "fix" that by inventing fields.

## 5. How to read this package

| Order | File | Read it to… |
|---|---|---|
| 1 | `01_START_HERE.md` | orient yourself (this file) |
| 2 | `02_FEATURE_INVENTORY.md` | know every feature, its status and API |
| 3 | `03_SCREENS_AND_USER_FLOWS.md` | see routes, screens, journeys |
| 4 | `04_API_CONTRACTS.md` | implement the API client |
| 5 | `05_DATA_MODELS_AND_BUSINESS_RULES.md` | respect pricing, money and eligibility rules |
| 6 | `06_DESIGN_SYSTEM.md` | keep the WAFFRLI brand |
| 7 | `07_WEB_ARCHITECTURE_RECOMMENDATIONS.md` | choose stack and structure |
| 8 | `08_MOBILE_WEB_PARITY_CHECKLIST.md` | track acceptance per feature |
| 9 | `09_KNOWN_GAPS_AND_OPEN_QUESTIONS.md` | know what to confirm before relying on it |
| 10 | `10_WEB_IMPLEMENTATION_ROADMAP.md` | plan milestones |
| 11 | `11_CLAUDE_WEB_START_PROMPT.md` | paste into the web project's Claude Code |
| + | `web-handoff-resources/` (in the ZIP) | fonts (OFL), icons, brand mark, auth artwork, onboarding webp, ARB translations + `README_RESOURCES.md` (licences) |

## 6. Essential warnings (read before writing code)

1. **The server is the pricing authority.** Never compute totals, fees, discounts or PLUS benefits in the browser. Display what the cart `preview` and order `amounts` say. (`05`, §2)
2. **Money is decimal strings.** Never use JS `number` for money. Use a decimal library or integer-safe string handling. Do not convert currency; the app never does. (`05`, §1)
3. **The SYP values are already NEW Syrian pounds.** Do not multiply or divide by 100 anywhere. (`05`, §1)
4. **Envelope quirks:** HTTP is usually 200 even for failures; check `status` (may be `true`, `false`, `1` or `0`) and use `statusCode` when HTTP is 200. Validation errors come as 400 (message only) **or** 422 (`errors{field:[…]}`). There are **no machine-readable error codes**. (`04`, §1)
5. **One active device per customer.** Any `401` on an authenticated call means the session ended. A login elsewhere ends this one. (`04`, §2)
6. **Checkout needs an `Idempotency-Key` header** (UUID, one per attempt, reused on retry). (`04`, checkout)
7. **Browser-specific unknowns:** CORS on the deployed server, token storage choice, Reverb origin policy and `broadcasting/auth` from a browser are **not verified**. (`09`)
8. **No guest browsing.** The catalog needs a signed-in customer with a default address (the city decides what is shown). (`05`, §5)
9. **Not in the backend, so do not build:** coupons/promo codes, reorder, tips, online payment, ETA, driver phone/plate, wallet top-up. (`09`)
10. **Documentation is not a substitute for the real artifacts.** The ZIP includes the public assets and ARB files (`web-handoff-resources/`). You still need: the OpenAPI file (`docs/waffrli/openapi/waffrli-api.yaml` in the backend repo, dated 2026-11-15 and missing three endpoints, see `04` §14) and a working API environment with test accounts. Ask the mobile developer for them.
11. **Verification status:** 59 of 62 endpoints are confirmed by local source + OpenAPI; E27 (sliders) is deployed-only with a fixture; E52/E53 (order/driver rating) are **unverified**. Realtime payloads are parser-verified only. See `04` §14.

## 7. Working agreement (summary; full rules in `10`, section "Parallel-development rules")

Separate repos; shared API; no unilateral breaking API changes; no backend edits from the website project; report discrepancies instead of silently adapting. The mobile developer keeps developing in parallel, so re-check `git log` of the Flutter repo (or ask) before large integrations.

## 8. Package contents at a glance

* **52** inventoried features (`02`), **62** API calls used by the Flutter app (61 REST + 1 broadcast-auth) (`04`), plus the Reverb realtime protocol.
* No secrets, tokens, customer data or `.env*` content are included or were read.
