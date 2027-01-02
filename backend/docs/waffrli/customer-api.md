# WAFFRLI Customer API (`/api/v1/customer`)

Branch: `feature/customer-api-realtime`. Every response uses the standard envelope `{data, status, error, statusCode}`:

- form-request validation errors answer **400**;
- business-rule refusals answer with their own status (404 not yours or not found, 409 state conflict, 422 rule violated, 429 rate limited, 503 provider unavailable).

## Identity (phone OTP, no password)

| Rule | Implementation |
|---|---|
| Phone format | E.164 normalization (`App\Support\Phone\PhoneNumber`); default country code `WAFFRLI_DEFAULT_COUNTRY_CODE` (963) |
| Channels | SMS first; WhatsApp fallback when SMS fails (`WAFFRLI_OTP_WHATSAPP_FALLBACK`); providers: `fake` (non-production only) or `twilio` (credentials from env) |
| Code | 6 random digits (CSPRNG), stored hashed, bound to purpose + phone (HMAC), 10 min expiry, 60 s resend cooldown, attempt ceiling, single atomic use |
| Rate limits | `customer-otp` 5/min per IP + 3/min per phone; `customer-otp-verify` 20/min per IP |
| Registration | Unknown phone → short-lived single-use `registration_token`; first + last name required; email optional (unique only once verified); avatar optional |
| Sessions | One active device: a login revokes every other token and deactivates other devices' push tokens |
| Status | `active` / `suspended` (403); deleted accounts can be **recovered by OTP within 30 days**; accounts with a non-zero wallet are never anonymized |
| Purposes | `customer_login`, `customer_recovery`, `customer_email_verify`: a code for one purpose never works for another |

The legacy email/password user routes (`routes/api/v1/user.php`) are **off** unless `WAFFRLI_LEGACY_USER_AUTH=true` (the test suite enables them for the old tests).

## Business rules

- **City scope:** the default address decides the delivery city. Branches of other cities answer 404. A customer without an address gets 409 (choose an address).
- **Catalog:**
  - branch-specific prices, availability and option deltas; hours and exceptions;
  - offers, search (ar/en, spelling-tolerant: see "Search by name");
  - aggregate ratings only, with hidden ratings excluded and the placeholder kept separate;
  - `requires_options` tells the app whether a product can be added directly.
- **Store display order** (`GET /branches`: store list, Home suggested stores, category listing; `GET /search` branches):
  - open stores first, then closed ones (since 2026-12-23);
  - inside each group, stores with a place chosen by an administrator (`stores.sort_order`, 1 = first) ascending; equal places by store id; stores without a place (NULL) follow (since 2027-01-05);
  - optional query `sort_seed` (1–64 chars, `A-Z a-z 0-9 _ -`): the stores without a place come in a pseudo-random order fixed by the seed; see "Fair store order";
  - decided before pagination; the place itself is not in the answers, and apps must not sort the rows again;
  - an invalid seed answers 422 (validation). Offers and featured products are not affected.
- **Startup advertisement** (`GET /startup-advertisement`, 2026-12-16): `data.advertisement` is one object or `null`.
  - Object: `id`, `image_url` (absolute), `destination_type` (`store`|`product`), `destination_id`, `store_id`, `branch_id`, `product_id` (`null` for a store).
  - Only enabled ads inside their window, smallest `priority` first then `id`; an ad whose image is missing or whose destination cannot be opened in the customer's delivery city is skipped and the next one is tried.
  - Store: the lowest-id active branch of the store in the city. Product: the lowest-id branch of the city where the product is active and available (open `branches/{branch_id}/products/{product_id}`).
  - `null` without a delivery address. Managed in Filament (App content → Startup Advertisements, permission `content.manage`).
