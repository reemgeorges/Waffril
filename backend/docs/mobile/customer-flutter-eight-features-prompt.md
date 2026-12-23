# PROMPT A — WAFFRLI Customer Flutter app: December 2026 enhancements

## Status of this handoff (read first)

- **Backend: implemented and tested** in the WAFFRLI Laravel backend (`reemgeorges/Waffril`, feature branch `claude/eight-features`). The examples below are **real responses** captured from that code on the demo dataset (tokens removed, long objects trimmed with `…`).
- **Production: confirm before you release.** Check that production answers the new endpoint `GET {API_BASE}/api/v1/customer/branches/{branch}/packages` with HTTP 200. A 404 means this backend release is not deployed yet: hide the packages section and keep everything else working.
- **Flutter app: nothing changed yet.** Everything in “What you must build” is still to do. Do not claim a feature is done until it is implemented and tested in the app.

---

You are working on the WAFFRLI **customer** Flutter app (Arabic RTL first, English LTR). Implement the features below end to end: API client, models, state, UI, translations and tests. Keep every existing flow working. Every server change is **additive**: an older app keeps working against the new backend, and the new app must tolerate an older backend (missing fields → defaults below).

## 0. Common API rules (unchanged)

- **Base URL:** `{API_BASE}/api/v1/customer/` — e.g. `https://api.179-67-230-240.sslip.io/api/v1/customer/`.
- **Envelope:** `{"data": …, "status": true|false, "error": string|null, "statusCode": int}`. On `status: false`, show `error` as is (already in the request language).
- **Headers:** `Accept: application/json`, `Accept-Language: ar|en` (the app language), `Authorization: Bearer <customer token>`; checkout also sends `Idempotency-Key: <uuid>` (one per checkout screen, reused on every retry).
- **Money:** every amount is a **string** in the displayed denomination of `currency` (customers: `SYP`, new Syrian pound, 2 decimals, e.g. `"500.00"`). Never compute prices, discounts or totals in the app; show the server's strings.
- **Codes:** 400/422 validation, 401 token, 403 ordering blocked, 404 not found, 409 business conflict, 429 throttled (respect `Retry-After`).

## 1. Optional area and street in addresses

**Backend (done):** `address_line` («المنطقة والشارع») is optional on `POST addresses`, `PUT addresses/{id}` and at checkout. Blank or missing → stored as `null`. Responses may return `"address_line": null`; orders may return `delivery.address.line: null`.

Real response — `POST /api/v1/customer/addresses` with `"address_line": ""`:
```json
{
  "data": {
    "message": "Address saved.",
    "address": { "id": 12, "label": "Home", "address_line": null, "details": "Building 4, floor 2",
                 "lat": 33.5, "lng": 36.28, "city": { "id": 1, "name": "Damascus" }, "is_default": false }
  },
  "status": true, "error": null, "statusCode": 200
}
```

**Flutter (to do):**
- Address form: the area/street field is optional (label suffix «(اختياري)» / “(optional)”); remove its required validator; send `null` (or omit) when empty, trimmed text otherwise. The map pin (lat/lng), city and label rules are unchanged.
- Model: `String? addressLine`. Everywhere an address is shown (address list, checkout, order details, tracking), build the text from the non-empty parts (`label`, `address_line`, `details`) and never print `null`/empty separators.
- Tests: save with and without area/street; edit an address to clear it; checkout with an address that has no line.

## 2. Store list: open stores first (no client change required)

**Backend (done):** `GET branches` (and `search`) returns stores **open now first**, then closed ones; each group keeps the fair random order of your existing `sort_seed`. Open = the branch’s opening hours now (including overnight hours and temporary/manual closures). A branch paused with `is_accepting_orders: false` is still “open” and is not moved. The server snapshots the open set per customer and seed when page 1 is requested, so later pages never repeat or skip a store while hours change.

**Flutter (to do):**
- Keep sending the same `sort_seed` for every page of one home session (as today); request page 1 again (same seed) on pull-to-refresh to get a fresh open/closed split.
- Do **not** re-sort, re-group or filter the list client-side; keep banners/sliders unchanged.
- Keep showing the existing open/closed chip from `is_open_now` and the paused state from `is_accepting_orders`.

## 3. Prices in SYP from per-store dollar prices

**Backend (done):** a store may price products, options and packages in USD; the server converts them with **that store’s own rate**, so the app always receives SYP. Field names and shapes are unchanged: `price {amount, currency, display}`, option `price_delta {…}`, cart/order amounts. A USD-priced item whose store has no rate is returned with `"price": {"amount": null, …}` and `"is_available": false`.

