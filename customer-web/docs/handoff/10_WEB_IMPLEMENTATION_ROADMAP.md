# 10 — WEB IMPLEMENTATION ROADMAP

Phased plan. Each milestone is independently testable and ends with: tests green, a short report (what was built, endpoints used, discrepancies found), and a **stop for review** before the next milestone. Feature IDs (F##) and endpoint IDs (E##) refer to `02` and `04`. Do not skip W0.

## Dependency overview
```
W0 foundations ─► W1 auth ─► W2 location/addresses ─► W3 catalog ─► W4 cart ─► W5 checkout ─► W6 orders ─► W7 tracking/realtime
                                   │                        └─► W8 favorites/search/offers          └─► W9 ratings
W10 account/wallet/PLUS/notifications/content (after W1)      W11 polish/QA/launch (last)
```

## W0 — Foundations and environment (blocking)
* **Do:** create the separate web repo; import `web-handoff-resources/` (fonts, icons, brand, auth art, ARB) honouring `README_RESOURCES.md` licences; choose the stack (`07` §1); tokens/theme/fonts (`06`); i18n scaffold with the ARB-derived strings; HTTP client + envelope + errors (`04` §1); money module (`05` §1); route skeleton; CI.
* **Resolve first:** Q1–Q4 in `09` (CORS, Reverb origin, token strategy, dedicated environment and test account).
* **Deliverable/tests:** unit tests for envelope parsing (true/false/1/0, 400 vs 422, HTTP-200-with-statusCode), money formatting vectors (`15000` SYP ar → `ل.س 15,000`; en → `15,000 SYP`; `8` USD → `$8.00`; `15000.5` SYP → `15,000.50`), phone normaliser vectors.
* **Exit:** a health-style call (public `GET content/faqs`) succeeds from the browser against the staging/local API, in ar and en.

* **Cross-cutting features built in W0 and kept in every milestone:** F47 localization, F48 themes, F49 currency presentation, F50 loading/empty/error states. **F01** onboarding is an optional landing page (LATER). **F45** push is not applicable to the web.

## W1 — Authentication (F02–F07, F46 partly)
* **Do:** login (E01), OTP (E02), registration (E03), recovery (E04/E05), session persistence strategy, global 401 handler, logout (E06), `GET me` (E07), device id generation, language toggle on auth pages.
* **Tests:** component tests for the 3 steps in ar/en light/dark; mocked API; keyboard-only flow; one E2E on staging with the OTP method the QA team provides.
* **Exit:** a new and a returning customer reach the signed-in shell; refresh behaviour matches the chosen strategy.

## W2 — Location and addresses (F11–F13)
* **Do:** address list/form (Home/Custom label), map picker (Leaflet/MapLibre + OSM), browser geolocation (once), city chips + detect (E14/E15), default switching, header location chip with no-address state.
* **Tests:** custom-name required, legacy label editable, outside-city handling, permission denied path.
* **Exit:** a user can create a default address and the catalog stops returning 409.

## W3 — Catalog (F14–F22, F25)
* **Do:** Home sections (E21, E23, E27, E32, E25), categories, store list with paging/search, store page (E24, E25, E22), product page with option groups and validation (E26).
* **Tests:** option-group rule vectors (required single, optional single, multi with max); empty/skeleton/error states; ar/en RTL snapshots.
* **Exit:** browse to a product with options in both languages; no minimum-order text on store cards.

## W4 — Cart (F26, F27, F29, F30)
* **Do:** cart cache (E33–E37), add-to-cart (E34), store grouping, badge, blockers (order from `05` §4.3), server `preview` display.
* **Tests:** two carts of one store → one group; unavailable line; `preview=null` with `issue`; absent line prices.
* **Exit:** every displayed amount traces to a server field (add an automated check that no pricing helper exists in the codebase).

## W5 — Checkout (F28)
* **Do:** checkout page per cart (E38), idempotency key lifecycle, address selection, free-delivery and wallet toggles (E48), notes, price-changed guard, success page.
* **Tests:** retry reuses the key; changed total blocks submit; blocker states; failure banner. **Never place real orders in automated tests**; use staging with a test account and an agreed procedure.
* **Exit:** one order placed on staging by the team; `replayed` behaviour verified by a deliberate retry.

## W6 — Orders (F36–F39, F41)
* **Do:** list (E39, scopes), details (E40), status timeline incl. driver-changed, cancel/request (E41/E42), localized snapshot names.
* **Exit:** parity with the mobile order screens for all six statuses (use staging orders or fixtures).

## W7 — Tracking and realtime (F40, F52, F44 live)
* **Do:** polling fallback first, then Reverb via pusher-js (E62), `order.status_changed` → refetch, `driver.location` on a map, connection indicator, visibility-based connect/disconnect, event dedupe.
* **Exit:** status changes appear without reload; the map shows a real position when staging provides one.

## W8 — Favorites, search (F23, F24)
* **Do:** favorites (E28–E30), search (E31, ≥2 chars, debounce, 429).

## W9 — Ratings (F42, F43)
* **Do:** order and driver ratings (E52/E53) driven by `ratings.*` flags; hide when absent. Confirm deployment first (C2).

## W10 — Account, wallet, PLUS, notifications, content (F08–F10, F31–F35, F44, F51)
* **Do:** profile edit/avatar/email verification, settings (language, theme, currency E13), wallet and payments/refunds, PLUS screens and requests, inbox with mark-read, terms/FAQ.
* **Exit:** feature parity checklist (`08`) all MUST/SHOULD rows ticked.

## W11 — Hardening and launch
* Accessibility audit (axe + manual), performance budget, security headers/CSP, visual regression at 3 widths × ar/en × light/dark, error-boundary review, analytics/consent if required (not specified), production env checks, rollback plan.

## Parallel-development rules (referenced from `07` §17)

1. **Separate repositories:** web and Flutter never share files, scripts or path dependencies.
2. **One shared Laravel API:** both clients treat it as the system of record. Pricing, fees, discounts, order state, ratings eligibility and account data come from the server.
3. **No unilateral breaking API changes.** Any change to a request/response, a status code or a rule is proposed in writing (use the template in `09` §8 or a backend proposal), agreed by the backend owner **and both client developers**, and versioned/announced before release. Additive optional fields are preferred.
4. **The website project never modifies the production backend** (no direct DB, no migrations, no admin changes for testing). Backend work goes through the backend owner.
5. **Keep currency and business rules identical:** the same Money rules (`05` §1), the same blocker order, the same status semantics. If one client changes interpretation, tell the other.
6. **Share contract news:** when either developer finds a discrepancy or learns a new field/endpoint, update `04`/`09` in both repos' docs (the mobile repo owns this package; send PRs/notes).
7. **Independent UI implementations:** no attempt to share widgets; share only design tokens and copy.
8. **Discrepancy protocol:** reproduce → compare with `04`/OpenAPI/Flutter source → report (template) → implement the documented behaviour; **never invent fields or silently change a request**; keep any workaround behind a flag and tracked.
9. **Test data hygiene:** use dedicated test accounts; the shared QA account is used concurrently; no real orders/payments/ratings in automated tests; never commit tokens, OTP codes or the dev-OTP header.
10. **Version awareness:** the mobile app evolves; before each milestone ask the mobile developer for changes since this package's date (2026-12-03, Flutter `main` at the time of writing).

## Definition of done per milestone
Typecheck + lint clean · unit/component tests green · ar+en, light+dark checked · 320/768/1280 px checked · no hard-coded strings or colours · no money computed client-side · endpoints used are listed in the milestone report · discrepancies logged per `09` §8.