- **Support information** (`GET /auth/support`, public): `support_phone`, `support_whatsapp`, `otp_assistance_enabled`; and since 2026-12-17 `support_email`, `company.head_office_location` and `company.commercial_registration_details`. These are plain text set in Platform settings → General & Support, and `null` when not set.
- **Favorites:** products only. **Ratings:** only verified purchasers of a delivered order.
- **Carts:** one per branch, several in parallel. Identical configurations merge.
- **Checkout:**
  - requires an `Idempotency-Key` header (UUID), and a replay returns the same order;
  - immediate or scheduled; full validation (city, opening hours, lead time, coverage, minimum order, options);
  - platform delivery fee; the PLUS store discount has priority over public offers, and free delivery combines with it;
  - full or partial wallet payment plus cash for the remainder;
  - wallet debit and PLUS benefit consumption happen in one transaction with row locks;
  - client totals are never trusted;
  - every price, option and name is snapshotted on the order.
- **Orders:**
  - current and previous lists, details, status history, refunds;
  - the driver's first name and vehicle only while assigned or picked up, with live position on `private-order.{id}`;
  - cancel directly while pending; after acceptance, one cancellation request.
- **Wallet and payments:** read only (no top-up, withdrawal or conversion). Currencies and a display-currency preference.
- **PLUS:** plans, membership, cycles, remaining free deliveries, eligible discounts, and requests (new / renew / change / cancel / custom) with their history.
- **Notifications:** list, unread count, mark one or all read. **Device tokens:** register, rotate, remove, own rows only.

## App content (2026-11-12)

| Method | Path | Auth | Returns |
|---|---|---|---|
| GET | `/api/v1/customer/content/terms` | **public**, `throttle:customer-content` (60/min per IP) | `{page: {key, title, body, version, published_at}}` in the request language. 404 while no published terms exist. |
| GET | `/api/v1/customer/content/faqs` | **public**, `throttle:customer-content` | `{faqs: [{id, question, answer}]}`: published only, in display order |

- **Public on purpose:** registration shows the terms before sign-in.
- **Read-only:** drafts are never returned, and nothing is recorded when the terms are read (no automatic consent).
- **`version`:** increases whenever a published text is edited.
- **Editing:** the admin panel (App content), permission `content.manage`.

## Order money and line discounts (2026-11-15)

Returned by `GET orders/{order}`, checkout and cancel (`data.order`). Real examples are in `openapi/examples.json`.

- **Currency:** `currency {code, symbol, decimals, denomination}`. SYP amounts are NEW Syrian pounds (`decimals: 2`, `denomination: "new"`). The database stores old pounds and divides by 100 once on output.
- **Items:** `items[]` keeps `unit_price`, `quantity` and `line_total`, and adds:

| Field | Meaning |
|---|---|
| `line_subtotal` | quantity × unit price, before the offer (snapshot) |
| `offer_discount` | the exact offer discount of the line (snapshot; `"0.00"` = none) |
| `offer` | `null`, or `{type: "percent"\|"fixed", percent, source}` |

`line_subtotal − offer_discount = line_total`. PLUS discounts are order-level: see `amounts.plus_discount` and `amounts.plus_discount_percent`.

**Where `offer` comes from:**

- **`source: "snapshot"`:** the offer type and its own percentage, recorded at checkout in `order_items.offer_discount_type` / `offer_discount_percent` from the pricing calculation, in the order transaction. Editing, disabling or deleting the offer later never changes it. `percent` is null for fixed offers.
- **`source: "verified"`:** items placed before 2026-11-15 have no snapshot (never backfilled). The current offer is reported only when it reproduces the stored discount exactly with the order's frozen subtotal, decimals and rate. It is not a historical record.
- **`null`:** no discount, or a legacy item whose offer no longer reproduces the amount. Show `offer_discount` without a percentage. A percentage is never derived from amounts.

## December 2026 additions (2026-12-20)

### Syrian mobile numbers only
`auth/otp/request`, `auth/otp/verify`, `auth/recovery/request` and
`auth/recovery/verify` accept `09XXXXXXXX`, `9XXXXXXXX`, `+9639XXXXXXXX`,
`009639XXXXXXXX` or `9639XXXXXXXX` (spaces, dashes, Arabic-Indic digits) and
normalize them to `+9639XXXXXXXX` before anything else; one account per
canonical number. A landline, a foreign number, or `country_code` other than
963 → 400 `messages.customer.syrian_mobile_only` (ar/en), and no OTP is
generated or sent. Accounts that already hold another number are kept: list
them (masked, read-only) with `php artisan waffrli:phone-compliance-report`.