Checkout has a new optional field **`expected_total`** (string, displayed denomination): the total the customer is looking at (`cart.preview.total`, or `with_free_delivery.total` / `without_free_delivery.total` matching the free-delivery switch). If the server’s total differs (a store changed its rate or a price changed), **nothing is ordered** and the server answers 409.

Real response — `POST /api/v1/customer/carts/1/checkout` with `{"expected_total": "1.00"}`:
```json
{ "data": null, "status": false,
  "error": "Prices changed since you opened your cart. The new total is 650.16 SYP. Please review your cart and confirm again.",
  "statusCode": 409 }
```

**Flutter (to do):**
- Treat `price.amount == null` as “unavailable” (disable add-to-cart), never as 0.
- Send `expected_total` on checkout. On 409: show the message, reload `GET carts/{cart}`, show the new totals and ask the customer to confirm again (keep the same `Idempotency-Key` only for retries of the **same** request; after the customer re-confirms new totals, generate a new key).
- Never display exchange rates or USD amounts to the customer.

## 4. Store packages (bundles)

**Backend (done):**

| Method | Path | Body | Result |
|---|---|---|---|
| GET | `branches/{branch}/packages` | – | `data.packages[]` |
| GET | `branches/{branch}/packages/{package}` | – | `data.package` (404 if not offered at this branch) |
| POST | `cart/packages` | `{branch_id:int, package_id:int, quantity:1..99, notes?:string≤255}` | `data.cart` (422 when the package cannot be ordered) |
| PATCH | `cart/packages/{line}` | `{quantity:0..99, notes?}` (0 removes) | `data.cart` |
| DELETE | `cart/packages/{line}` | – | `data.cart` |

A package is sold as **one item at its own price** (never the sum of its products; public offers never apply to it). Its contents are fixed by the store (products, quantities, fixed options, free items). Stock, if tracked, is reserved at checkout and returned if the order is cancelled.

Real response — `GET /api/v1/customer/branches/1/packages`:
```json
{
  "data": { "packages": [ {
    "id": 1, "kind": "package", "name": "Family box", "image_url": null,
    "price": { "amount": "500.00", "currency": "SYP", "display": null },
    "is_available": true, "unavailable_reason": null, "stock_left": 3,
    "contents": [
      { "product_id": 1, "name": "Chicken shawarma wrap", "quantity": 2, "is_free": false,
        "options": [ { "id": 1, "name": "Saj bread", "quantity": 1 }, { "id": 3, "name": "Garlic sauce", "quantity": 1 } ] },
      { "product_id": 3, "name": "Kebab plate", "quantity": 1, "is_free": true, "options": [] }
    ] } ] },
  "status": true, "error": null, "statusCode": 200
}
```
`GET …/packages/{id}` returns the same object plus `description` (string|null) and `branch {id, name, store {id, name}}`.

Types: `id` int; `name` string; `image_url` string|null; `price.amount` string|null; `is_available` bool; `unavailable_reason` one of `inactive | not_at_branch | out_of_stock | unpriceable | component_unavailable` or null; `stock_left` int|null (null = not tracked); `contents[].product_id` int; `contents[].name` string; `quantity` int; `is_free` bool; `options[]` `{id:int, name:string, quantity:int}`.

Real response — `POST /api/v1/customer/cart/packages` `{"branch_id":1,"package_id":1,"quantity":1}` (trimmed):
```json
{ "data": { "message": "Cart updated.", "cart": {
    "id": 1, "items": [],
    "packages": [ { "id": 1, "package_id": 1, "name": "Family box", "image_url": null, "quantity": 1, "notes": null,
                    "is_available": true, "unavailable_reason": null, "contents": [ … same as above … ],
                    "currency": "SYP", "unit_price": "500.00", "line_total": "500.00" } ],
    "preview": { "currency": "SYP", "subtotal": "500.00", "offer_discount": "0.00", "plus_discount": "0.00",
                 "delivery_fee": "150.16", "total": "650.16", … },
    "issue": null, … } },
  "status": true, "error": null, "statusCode": 200 }
```
Unavailable or not enough stock (real):
```json
{ "data": null, "status": false, "error": "This package is not available right now.", "statusCode": 422 }
```

