# 05 — DATA MODELS AND BUSINESS RULES

Evidence tags as in `01_START_HERE.md`. Dart model sources are listed so the recipient can ask for the exact files.

## 1. Money and currency (READ FIRST)

### 1.1 What the backend sends
* Amounts are **decimal strings in major units** plus a currency code (`"36000"`, `"8.00"`, `"15.0000"`). [A `lib/core/money/money.dart`]
* Catalog price object: `{amount, currency, display?}` where `display` is an optional conversion to the customer's chosen **display currency** (profile `display_currency_id`). It is **informational; the payable amount is the server's** [A `Price` doc comment].
* Currencies come from `GET currencies` (E13): `{id, code, name, symbol, decimals, is_default, exchange_rate?}`. `exchange_rate` = units of that currency per one unit of the default currency; **display only, never used to compute payable amounts**.

### 1.2 The NEW Syrian pound (SYP) rule — do not add a conversion
* The customer UI uses the **new** Syrian pound denomination (1 new SYP = 100 qirsh = 100 old SYP). [A `sypDecimals`, `formatMoney` comments]
* **The server already returns SYP amounts in new pounds** ("the server divides the stored old pounds by 100 once; the app never converts") [A `money.dart`]. **Therefore the browser must NOT multiply or divide by 100, must not rewrite historical values, and must not invent exchange rates.**
* The conversion is a **backend/accounting responsibility**; the Flutter app's only transformation is **presentation formatting** (below).

### 1.3 Exact Flutter formatting algorithm (`formatMoney`, presentation-only) [A]
1. Look up `CurrencyInfo` by `money.currency`. `decimals = info.decimals`, or if unknown: `2`.
2. **SYP:** `decimals` = `info.decimals` (default 2). Round the Decimal to `decimals`. If the rounded value is a whole number, show **0** decimals; otherwise show `decimals` ("15,000" / "15,000.50"). Other currencies always show `decimals`.
3. Digits are **Latin** (`en` number format, thousands separator `,`) in both languages.
4. Symbol placement: **SYP Arabic:** `ل.س 15,000` (symbol visually left of the number, with a LRM after the symbol); **SYP English:** `15,000 SYP`. **Latin symbols** (`$`): `$8.00`. Other Arabic symbols: left-first in Arabic. Unknown currency: `{number} {code}`.
5. The formatted string is wrapped in a Unicode LTR isolate so it reads correctly inside Arabic text.
6. For display with a conversion: `Price.shown = display ?? base`.

**Rules for the website:** use a decimal library (e.g. `decimal.js`/`big.js`); parse strings, never floats; keep amounts as `{amount:string, currency:string}`; format only at render time with the algorithm above (`Intl.NumberFormat('en', {minimumFractionDigits…})` is fine); never add amounts of different currencies; every sum shown to the customer comes from the server (`preview`, `amounts`).

## 2. Server-side pricing authority