### App version check
`GET app-version?platform=android|ios&version=1.4.2&build=42` (public,
throttled, advisory) → `{status: up_to_date|optional|mandatory,
update_available, mandatory, latest_version, latest_build,
min_supported_version, min_supported_build, download_url, message}`.
Versions are compared numerically part by part (1.10.0 > 1.9.9), then by build.
A disabled policy (the default for all four app/platform rows) answers
`up_to_date`. No endpoint is ever refused because of the app version.

### Fair store order
`GET branches` answers `sort_seed` next to `pagination`. Page 1 without a
seed draws a new seed (a new home session); pages 2+ without a seed reuse the
customer's current session seed; an explicit `sort_seed` always wins. Featured
flags and creation dates give no store a permanent first place. Since
2027-01-05 a store's `sort_order` does again (open stores first, see "Store
display order"); eligibility filters are unchanged. `GET search`
follows the same session order. Apps should keep the seed from page 1 and
send it on the following pages; a new launch simply omits it.

### Driver arrived
New order status `driver_arrived` («وصل السائق» / "Driver Arrived") between
`picked_up` and `delivered`, with `driver_arrived_at` on the order detail, in
`status_history`, the active list and the realtime channel. The customer gets
one notification (title «وصل السائق», body «وصل السائق إلى موقعك، يرجى
الاستعداد لاستلام طلبك.»).

### Ordering blocks
A customer blocked by an admin (by account or by phone) gets 403
`messages.customer.ordering_blocked` from checkout; login, profile, order
history and tracking keep working, and `GET me` answers
`user.can_place_orders: false`. Unblocking takes effect on the next request.

### Support numbers
`GET auth/support` adds `support_phones: [{phone, label, is_whatsapp,
whatsapp_url}]` (active numbers in the admins' order); `support_phone` and
`support_whatsapp` stay.

## December 2026 additions (2026-12-23)

All additive; older apps keep working. Details: `docs/waffrli/eight-features-2026-12-23.md`.

* **Addresses** — `address_line` («المنطقة والشارع», area and street) is optional on
  `POST /addresses`, `PUT /addresses/{id}` and checkout; blank → `null`. Responses may carry
  `address_line: null` and `delivery.address.line: null`.
* **Store order** — `GET /branches` (and search): stores open now first, then closed ones, each group in
  the session's seeded random order (`sort_seed`); computed before pagination with a per-session
  snapshot so pages never repeat or skip a store. `is_accepting_orders` (paused) does not move a store.
* **Prices** — always SYP for customers. A product/option/package may be priced in USD by the store;
  the server multiplies by **that store's own rate**. Field shapes are unchanged
  (`price {amount, currency, display}`). A USD item without a store rate shows `price.amount = null`,
  `is_available = false`.
* **Checkout** — optional `expected_total` (displayed denomination). If the server total differs
  (rate or price changed) → **409** with the new total; reload the cart and confirm again.
* **Packages (bundles)** — `GET /branches/{branch}/packages`, `GET /branches/{branch}/packages/{package}`,
  `POST /cart/packages`, `PATCH /cart/packages/{line}`, `DELETE /cart/packages/{line}`. Carts gain
  `packages[]`; order items gain `kind` (`product` | `package`) and `package {id, contents[]}`
  (`product_id` is `null` on a package line).
* **Never exposed to customers**: restaurant discount, restaurant payable, platform retained amount.

## Phase 5 additions (2026-12-24)

All additive; existing requests and fields are unchanged. Mobile details and real examples:
`WAFFRLI_PHASE_5_MOBILE_HANDOFF.md` (repository root).

* **Performance** — `GET branches/{branch}/packages` and `GET carts` use a fixed number of queries
  (21 and 25 on the benchmark fixtures, whatever the number of packages or package lines).
* **Thumbnails** — `image_thumb_url` next to `image_url` (products, packages, product and store
  categories, offers, favorites, cart lines) and `logo_thumb_url` next to `logo_url` (stores):
  ~400 px WebP, absolute URL, `null` when none exists yet.
* **Offer metadata** — product cards' `offer` adds `discount_type` (`percent` | `fixed`) and
  `discount_value` (percent: decimal string such as `"10"`; fixed: price object in the display
  currency), the same types as `GET offers` — which keeps its four decimals (`"10.0000"`), so parse
  the value as a decimal, never compare strings.
* **Package quantity** — packages are always unlimited (2026-12-25: no stock is read, reserved or
  returned; `stock_left` is always `null`). `POST cart/packages` / `PATCH cart/packages/{line}` answer
  `422` with `error_code: package_unavailable`, or `quantity_limit` (> 99 per cart line). The cart is
  unchanged on refusal.
* **Option quantities** — one rule: up to `50` per option on a line (`ProductOption::MAX_QUANTITY`,
  same as the dashboard) and never above the option's own `max_quantity` (422
  `error_code: option_invalid`). Since 2027-01-06 this concerns choices only: an add-on counts once.
