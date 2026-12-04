# 08 — MOBILE ↔ WEBSITE PARITY CHECKLIST

Priority: **MUST** = required for a usable customer website · **SHOULD** = important secondary · **LATER** = optional/incomplete. Difficulty: **S** small, **M** medium, **L** large, **XL** very large/uncertain. "Backend" lists endpoint IDs from `04` (✔ = existing, ⚠ = browser question open, ✖ = needs new backend work). Tick the box when the **acceptance criteria** pass in ar+en, light+dark, 360 px and 1280 px.

| ☐ | ID | Feature | Flutter behaviour | Website behaviour | Backend | Diff | Prio | Acceptance criteria |
|---|---|---|---|---|---|---|---|---|
| ☐ | F01 | Onboarding | 3 auto-advancing photo slides, skip | Optional landing/hero; no forced onboarding | – | S | LATER | Landing explains the service; reduced-motion respected |
| ☐ | F02 | Phone login | country chip + number, E.164 normalisation | Same validation, LTR number | E01 ✔⚠ | M | MUST | `0912 345 678`+SY → `+963912345678`; invalid shows inline error with no request; 429 message shown |
| ☐ | F03 | OTP verify/resend | 6 slots, paste, autofill, countdown, change number | 6 slots (or one input), paste, `autocomplete="one-time-code"`, countdown from `resend_in` | E01,E02 ✔⚠ | M | MUST | Auto-submit on 6th digit; wrong code clears; expired message; resend only after countdown |
| ☐ | F04 | Registration | first/last name required | Same | E03 ✔ | S | MUST | Empty → inline error without request; 422 → "verify again" → login |
| ☐ | F05 | Recovery | 409 at login → dialog → OTP | Same flow | E04,E05 ✔ | M | SHOULD | 409 shows server message + Recover; success signs in |
| ☐ | F06 | Session | token stored, 401 ends session | Strategy per `07` §3; global 401 handler | all ⚠ | L | MUST | Reload keeps session (if persisted); 401 → login + "session ended" |
| ☐ | F07 | Logout | confirm, `device_id` | Same | E06 ✔ | S | MUST | Token cleared even if request fails; caches cleared |
| ☐ | F08 | Account/profile | name, email, language, currency | Same | E07,E08,E13 ✔ | M | MUST (name, language) / SHOULD (email, currency) | Only changed fields sent; clear email works |
| ☐ | F09 | Avatar | upload/delete | file input, preview | E09,E10 ✔ | M | SHOULD | Upload shows new avatar; delete restores placeholder |
| ☐ | F10 | Email verify | send code, verify | same | E11,E12 ✔ | S | SHOULD | `email_verified` updates after verify |
| ☐ | F11 | Location selection | header CTA, map picker, GPS once, city check | Header chip + modal map, browser geolocation once | E14,E15 ✔ | L | MUST | No auto re-prompt; outside-city message; nothing saved before confirm |
| ☐ | F12 | Address CRUD | Home/Custom label, default switch, delete | Same | E16–E20 ✔ | M | MUST | Custom name required (≤60); legacy "Work/Family" labels editable; first address becomes default |
| ☐ | F13 | Cities | chips + detect | chips + detect | E14,E15 ✔ | S | MUST | 404 handled as "not served" |
| ☐ | F14 | Home | slider, categories, suggested stores, offers, discover, more, explore | Responsive homepage with same sections, empty sections hidden | E21,E23,E27,E32,E25 ✔ | L | MUST | Sections load independently; per-section retry; no minimum-order text on store cards |
| ☐ | F15 | Store categories | mosaic → filtered stores | Grid → filtered list | E21 ✔ | S | MUST | Category click filters by `store_category_id` |
| ☐ | F16 | Suggested stores | first page of branches | same | E23 ✔ | S | MUST | Shows ≤6 with open/closed chip, PLUS badge |
| ☐ | F17 | Store list/filter | paging, category, search | paging/infinite scroll | E23 ✔ | M | MUST | Pagination to last page; empty state |
| ☐ | F18 | Store page | info, hours, categories, products | same + desktop layout | E24,E25,E22 ✔ | M | MUST | Opening hours by `day_of_week`; category filter |
| ☐ | F19 | Open/closed | chip + server refusal at checkout | same | E23,E24,E38 ✔ | S | MUST | Closed branch clearly marked; checkout error shown verbatim |
| ☐ | F20 | Product browsing | list, category, search | grid | E25,E22 ✔ | M | MUST | Unavailable products marked and not addable |
| ☐ | F21 | Product detail | options, qty, notes, estimate | modal/page | E26 ✔ | M | MUST | Estimate labelled informational; server total after add |
| ☐ | F22 | Options validation | min/max per group, required preselect | same | E26,E34 ✔ | M | MUST | Cannot add with unmet group; first unmet highlighted; request `options:[{id,quantity}]` |
| ☐ | F23 | Favorites | list, add, remove | heart toggle + page | E28–E30 ✔ | M | SHOULD | Toggle state from favorites list (no `is_favorite`) |
| ☐ | F24 | Search | ≥2 chars, branches+products | header search with suggestions page | E31 ✔ | M | MUST | <2 chars no request; debounce; 429 handled |
| ☐ | F25 | Offers | featured offers cards | same | E32 ✔ | S | SHOULD | Section hidden if empty/failed; fixed vs percent displayed correctly |
| ☐ | F26 | Cart management | qty stepper, remove, clear | same | E33–E37 ✔ | M | MUST | Updates use returned cart; 404 refreshes; unavailable line blocks checkout |
| ☐ | F27 | Store grouping | group by store, badge = stores | same | E33 ✔ | M | MUST | Two branches of one store = two carts in one group; badge counts stores |
| ☐ | F28 | Checkout | address, free delivery, wallet, notes, idempotent submit | same, two-column | E38,E33,E16,E48 ✔⚠ | L | MUST | One UUID per attempt; retry replays (`replayed`); re-read cart and stop if total changed; success → order page |
| ☐ | F29 | Fees/min-order | server `preview` + blocker order | same | E33 ✔ | M | MUST | Blocker messages in backend order; no client calculation |
| ☐ | F30 | Discounts | offer + PLUS in preview; no coupons | same | E33,E38 ✔ | S | MUST | No promo-code field exists |
| ☐ | F31 | PLUS membership | plans, membership states, WhatsApp link | same | E43,E44 ✔ | M | SHOULD | Only `https://wa.me` links opened; all states render |
| ☐ | F32 | PLUS requests | submit/list | same | E45,E46 ✔ | S | SHOULD | Types new/renew/change/cancel/custom |
| ☐ | F33 | PLUS discounts | eligible list | same | E47 ✔ | S | SHOULD | Badge visible to all; discount only per server preview |
| ☐ | F34 | Wallet | balances, movements | same | E48,E49 ✔ | M | SHOULD | Per-currency; paging; no top-up UI |
| ☐ | F35 | Payments/refunds | lists + detail | same | E50,E51 ✔ | M | SHOULD | Amounts formatted by currency decimals |
| ☐ | F36 | Order history | tabs active/completed/cancelled | same | E39 ✔ | M | MUST | `current` vs `previous`; completed vs cancelled split client-side |
| ☐ | F37 | Order details | full snapshot | same | E40 ✔ | M | MUST | Item names by language from `{ar,en}`; amounts verbatim |
| ☐ | F38 | Status lifecycle | timeline, driver-changed | same | E40 ✔ | M | MUST | Unknown status tolerated; reassign shown once |
| ☐ | F39 | Cancel / request | cancel or request | same | E41,E42 ✔ | S | MUST | Buttons driven by `can_cancel`/`can_request_cancellation` |
| ☐ | F40 | Live tracking | Reverb + REST re-read, map | pusher-js + polling fallback | E40,E62 ⚠ | XL | MUST (status) / SHOULD (map, socket) | Status updates within 10 s with or without socket; "waiting for driver" until first `driver.location` |
| ☐ | F41 | Driver info | first name + vehicle only | same | E40 ✔ | S | MUST | No phone/plate UI |
| ☐ | F42 | Order rating | stars + comment ≤1000 | same | E52 ✔ (deployed) | M | SHOULD | Only when `can_rate_order`; edit allowed; null clears |
| ☐ | F43 | Driver rating | independent | same | E53 ✔ (deployed) | M | SHOULD | Independent submit; never sends driver id |
| ☐ | F44 | Notifications | inbox, unread count, mark read | same | E54–E57 ✔ | M | SHOULD | List open doesn't mark all read; deep link by `event` |
| ☐ | F45 | Push | FCM | **Not applicable**; in-page toasts | ✖ Web Push | – | LATER | – |
| ☐ | F46 | Settings | language, theme, currency | same | E08 ✔ | S | MUST | Language persists and is sent to server |
| ☐ | F47 | Localization | ar/en RTL/LTR | same | – | L | MUST | No hard-coded strings; LTR islands for phone/OTP/amounts |
| ☐ | F48 | Themes | light/dark | same | – | M | MUST | No flash; tokens from `06` |
| ☐ | F49 | Currency presentation | `formatMoney` | same algorithm | E13 ✔ | M | MUST | `ل.س 15,000` / `15,000 SYP` / `$8.00`; no ×100 conversion |
| ☐ | F50 | Loading/empty/error | skeleton, empty, retry | same | – | M | MUST | Every list has all three states |
| ☐ | F51 | Terms/FAQ | public pages | public routes | E60,E61 ✔ | S | SHOULD | 404 terms = "not published"; body sanitised |
| ☐ | F52 | Realtime connection | foreground only | tab-visible only | E62 ⚠ | L | SHOULD | Disconnect when hidden; dedupe events |

## Cross-cutting acceptance
- ☐ Every request carries `Accept-Language` and (when signed in) `Authorization`.
- ☐ Envelope parsed in one place (`status` true/false/1/0, `statusCode` when HTTP 200, 400 vs 422).
- ☐ No money computed client-side; no `number` for money.
- ☐ Works at 320 px, 768 px, 1280 px; 200% zoom; keyboard-only; screen-reader labels.
- ☐ Reduced motion respected.
- ☐ No secrets in repo/bundle; no dev OTP endpoint in any build.