| Concern | Rule | Evidence |
|---|---|---|
| Cart totals | Use `cart.preview` (`subtotal, offer_discount, plus_discount, delivery_fee, delivery_fee_original, total`). Never sum line prices. | `cart_data.dart` previewFromJson [A] |
| Line price | Show `unit_price`/`line_total` only if the server sent them (PR #11); otherwise show **no** price. | `cart_data.dart:73` [A] |
| Product page total | `(offer price or price + selected deltas) × qty` is a **non-binding estimate**; label it. | `product_screen.dart` [A] |
| Order amounts | Use `order.amounts` snapshot; line `offer_discount` is derived only for display when the server omits it. | `order_snapshot.dart` [A] |
| Re-pricing | Checkout re-prices on the server; client re-reads the cart first and compares `total`. | `checkout_screen.dart` [A] |
| Currency conversion | Only the server converts. | `money.dart` [A] |

**Avoiding duplicate calculations in the browser:** treat `preview`/`amounts`/`status` as opaque server output; keep **no** pricing functions in the web codebase except decimal formatting; when the UI needs a different arrangement of the same numbers, use fields the server already provides. If you need a number the API does not provide, **ask for a backend field — do not derive it** (`09`).

## 3. Core models (JSON ↔ meaning)

| Model | Key fields | Notes | Dart source |
|---|---|---|---|
| Session | `token`, `user{id, phone, first_name, last_name, language}`, `device_id` | one active device | `core/session/session_controller.dart`, `auth_dtos.dart` |
| Profile | see E07 | `selected_address` + `delivery_city` drive the catalog | `profile_data.dart` |
| Address | `id, label?, address_line, details?, lat, lng, city{id,name}?, is_default` | label free string ≤60 | `address_data.dart`, `addresses/domain/address.dart` |
| City | `id, name, center_lat, center_lng, radius_km` | decimal strings; point-in-circle detection server-side | `address_data.dart` |
| StoreCategory | `id, name, image_url?` | | `catalog_dtos.dart` |
| Store | `id, name, logo_url?, categories[], plus_discount_percent?` | logo may be SVG | |
| Branch | `id, name, store, address, is_open_now, is_accepting_orders, min_order?, phone?, product_categories[], opening_hours[]` | **cart/order unit is the branch**; a store has ≥1 branches | `BranchDto` |
| Product | `id, branch_product_id, name, price, image_url?, categories[], offer?, is_available, requires_options?, description?, option_groups[]` | `branch_product_id` = the product at that branch | `ProductDto` |
| OptionGroup / Option | `min_select, max_select, kind` / `price_delta, max_quantity, is_available` | | |
| Offer | `discount_type percent|fixed`, `discount_value` | | `offerFromJson` |
| Cart / CartLine / Preview | see E33 | one per branch | `cart_data.dart`, `cart/domain/cart.dart` |
| Order | see E40 | snapshot; localized names `{ar,en}` | `order_snapshot.dart` |
| Wallet / Movement / Payment / Refund | see E48–E51 | 4-dp strings | `wallet_data.dart` |
| PLUS | program, plan, membership, cycle, request, eligible discount | | `plus_data.dart` |
| Notification | `id(uuid), event, title, message, references, read_at, created_at` | | `notifications_data.dart` |

**Relationships:** City 1—n Address; Store 1—n Branch; Branch 1—n Product(branch_product); Customer 1—n Cart (one per branch) 1—n CartLine; Cart ⇒ checkout ⇒ **one** Order; Order 1—n OrderLine, Payment, Refund, StatusHistory, CancellationRequest; Order 0..1 order-rating, 0..1 driver-rating.

## 4. Business rules (with evidence)

### 4.1 Catalog and availability
* **Location-dependent:** the catalog city is the customer's **default address city**; no default address ⇒ catalog endpoints answer **409**; route the user to address setup. [CLAUDE.md B, `location_header.dart` A]
* **Open/closed:** `is_open_now` (opening hours) and `is_accepting_orders` come from the server; the app shows "Open/Closed" from `is_open_now`. Checkout is refused by the server for closed branches. [A]
* **Product available:** `is_available=false` → shown unavailable; cannot be added; an unavailable line blocks checkout. Option `is_available=false` is not selectable.
* **Store vs branch:** UI says "store"; API entity is **branch** (`branches/{id}`), carrying its `store` summary. Cart/order/branch name are shown as "Store · Branch".
* **PLUS visibility vs eligibility:** `store.plus_discount_percent` is shown as a badge to **everyone**; the discount is **applied only if the customer has an active PLUS cycle** and the server includes it in `preview.plus_discount`. Never apply it client-side.

### 4.2 Product options
* Per group: selected count must be `≥ min_select` and `≤ max_select`. Single-choice (`max_select == 1`): radio semantics (optional single groups may be cleared). Pre-select the first available option of a **required single** group. Block "Add" and highlight the first unmet group. Mirrors `OrderPricingService::resolveOptions` [A comment]. The server re-validates (`issue`/422).
* Request shape: `options:[{id, quantity}]` (the app sends quantity 1 per chosen option).

### 4.3 Cart and checkout
* One cart **per branch**; each cart is checked out separately into one order. Group by store for display. [A `StoreCartGroup`]
* **Blocker order** (first that applies): empty → unavailable item → priceless (`issue`/no preview) → `delivery_covered == false` → `meets_min_order == false`. [A `cart.dart`]
* **Minimum order:** enforced by the server (`meets_min_order`, and the checkout call). **Do not show the minimum amount on store cards** (removed by design 2026-12); it may still be explained where it blocks checkout.
* **Delivery fee:** server-computed from fee rules/distance; `delivery_fee` (payable) vs `delivery_fee_original`; PLUS may reduce it.
* **Free delivery (PLUS):** if `free_delivery_available`, the server quotes it by default; `use_free_delivery` is explicit; declining shows `without_free_delivery` quote. Remember the choice per cart in-session.
* **Wallet:** optional; sent as `wallet_amount:"max"`; eligibility/balance by currency from E48; **wallets are funded only by refunds**. Cash covers the remainder.
* **Notes:** optional free text (trimmed).
* **Needs a default address** (`address_id`), else prompt to add one. Delivery address is **a snapshot** on the order.
* **Idempotency:** the app generates **one UUID per checkout screen instance** and reuses it for every submit from that screen (retry after a network error replays the same order). What the server does when a key is reused with a *different* payload, or after a business failure, is **not documented [D]**; the safest equivalent is to create a new key only when the user leaves and re-opens checkout.
* **Price changed:** if total after reload differs from what was shown, do not submit; tell the user.

### 4.4 Order status transitions (backend enum `App\Enums\OrderStatus`) [A]
```
pending ──► accepted ──► assigned ──► picked_up ──► delivered
   │            │            │  ▲
   └────────────┴────────────┴──┘ (assigned→assigned with from==to = driver changed)
   any active ──► cancelled
```
* Active (`scope=current`): pending, accepted, assigned, picked_up. Final: delivered, cancelled. No "preparing" status.
* `can_cancel` (direct cancel) vs `can_request_cancellation` (request reviewed by admin; statuses pending/approved/rejected) are **server flags** — don't infer from status.
* Cancelled orders may carry `cancellation{by, reason, at}`; refunds go to the wallet (see wallet).

### 4.5 Ratings
* Two independent ratings per order: **order** and **driver**; eligibility comes from `ratings.can_rate_order` / `can_rate_driver` (server flags). 1–5 stars, optional comment ≤1000 Unicode characters. Re-submitting edits (PUT). `null` comment clears. `is_hidden` = hidden by moderator but still visible to the author. Never send a driver id. If `ratings` is absent (older backend) hide rating UI.

### 4.6 Notifications
* Read state is **per notification** (`read_at`). Marking read is explicit (`POST notifications/{id}/read` or `POST notifications/read {ids}`); opening the list must not mark everything read. Unread count from E55, kept live by realtime. Routing by `event`: `order.*` → order (`references.order_id`), `plus.*` → PLUS, others → inbox.

### 4.7 Session
* Bearer token, no expiry, no refresh. 401 with a token ⇒ clear state + login (+ "session ended" notice). Logout sends `device_id`.

### 4.8 Language/copy
* `Accept-Language` on every call; names inside order snapshots are `{ar,en}`; fall back `lang → en → first`.

### 4.9 Other
* Search: min 2 chars (client), truncated to 60.
* Cart add: quantity 1–99; options ≤30, option quantity 1–20; item notes ≤255; checkout notes ≤500; order cancel/request note ≤500 [B].
* Phone: E.164 `^\+[1-9]\d{6,14}$`.
* Address label ≤60, line ≤255, details ≤500; coordinates required (lat ±90, lng ±180); point must be in a served city.
* OTP: 6 digits (server accepts 4–8), resend after `resend_in`, valid for `expires_in`.

## 5. Enumerations (strings the server sends)

| Field | Values |
|---|---|
| order `status` | `pending, accepted, assigned, picked_up, delivered, cancelled` |
| order `type` | `scheduled` (else immediate) — only `scheduled` is tested by the app |
| payment `method` | `wallet`, `cash` |
| payment `status` | `pending, paid, …` (server label in `status_label`; full list unverified [D]) |
| wallet `direction` | `credit`, `debit` |
| offer `discount_type` | `percent`, `fixed` |
| PLUS request `type` | `new, renew, change, cancel, custom` |
| cancellation request `status` | `pending, approved, rejected` |
| OTP verify `status` | `logged_in`, `registration_required` |
| slider `action` | `store` (links) or others (promotional) |