* **Error codes** — business refusals add an optional `error_code` (stable snake_case) beside the
  unchanged envelope: `price_changed`, `package_unavailable`,
  `quantity_limit`, `store_closed`, `store_not_accepting`, `ordering_blocked`, `ordering_paused`,
  `delivery_not_covered`, `below_min_order`, `item_unavailable`, `option_invalid`,
  `option_selection_rule`, `not_in_your_city`, `cart_empty`, `checkout_conflict`,
  `plus_benefit_unavailable`, `orders_in_progress` (account deletion), `account_pending_deletion`,
  `account_closed`, `account_suspended`, `delivery_address_required` (no default address: 409 while
  browsing, 422 at checkout). HTTP status codes and localized `error` texts are unchanged.
* **Addresses** — `PUT addresses/{address}` is an alias of `PATCH` (same partial update).
* **Order history** — `GET orders` accepts optional `status` (one or comma-separated),
  `from` / `to` (`Y-m-d`, inclusive, Asia/Damascus); filtered before pagination.
* **Privacy** — public `GET content/privacy` (published admin page; 404 until published); website
  `/privacy-policy` and `/delete-account`.
* **GPS privacy** — customers never receive `driver.location` events (order channels carry order
  events only).

## Phase 7 additions (2026-12-25)

Additive; older apps keep working unchanged.

* **Cart preview** — `preview.delivery_unavailable_reason`: `null` while `delivery_covered` is true,
  otherwise the `error_code` checkout would answer: `delivery_address_required` (no default address:
  open "Add address") or `delivery_not_covered` (the address is outside the delivery area).
* **Profile** — `user.recovery_days` (integer, 30) wherever the profile is returned: how long a deleted
  account can be restored. For the confirmation before `DELETE me`, which still answers `recovery_until`.
* **Cancellation** — `POST orders/{order}/cancel` decides under the order's database lock.
  Too late (confirmed, assigned, already closed…): 409 as before, now with
  `error_code: cancel_not_allowed`; reload the order and use `can_request_cancellation`.
  Repeating the customer's own successful cancellation answers 200 with the cancelled order
  (before: 409, or 422 when two taps overlapped) and changes nothing again.

## Packages of all restaurants (2026-12-29)

Additive; the cart, checkout, offers and PLUS are unchanged. Flutter: `WAFFRLI_RESTAURANT_PACKAGES_MOBILE_HANDOFF.md`
(repository root).

* **`GET packages`** (`page`, `per_page` 1–50, default 20, `store_id`) — `packages[]`, `stores[]`,
  `pagination`. The packages of every **restaurant** in the delivery city that can be ordered now, by the
  rules of `StorePackageService::unavailableReason()`, decided before pagination. Each appears once, at an
  open branch when it has one. Order: open first, `store_packages.sort_order`, `id`. `stores` depends on
  neither the page nor `store_id`.