Orders: an order item can be a package. Real item from `GET /api/v1/customer/orders/{id}`:
```json
{ "product_id": null, "kind": "package",
  "name": { "en": "Family box", "ar": "صندوق العائلة" }, "quantity": 1,
  "package": { "id": 1, "contents": [
      { "product_id": 1, "name": { "ar": "شاورما دجاج", "en": "Chicken shawarma wrap" }, "quantity": 2, "is_free": false,
        "options": [ { "group": { "ar": "نوع الخبز", "en": "Bread" }, "name": { "ar": "خبز صاج", "en": "Saj bread" }, "quantity": 1 }, … ] },
      { "product_id": 3, "name": { "ar": "صحن كباب", "en": "Kebab plate" }, "quantity": 1, "is_free": true, "options": [] } ] },
  "unit_price": "500.00", "line_total": "500.00", "base_unit_price": "500.00", "options_unit_price": "0.00",
  "line_subtotal": "500.00", "offer_discount": "0.00", "offer": null, "options": [], "notes": null }
```
Product items now carry `"kind": "product"` and `"package": null`. In order payloads names are `{ar, en}` objects (as `name` already was); in catalog/cart payloads they are strings in the request language.

**Flutter (to do):**
- Models: `StorePackage`, `PackageContent`, `CartPackageLine`; `Cart.packages` (default `[]` when absent); `OrderItem.kind` (default `product`), `OrderItem.package` (nullable), `OrderItem.productId` nullable.
- Store screen: a «الباقات» / “Packages” section above the menu when the list is not empty (hide on 404 or empty). Card: image (placeholder when null), «باقة» badge, name, contents list (“2 × Chicken shawarma wrap (Saj bread · Garlic sauce)”, free items tagged «مجاناً»), price, add button; unavailable → dimmed with «غير متاحة حالياً». Tap → package details (description, full contents, quantity stepper, add).
- Cart: render `packages[]` after `items[]` with the same line layout (badge, contents, `unit_price × quantity = line_total`, stepper → `PATCH`, delete → `DELETE`). A cart can contain only packages: do **not** hide carts whose `items` is empty when `packages` is not. Block checkout when any package line has `is_available: false` (same as unavailable items).
- Cart badge / item counts: sum item quantities **and** package quantities.
- Order details, order-placed and tracking screens: for `kind == "package"` show the contents under the line.
- Re-order / “order again” (if present): skip package lines or re-add them through `POST cart/packages`.
- Errors: show `error`; on 422 refresh the package list.

## 5. Marketing notifications (no API change)

Campaigns may now target regular customers, PLUS members or everyone; the app keeps receiving the existing `marketing.message` notification (push `data.event = "marketing.message"`, stored notification, realtime `notification.created` on `private-user.{id}`) with `marketing_broadcast_id`. A customer receives a campaign at most once. Nothing to change beyond what already exists.

## 6. Never in the customer app

The customer API returns **no** restaurant settlement or platform revenue data, and the app must not add, compute or display any. Prices, discounts and totals shown are exactly the server’s customer-facing amounts.

## 7. Offline and retries

- Catalog/package lists: cache last successful response per branch for display; refresh on reconnect.
- Cart mutations: disable the control while a request is in flight; on network failure keep the previous server cart and show a retry toast (never apply optimistic quantities that the server did not confirm).
- Checkout: one `Idempotency-Key` per checkout attempt, reused for automatic retries; a replay returns the same order (`replayed: true`).

## 8. Translations (add to ar/en)

| key | ar | en |
|---|---|---|
| packagesTitle | الباقات | Packages |
| packageBadge | باقة | Package |
| packageContents | محتويات الباقة | Package contents |
| packageFreeItem | مجاناً | free |
| packageUnavailable | هذه الباقة غير متاحة حالياً | This package is not available right now |
| packageAdded | تمت إضافة الباقة إلى السلة | Package added to your cart |
| addressLineOptional | المنطقة والشارع (اختياري) | Area and street (optional) |
| pricesChangedTitle | تغيّرت الأسعار | Prices changed |
| pricesChangedAction | مراجعة السلة | Review cart |

## 9. Acceptance scenarios

1. Save an address with an empty area/street → saved; list shows label and details without empty separators; checkout works.
2. Home: open stores appear before closed ones; scrolling pages never repeats a store; pull-to-refresh with the same seed keeps a stable order.
3. A USD-priced product shows its SYP price; after the store changes its rate, checkout with the old `expected_total` shows the 409 message, the cart reloads with the new total, and confirming places the order.
4. A store with packages shows the section; adding one creates a cart that contains only a package; the cart badge counts it; checkout succeeds; order details list its contents with the free item marked.
5. When a package component becomes unavailable, the package is dimmed, cannot be added, and a cart containing it blocks checkout with the unavailable message.
6. An older backend (no `packages` field, packages endpoint 404) → no packages section, no crash.
7. RTL Arabic and LTR English layouts are correct on every new widget; amounts render LTR inside Arabic text.