* **Which stores are restaurants** — those in at least one store category whose slug is in
  `config('waffrli.restaurant_category_slugs')`: `restaurants`, `hama-restaurants`, `hama-grills`,
  `hama-pizza-fast-food`, `hama-sweets-bakeries`, `hama-cafes-juices`, `demo-restaurants`, `demo-bakeries`. To change the list, set `WAFFRLI_RESTAURANT_CATEGORY_SLUGS`
  (the complete list, comma-separated). Slugs: `GET store-categories`.
* **Comparison price** — `original_price`, `savings_amount` (price objects) and `savings_percent` (text,
  rounded down) on packages: the same contents bought one by one at that branch, options and quantities
  included, free items at their normal price. All `null` when it is not higher, when an item has no price,
  when one of the products has a running public offer, or when the display currency is not SYP. Display only.
* **Pictures** — `contents[].image_url` and `image_thumb_url` in the package endpoints (not in the cart).
* **Performance** — a fixed number of queries whatever the number of packages, components or branches.

## Endpoint inventory

Generated from `php artisan route:list --path=api/v1/customer` (63 routes). "token" = `auth:user` + `guard.identity:user` + `customer.active` + `throttle:customer-api`.

| Method | URI | Auth | Extra throttle |
|---|---|---|---|
| GET | `/api/v1/customer/addresses` | token | customer-api |
| POST | `/api/v1/customer/addresses` | token | customer-api |
| DELETE | `/api/v1/customer/addresses/{address}` | token | customer-api |
| PATCH | `/api/v1/customer/addresses/{address}` | token | customer-api |
| POST | `/api/v1/customer/addresses/{address}/default` | token | customer-api |
| POST | `/api/v1/customer/auth/logout` | token | customer-api |
| POST | `/api/v1/customer/auth/otp/request` | public | customer-otp |
| POST | `/api/v1/customer/auth/otp/verify` | public | customer-otp-verify |
| POST | `/api/v1/customer/auth/recovery/request` | public | customer-otp |
| POST | `/api/v1/customer/auth/recovery/verify` | public | customer-otp-verify |
| POST | `/api/v1/customer/auth/register` | public | customer-otp-verify |
| GET | `/api/v1/customer/startup-advertisement` | token | customer-api |
| GET | `/api/v1/customer/branches` | token | customer-api |
| GET | `/api/v1/customer/branches/{branch}` | token | customer-api |
| GET | `/api/v1/customer/branches/{branch}/products` | token | customer-api |
| GET | `/api/v1/customer/branches/{branch}/products/{product}` | token | customer-api |
| POST | `/api/v1/customer/broadcasting/auth` | token | customer-api |
| POST | `/api/v1/customer/cart/items` | token | customer-api |
| DELETE | `/api/v1/customer/cart/items/{item}` | token | customer-api |
| PATCH | `/api/v1/customer/cart/items/{item}` | token | customer-api |
| GET | `/api/v1/customer/carts` | token | customer-api |
| DELETE | `/api/v1/customer/carts/{cart}` | token | customer-api |
| GET | `/api/v1/customer/carts/{cart}` | token | customer-api |
| POST | `/api/v1/customer/carts/{cart}/checkout` | token | customer-api, customer-checkout |
| GET | `/api/v1/customer/cities` | token | customer-api |
| POST | `/api/v1/customer/cities/detect` | token | customer-api, 60,1 |
| GET | `/api/v1/customer/context` | token | customer-api |
| GET | `/api/v1/customer/currencies` | token | customer-api |
| GET | `/api/v1/customer/device-tokens` | token | customer-api |
| POST | `/api/v1/customer/device-tokens` | token | customer-api |
| DELETE | `/api/v1/customer/device-tokens/{deviceToken}` | token | customer-api |
| PATCH | `/api/v1/customer/device-tokens/{deviceToken}` | token | customer-api |
| GET | `/api/v1/customer/favorites` | token | customer-api |
| DELETE | `/api/v1/customer/me` | token | customer-api |
| GET | `/api/v1/customer/me` | token | customer-api |
| PATCH | `/api/v1/customer/me` | token | customer-api |
| DELETE | `/api/v1/customer/me/avatar` | token | customer-api |
| POST | `/api/v1/customer/me/avatar` | token | customer-api |
| POST | `/api/v1/customer/me/email/verification` | token | customer-api, 6,1 |
| POST | `/api/v1/customer/me/email/verify` | token | customer-api, 10,1 |
| GET | `/api/v1/customer/notifications` | token | customer-api |
| POST | `/api/v1/customer/notifications/read` | token | customer-api |
| GET | `/api/v1/customer/notifications/unread-count` | token | customer-api |
| POST | `/api/v1/customer/notifications/{notification}/read` | token | customer-api |
| GET | `/api/v1/customer/offers` | token | customer-api |
| GET | `/api/v1/customer/orders` | token | customer-api |
| GET | `/api/v1/customer/orders/{order}` | token | customer-api |
| POST | `/api/v1/customer/orders/{order}/cancel` | token | customer-api |
| POST | `/api/v1/customer/orders/{order}/cancellation-request` | token | customer-api |
| GET | `/api/v1/customer/packages` | token | customer-api |
| GET | `/api/v1/customer/payments` | token | customer-api |
| GET | `/api/v1/customer/plus/eligible-discounts` | token | customer-api |
| GET | `/api/v1/customer/plus/membership` | token | customer-api |
| GET | `/api/v1/customer/plus/plans` | token | customer-api |
| GET | `/api/v1/customer/plus/requests` | token | customer-api |
| POST | `/api/v1/customer/plus/requests` | token | customer-api, 10,1 |
| GET | `/api/v1/customer/product-categories` | token | customer-api |
| DELETE | `/api/v1/customer/products/{product}/favorite` | token | customer-api |
| POST | `/api/v1/customer/products/{product}/favorite` | token | customer-api |
| POST | `/api/v1/customer/products/{product}/rating` | token | customer-api |
| GET | `/api/v1/customer/refunds` | token | customer-api |
| GET | `/api/v1/customer/search` | token | customer-api, 60,1 |
| GET | `/api/v1/customer/store-categories` | token | customer-api |
| GET | `/api/v1/customer/wallet` | token | customer-api |
| GET | `/api/v1/customer/wallet/transactions` | token | customer-api |

## Phase 6 (2026-12-26): store preparation

No endpoint, field, status, event or notification of the customer API changed. For stores that use
the Store Application, `pending → accepted` happens when the store confirms, so `pending` can last a
few minutes longer. Preparation data is internal and never sent to customers
(`tests/Feature/StoreApp/CustomerPrivacyTest`).

## Self-pickup from the restaurant (2027-01-02)

Additive: without `fulfillment_method` an order is a delivery, as before. App instructions:
`WAFFRLI_CUSTOMER_PICKUP_FLUTTER_PROMPT.md` (repository root). Operations: section 15 of
[store-application.md](store-application.md).

* **Branches** (`GET branches`, `GET branches/{branch}`): `fulfillment {delivery, pickup, estimated_preparation_minutes}`.
* **Carts:** `fulfillment.methods` and `fulfillment.pickup` (branch, address, position, phone, usual minutes and a
  `quote` without delivery fee). `preview` stays the delivery calculation. One cart is one branch, so every order
  has exactly one pickup place.
* **Checkout:** `fulfillment_method` (`delivery` | `pickup`) and `pickup_branch_id` (the branch the customer confirmed).
  Pickup needs no address and no coverage, has no delivery fee and uses no PLUS free delivery; prices, offers, the
  PLUS merchandise discount, packages, minimum order, opening hours, stock, wallet and idempotency are unchanged.
  Codes: `pickup_not_offered`, `delivery_not_offered`, `pickup_branch_mismatch` (422).
* **Catalog:** the city still comes from the default address (409 `delivery_address_required` while browsing).
* **Orders:** `fulfillment_method`, `fulfillment_method_label`, `pickup {stage, location, expected_ready_at, payment, timeline, …}`.
  `pickup.code` is sent only to the order's customer in the order details, only while the order is accepted.
* **Told to the customer:** `order.accepted`, `order.pickup_time_changed`, `order.ready_for_pickup`, `order.pickup_reminder`,
  `order.collected`, and the live event `order.pickup_changed`. Readiness of a delivery order stays internal.

## Search by name, and the store's picture with an order (2026-12-31)

Additive; older apps keep working.

* **Compared text:** `GET search?q=` and `GET branches?search=` compare normalized names: `أ إ آ ٱ` = `ا`, `ى` = `ي`, no
  diacritics or tatweel, Arabic and Persian digits = `0-9`, lower case, punctuation = space. Stored in `search_text` on
  `stores`, `branches` and `products` (both languages), written on save; the migration fills existing rows.
* **Several words:** all must match, in any order. A product may be completed by its store's name, but at least one word
  must be in its own name.
* **Order:** exact name, name begins with the text, a word begins with it, contains it, words apart; then the store order
  of the session (open first, `sort_seed`).
* **Small mistakes:** only when nothing matches: one letter in words of 4–6 letters, two from 7 (at most 200 rows).
  `GET search` decides this for both lists together.
* **Answer of `GET search`:** `branches` and `products` (first 20 each, as before) plus `totals {products, branches}`.
  With `type=products|branches`: that list only, with `pagination`; `page`, `per_page` (1–50, default 20). Send the same
  `sort_seed` for every page. Another `type` answers 422.
* **Orders** (list, details, checkout): `branch.store` also has `logo_url` and `logo_thumb_url` (null without a logo).

## Store pictures, order numbers, notification texts (2027-01-05)

Additive; no endpoint, parameter or field was removed or renamed.

* **Cover picture** — the `store` object of `GET branches`, `GET branches/{branch}` and `GET search` (branches) has
  `image_url` and `image_thumb_url` beside `logo_url` and `logo_thumb_url`. Null until an administrator uploads one: show
  the logo. Orders, carts, packages and products carry the logo only.
* **Order numbers** — new orders: `WF` and random digits, six or more (`WF583921`; 2027-01-06).
  Older references stay (`WF000125`, `WF7K3QXM`). A string to show, never to parse, sort or count with.
* **Notification bodies** no longer contain the order number; titles and the identifiers in the data do.
* **Add-ons** of the store's library are ordinary options of a product for this API.

## Optional add-ons (2027-01-06)

No endpoint or field was added, removed or renamed. For groups with `kind: "addon"` in `GET branches/{branch}/products/{product}`:

* None, some or all can be chosen, each once per piece of the product. `min_select` is always 0, `max_select` the number of
  options sent, `max_quantity` 1. They never make `requires_options` true. Groups with nothing to offer in the branch are left out.
* `POST cart/items`: `options: [{"id": 24}, {"id": 25}]`. `quantity` is not needed; for an add-on any value counts as 1, and a
  repeated id counts once. `options` may be empty or missing. At most 200 options on a line.
* Refused with 422: `option_invalid` (another product, switched off, not sold in this branch), `option_selection_rule` (a size or
  a choice is missing or too many).
* `unit_price` = `base_unit_price` + `options_unit_price`; `line_subtotal` = `unit_price` × the quantity of the product. Prices sent by a client are not read.
* A cart line or an order saved before keeps the option quantity it shows.
* Groups of kind `size` and `choice` follow `min_select`, `max_select` and `max_quantity` as before.

## Tests

- `tests/Feature/Customer/*`:
  - `CustomerIdentityTest` (9)
  - `CustomerCatalogTest` (7, includes an N+1 query ceiling)
  - `CustomerCommerceTest` (9)
  - `ArabicSearchTest`
- `tests/Feature/Push`, `tests/Feature/Realtime`, `tests/Feature/Currency`: see `realtime-and-push.md` and `currency-switch.md`.
- Bruno: `api-tests/bruno/WAFFRLI-Customer` (README inside).
