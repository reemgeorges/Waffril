# 04 — API CONTRACTS

All endpoints the Flutter customer app calls (**62**: E01–E62). Paths are relative to `{API_BASE_URL}/api/v1/customer/`. Evidence: **[A]** Flutter source (file given), **[B]** local Laravel routes/controllers/FormRequests (read-only; outdated vs deployed), **[O]** the local OpenAPI file `docs/waffrli/openapi/waffrli-api.yaml` (generated 2026-11-15), **[F]** Flutter test fixtures `test/fixtures/**` (captured payloads). A per-endpoint verification matrix is in §14. JSON examples are **illustrative** (shapes derived from the Dart parsers); values are made up. No real customer data is included.

Backend OpenAPI (ask for it, **not included**): `docs/waffrli/openapi/waffrli-api.yaml` + `examples.json` in the Laravel repo. **It is dated 2026-11-15 and does not contain** `GET sliders`, the order/driver rating routes or per-line cart prices (§14). Prefer it over this file for everything it covers when they disagree, then tell the mobile developer.

---

## 1. Conventions shared by every endpoint

### 1.1 Request headers
| Header | When | Value |
|---|---|---|
| `Accept` | always | `application/json` [A `DefaultHeadersInterceptor`] |
| `Accept-Language` | always | `ar` or `en` (server localizes messages, names, status labels) |
| `Authorization` | every call except E01–E05, E60, E61 | `Bearer <token>` [A `AuthInterceptor`] |
| `Idempotency-Key` | E38 checkout only | UUID v4 |
| `Content-Type` | bodies | `application/json` (E09 uses multipart) |

### 1.2 Response envelope [A `api_client.dart`]
```json
{ "data": { }, "status": true, "error": null, "statusCode": 200 }
```
* Success when `status` is `true`, `1` or `"1"`. Otherwise failure; `error` is a **localized human message**, there is **no error code**.
* **HTTP is 200 for success including checkout.** Some failures also arrive as HTTP 200 with `status:false` and a `statusCode` in the body: when HTTP is 200, use `body.statusCode` as the real status.
* Failure mapping used by the app:

| Real status | Meaning in the app |
|---|---|
| 401 | session ended (only if the request carried a token) → clear session, go to login |
| 400 | validation, **only the first message** in `error` (FormRequest) |
| 422 | validation with `errors:{field:[msg,…]}` (inline) — or a business refusal without `errors` |
| 404/409/429/503 | business error: show `error`; **branch on endpoint + status, never on message text** |
| ≥500 (not 503) | server failure |
| no response / timeout | network failure ("offline") |

### 1.3 Pagination [A `paginated.dart`]
Query `?page=<n>&per_page=<n>`; the server **clamps `per_page` to 1–50** (default varies per endpoint) [B CustomerController::perPage]. Response `data` = `{ "<key>": [ … ], "pagination": { "current_page", "per_page", "total", "last_page" } }`. `hasMore = current_page < last_page`.

### 1.4 Money and ids
* Money = **decimal strings in major units** (`"8.00"`, `"36000"`), with a currency code beside them. Catalog prices are objects `{amount, currency, display?}`. Some lists (wallet transactions, payments, refunds, PLUS) are 4-decimal strings (`"15.0000"`).
* `lat`/`lng`: JSON numbers on addresses; **decimal strings** on cities.
* Notification ids are UUID strings; everything else integer ids.
* Datetimes: ISO-8601 strings.

### 1.5 Rate limits seen in routes [B]
`customer-otp` (E01, E04), `customer-otp-verify` (E02, E03, E05), `customer-content` 60/min/IP, `customer-api` (authenticated group), `customer-checkout` (E38), `60,1` on E15 and E31, `6,1`/`10,1` on email codes, `10,1` on E46. **Exact limits are defined server-side [D].** Handle 429.

### 1.6 Browser notes (all unverified [D])
CORS on the **local** backend config: `paths:['api/*']`, `allowed_origins:['*']`, `allowed_headers:['*']`, `supports_credentials:false` [B `config/cors.php`] — so a Bearer-token SPA works locally. **The deployed server's CORS is unknown**; the mobile app never needed it. Verify before choosing an auth strategy (`07` §3, `09` Q1).

---

## 2. Authentication

### E01 `POST auth/otp/request` — public [A auth_remote_data_source.dart:17]
Body `{ "phone": "+963912345678" }`. **Server normalises the phone first** (`PhoneNumber::normalize`, default country 963) then requires `^\+[1-9]\d{6,14}$` [B CustomerPhoneRequest]; the app sends an already-normalised E.164 value, so do the same. Response `data`: `{ "expires_in": 600, "resend_in": 60, "channel": "sms"?, "message": "…"? }` (seconds). Errors: 400/422 invalid phone, 429.

### E02 `POST auth/otp/verify` — public
Body `{ phone, code, device_id, device_name }`. Limits [B CustomerVerifyOtpRequest]: `code` `^\d{4,8}$`, `device_name` ≤100, `device_id` ≤191, the last two optional.
```json
// existing customer
{ "status": "logged_in", "token": "<opaque>", "user": { "id":1, "phone":"+9639…", "first_name":"…", "last_name":"…", "language":"ar" } }
// new customer
{ "status": "registration_required", "registration_token": "<opaque>", "expires_in": 900 }
```
(`data.status` is the login outcome — different from the envelope `status`.) Errors: wrong/expired code (400/422), 429, **409 = account pending deletion** (see E04/E05). Never log the token.

### E03 `POST auth/register` — public
Body `{ registration_token (≤2000), first_name (1–100), last_name (1–100), language: "ar"|"en" (optional), device_id (≤191, optional), device_name (≤100, optional) }` → `{ token, user }` [B CustomerRegisterRequest]. **422 = registration session expired/used** → verify phone again.

### E04 `POST auth/recovery/request` — public
Body `{ phone }` → same as E01.

### E05 `POST auth/recovery/verify` — public
Body `{ phone, code, device_id, device_name }` → `{ token, user }`.

### E06 `POST auth/logout` — auth
Body `{ device_id }` → `data` unused. Also deactivates that device's push token.

`device_id` = stable per-install id. `device_name` = a label. **One active device:** every new login invalidates the previous token (next call → 401).

---

## 3. Profile

### E07 `GET me` — auth → `{ "user": Profile }`
```json
{ "user": { "id":1, "phone":"+9639…", "first_name":"…", "last_name":"…", "email":null, "email_verified":false,
  "avatar_url":null, "language":"ar", "selected_address":{"id":4,"label":"المنزل"}|null,
  "delivery_city":{"id":2,"name":"حمص"}|null, "display_currency":{"id":2,"code":"SYP"}|null } }
```
### E08 `PATCH me` — auth
Body (only changed keys): `first_name` (≤100, not empty), `last_name` (≤100, not empty), `email` (`null` clears; RFC email ≤255), `language` (`ar`|`en`), `display_currency_id` (`null` clears; must exist) → `{user}`. [A profile_data.dart `profileChangesBody`; B CustomerProfileRequest]
### E09 `POST me/avatar` — auth, multipart field `avatar` → `{user}`
Server rules [B CustomerAvatarRequest]: image `jpg, jpeg, png, webp`, **max 3072 KB**, max 4000×4000 px.
### E10 `DELETE me/avatar` — auth → `{user}`
### E11 `POST me/email/verification` — auth (sends a code; 6/min [B])
### E12 `POST me/email/verify` — auth, `{ code }` (`^\d{4,8}$` [B]) → `{user}`
### E13 `GET currencies` — auth [A currency_data.dart]
`{ "currencies":[{ "id":1,"code":"USD","name":"US Dollar","symbol":"$","decimals":2,"is_default":true,"exchange_rate":"13000.0000"? }] }`. `exchange_rate` = units per one default-currency unit; **display only**.

---

## 4. Location and addresses

### E14 `GET cities` → `{ "cities":[{ "id":2, "name":"حمص", "center_lat":"34.7324000", "center_lng":"36.7137000", "radius_km":"18.00" }] }` [A address_data.dart]
### E15 `POST cities/detect` — body `{lat, lng}` → `{ "city": City }`; **404 = point not served** (not an error to show as failure). Throttle 60/min.
### E16 `GET addresses` → `{ "addresses":[ Address ] }` (default first)
```json
{ "id":4, "label":"المنزل", "address_line":"المزة، شارع الجلاء", "details":"الطابق 2", "lat":33.5138, "lng":36.2765,
  "city":{"id":1,"name":"دمشق"}, "is_default":true }
```
### E17 `POST addresses` / E18 `PATCH addresses/{id}`
Body `{ label: string|null (≤60), address_line (req on create, ≤255), details: string|null (≤500), lat (−90..90), lng (−180..180) (req on create), is_default }` → `{ "address": Address }`. The server also accepts an optional `city_id` (must exist) which the Flutter app **does not send** (city is derived from lat/lng) [B CustomerAddressRequest]. **422** if outside every active city; label is a **free string** (no enum).
### E19 `DELETE addresses/{id}` → empty data
### E20 `POST addresses/{id}/default` → `{ "address": Address }`
**Side effect:** the default address sets the catalog city. After any address change re-fetch E07 (`delivery_city`, `selected_address`) and catalog data.

---

## 5. Catalog (needs a default address; otherwise **409**)

### E21 `GET store-categories` → `{ "store_categories":[{ "id":6, "name":"مطاعم", "image_url":"https://…"? }] }`
### E22 `GET product-categories` → `{ "categories":[{ "id":1,"name":"…","children":[…] }] }`
### E23 `GET branches` — query `page, per_page(20), store_category_id?, search?` → `{ "branches":[ BranchSummary ], "pagination":{…} }`
```json
{ "id":11, "name":"فرع المزة",
  "store":{ "id":3,"name":"شامي غريل","logo_url":"https://…"|".svg","categories":[{"id":6,"name":"مطاعم"}],"plus_discount_percent":"5"|null },
  "address":"المزة، دمشق", "is_open_now":true, "is_accepting_orders":true,
  "min_order":{ "amount":"10.00","currency":"USD","display":{"amount":"130000","currency":"SYP"}? }|null }
```
### E24 `GET branches/{id}` → `{ "branch": BranchSummary + { phone, product_categories:[{id,name}], opening_hours:[{day_of_week,opens_at,closes_at}] } }`
### E25 `GET branches/{id}/products` — `page, per_page(30), category_id?, search?` → `{ "products":[ProductSummary], "pagination" }`
```json
{ "id":101, "branch_product_id":201, "name":"شاورما", "price":{"amount":"4.00","currency":"USD","display":{…}?},
  "image_url":"https://…"|null, "categories":[{"id":1,"name":"مشاوي"}],
  "offer":{"id":7,"name":"…","price_after_offer":{"amount":"3.40","currency":"USD"}}|null,
  "is_available":true, "requires_options":false }
```
### E26 `GET branches/{b}/products/{p}` → `{ "product": ProductSummary + { description, branch:{id,name,store:{id,name}}, option_groups:[ OptionGroup ] } }`
```json
{ "id":5, "name":"الحجم", "kind":"choice", "min_select":1, "max_select":1,
  "options":[{ "id":51,"name":"كبير","price_delta":{"amount":"1.00","currency":"USD"},"max_quantity":1,"is_available":true }] }
```
### E27 `GET sliders` → `{ "sliders":[{ "id":1,"title":"…","subtitle":"…"|null,"image_url":"…"|null,"action":"store"|<other>,"store":{"id":3,"name":"…","branch_id":11}|null }] }`
Only `action:"store"` with `store.branch_id > 0` navigates (to that branch); any other action is promotional only. **Not in the local backend [B]; deployed-only [A].**
### E28 `GET favorites` → `{ "favorites":[{ "id":101,"name":"…","image_url":null,"store":{"id":3,"name":"…"} }] }`
### E29 `POST products/{productId}/favorite` / E30 `DELETE products/{productId}/favorite` → empty
### E31 `GET search?q=` (2–60 chars; client does not call below 2) → `{ "branches":[BranchSummary], "products":[ProductSummary + branch ] }`
### E32 `GET offers` → `{ "offers":[{ "id":7,"name":"…","discount_type":"percent","discount_value":"15.0000","store":{"id":3,"name":"…"},"branch":{"id":11}|null,"product":{"id":101,"name":"…","image_url":null}|null }] }`
For `discount_type:"fixed"`, `discount_value` is a price object `{amount,currency,display?}`.

---

## 6. Cart and checkout

Server keeps **one cart per branch**. Server computes all prices.

### E33 `GET carts` → `{ "carts":[ Cart ] }`
```json
{ "id":9, "branch":{"id":11,"name":"فرع المزة","store":{"id":3,"name":"شامي غريل"}},
  "items":[{ "id":31,"product_id":101,"name":"شاورما","image_url":null,"quantity":2,"notes":null,"is_available":true,
    "currency":"SYP","base_unit_price":"52000","options_unit_price":"13000","unit_price":"65000",
    "line_subtotal":"130000","offer_discount":"0","line_total":"130000",
    "options":[{"id":51,"name":"كبير","group":"الحجم","quantity":1,"unit_price_delta":"13000","total_price_delta":"26000"}] }],
  "preview":{ "currency":"SYP","subtotal":"130000","offer_discount":"0","plus_discount":"6500","plus_discount_percent":"5",
    "delivery_fee":"0","delivery_fee_original":"15000","plus_delivery_discount":null,"plus_delivery_discount_percent":null,
    "total":"123500","free_delivery_available":true,"free_delivery_applied":true,"free_deliveries_remaining":2,
    "delivery_covered":true,"meets_min_order":true,
    "without_free_delivery":{"delivery_fee":"15000","delivery_fee_original":"15000","total":"138500","plus_delivery_discount":null,"plus_delivery_discount_percent":null} }|null,
  "issue":null }
```
* Per-line price fields (`currency`, `*_unit_price`, `line_*`, `offer_discount`) exist from **backend PR #11 (2026-11-22)**; `null` when the cart can't be priced or the server lacks the PR → show **no** line price (never compute one). [A cart_data.dart:73]; deployment status on the live server was **unverified** at last check [C memory note].
* `preview` is `null` when empty or unpriceable; then `issue` holds a localized reason (e.g. unavailable item, invalid option).
* `meets_min_order` defaults to `true` when absent. Free delivery: server quotes it **by default whenever available** (`free_delivery_applied`); `without_free_delivery` is the alternative quote if the customer declines it.
### E34 `POST cart/items`
Body `{ branch_id, product_id, quantity, options?:[{id, quantity}], notes? }` (notes trimmed; omitted when empty) → `{ "cart": Cart }`. Server limits [B CustomerCartController]: `quantity` integer **1–99**, `options` ≤30 entries, `options[].quantity` **1–20** (optional), `notes` ≤255. Adding to another branch creates/uses that branch's cart.
### E35 `PATCH cart/items/{itemId}` `{ quantity }` (server accepts **0–99** [B]; the app never sends 0, it uses E36 to remove) → `{cart}`; E36 `DELETE cart/items/{itemId}` → `{cart}`; E37 `DELETE carts/{cartId}` → empty. 404 → refresh carts.

### E38 `POST carts/{cartId}/checkout`
Headers: `Idempotency-Key: <uuid>` (**required**). Body:
```json
{ "address_id": 4, "wallet_amount": "max", "use_free_delivery": true, "notes": "…" }
```
**What the app sends** [A]: `address_id`; `wallet_amount: "max"` only when the customer opts to use the wallet (else omitted); `use_free_delivery` **always** (server default is "use it"); `notes` optional.
**What the server accepts** [B CustomerCartController::checkout]: `address_id` int, `currency_id` int, `wallet_amount` string matching `^(max|\d{1,14}(\.\d{1,4})?)$`, `use_free_delivery` bool, `scheduled_for` date, `notes` ≤500, `checkout_key` uuid (fallback if the header is absent). **The website should send only what the app sends** unless the backend owner confirms the others (a decimal `wallet_amount` is typed in the *displayed* denomination and converted server-side — this is the server's conversion, not yours; unverified from clients).
`Idempotency-Key` must be 36 chars of `[0-9a-fA-F-]`; missing/invalid → **422** "Idempotency-Key (uuid) field is required" [B, F checkout_422_key.json].
Response `{ "message": "Order placed.", "order": Order, "replayed": false }` (`replayed:true` when the same key was seen) [F checkout_200.json]. Failures (closed branch, price/availability change, below minimum, no coverage…) are business errors (409/422) with a localized `error`. After success the app refreshes wallet balances.

---

## 7. Orders

### E39 `GET orders?scope=current|previous&page&per_page(20)` → `{ "orders":[ Order(summary) ], "pagination" }` — no status filter. Any other/missing `scope` returns **all** orders [B CustomerOrderController].
### E40 `GET orders/{id}` → `{ "order": Order(detailed) }`
### E41 `POST orders/{id}/cancel` `{ note? }` → `{order}` (when `can_cancel`)
### E42 `POST orders/{id}/cancellation-request` `{ note? }` (when `can_request_cancellation`)

**Order object** [A `core/orders/order_snapshot.dart`]:
```json
{ "id":12, "order_number":"WF-2026-000123", "status":"assigned", "status_label":"تم تعيين سائق",
  "type":"asap"|"scheduled", "type_label":"…", "scheduled_for":null, "created_at":"2026-12-01T10:00:00Z",
  "can_cancel":false, "can_request_cancellation":true, "realtime_channel":"order.12"|null,
  "currency":{"code":"SYP","symbol":"ل.س","decimals":2}, "total":"123500",
  "branch":{"id":11,"name":"…","store":{"id":3,"name":"…"}},
  "items":[{ "product_id":101, "name":{"ar":"شاورما","en":"Shawarma"}, "quantity":2, "unit_price":"65000", "line_subtotal":"130000", "offer_discount":"0", "line_total":"130000",
      "notes":null, "offer":{"type":"percent","percent":"15.0000"}|null, "options":[{"group":{"ar":"…","en":"…"},"option":{"ar":"كبير","en":"Large"}}] }],
  "amounts":{ "subtotal":"…","offer_discount":"…","plus_discount":"…","delivery_fee":"…","delivery_fee_original":"…","free_delivery_applied":true,
     "plus_discount_percent":"5","plus_delivery_discount":"…","plus_delivery_discount_percent":"50","total":"…" },
  "payments":[{ "method":"cash","method_label":"…","amount":"…","status":"pending","status_label":"…","refunded":null }],
  "refunds":[{ "amount":"…","reason":"…","reason_label":"…","created_at":"…" }],
  "status_history":[{ "from":"pending","from_label":"…","to":"accepted","to_label":"…","at":"…" }],
  "cancellation":{ "by":"…","by_label":"…","reason":"…","reason_label":"…","at":"…" }|null,
  "cancellation_requests":[{ "status":"pending","status_label":"…","note":null,"admin_note":null,"created_at":"…" }],
  "driver":{ "first_name":"…","vehicle_type":"…" }|null,
  "delivery":{ "address":{"label":"…","line":"…","details":"…"}, "distance_km":3.2, "lat":33.5, "lng":36.3, "notes":null },
  "ratings":{ "can_rate_order":true,"can_rate_driver":true,"order":{"rating":5,"comment":"…","is_hidden":false,"updated_at":"…"}|null,"driver":null } }
```
* Field names above are confirmed by fixtures `test/fixtures/orders/*.json`, `cart/checkout_200.json` [F] and OpenAPI examples [O], **except** `ratings` and `driver{first_name,vehicle_type}` (no fixture: Flutter parser only) and the idealised values.
* **List rows carry only summary fields**; detailed fields (`items`, …) appear in E40/checkout (the app sets `isDetailed = has 'items'`). `amounts.total` falls back to top-level `total`.
* **Names inside `items[].name` and option `group`/`option` are `{ar,en}` objects** (immutable snapshot). Every other name is a localized string. Pick by UI language, fall back to `en`, then any.
* `ratings` is absent on a backend without PR #12 → hide rating UI.
* `status` ∈ `pending, accepted, assigned, picked_up, delivered, cancelled` (treat unknown as unknown).
* `driver` only while `assigned`/`picked_up`. `status_history` `from == to` on `assigned` = driver changed.

### E52 `PUT orders/{id}/rating` / E53 `PUT orders/{id}/driver-rating`
Body `{ "rating": 1..5, "comment": "text"|null }` (≤1000 chars; `null` clears) → `{ "rating": { rating, comment, is_hidden, updated_at } }`. Only when the order JSON says `can_rate_order` / `can_rate_driver`. Never send a driver id. **Absent from the local backend [B]; deployed-only [A], deployment unverified [C].**

---

## 8. Wallet, payments, refunds

### E48 `GET wallet` → `{ "wallets":[{ "currency":"SYP","symbol":"ل.س","balance":"0.0000" }] }` (also used by checkout; keyed by currency)
### E49 `GET wallet/transactions?currency&page&per_page(20)` → `{ "transactions":[{ "id":1,"type":"refund","type_label":"…","direction":"credit"|"debit","direction_label":"…","currency":"SYP","amount":"15000.0000","balance_after":"…","order_number":"…"|null,"created_at":"…" }], "pagination" }`
### E50 `GET payments?page&per_page` → `{ "payments":[{ "order_number":"…","method":"wallet"|"cash","method_label":"…"|{ar,en},"currency":"…","amount":"…","status":"…","status_label":"…","collected":"…","reversed":"…","refunded":"…","paid_at":"…"|null }], "pagination" }`
### E51 `GET refunds?page&per_page` → `{ "refunds":[{ "order_number":"…","currency":"…","amount":"…","reason":"…","reason_label":"…","credited_to":"…","created_at":"…" }], "pagination" }`
No top-up/deposit/withdraw endpoints exist.

---

## 9. PLUS

### E43 `GET plus/plans` → `{ "program":{ "free_deliveries_per_cycle":3,"delivery_discount_percent":"50","subscription":{"message":"…","whatsapp_number":"…","whatsapp_url":"https://wa.me/…"} }|null, "plans":[{ "id":1,"name":"…","description":"…","duration_days":30,"free_deliveries_per_cycle":3,"display_price":"…"|null,"currency":"…"|null,"store_benefits":[ StoreDiscount ] }] }`
### E44 `GET plus/membership` → `{ "membership": Membership | null }` (see `02` F31 for fields). Fixture `plus/membership_active.json` [F] also shows `renewal_policy`, `custom_duration_days`, `current_cycle.id`, `current_cycle.plan_name{ar,en}`, `next_cycle`; the app ignores the extras.
### E45 `GET plus/requests` → `{ "requests":[{ id,type,type_label,status,status_label,created_at,plan:{name}|null,note,admin_note,reviewed_at }] }`
### E46 `POST plus/requests` `{ type: "new"|"renew"|"change"|"cancel"|"custom", plan_id?, note? }` → empty (throttle 10/min). Server: `note` ≤500 and **required when `type=custom`**; 409/422 business errors exist [B, F submit_409/422].
### E47 `GET plus/eligible-discounts` → `{ has_active_cycle, free_deliveries_remaining, discounts:[StoreDiscount], note }`
`StoreDiscount` = `{ store:{id,name}, discount_type:"percent"|"fixed", discount_value:"5.0000", max_discount:"…"|null, min_order:"…"|null }`. Names may be string or `{ar,en}`. `display_price` and fixed discounts have **no currency field** [C STATUS.md].
Only open server-built `https://wa.me/` links.

---

## 10. Notifications and devices

### E54 `GET notifications?page&per_page&unread=1` → `{ "notifications":[{ "id":"<uuid>","type":"…","event":"order.delivered","title":"…","message":"…","references":{"order_id":12,"order_number":"…"},"read_at":null,"created_at":"…" }], "pagination" }`
`event` examples: `order.*`, `plus.request_approved`, `marketing.message`. Unknown events → open the inbox only.
### E55 `GET notifications/unread-count` → `{ "unread_count": 3 }`
### E56 `POST notifications/read` body `{ ids?: [uuid…] }` (≤100 uuids [B]; omit = all) → `{ "marked": n }`
### E57 `POST notifications/{uuid}/read` → empty
### E58 `POST device-tokens` `{ token, platform:"android"|"ios", device_id, device_name? }` → `{ "device_token":{ "id": n } }` — **FCM, mobile only**
### E59 `PATCH device-tokens/{id}` `{ token }` (404 = row gone → register again) — **mobile only**

---

## 11. Public content

### E60 `GET content/terms` → `{ "page":{ "key","title","body","version":1,"published_at" } }`; **404 = not published yet**
### E61 `GET content/faqs` → `{ "faqs":[{ "id","question","answer" }] }`
Both public; follow `Accept-Language`; drafts never returned.

---

## 12. Realtime (Reverb, Pusher protocol 7) — E62 and the socket

### E62 `POST broadcasting/auth` — auth [A realtime_transport.dart:161; B]
Form fields `socket_id`, `channel_name` → raw `{ "auth": "<key>:<signature>" }` (**not** the envelope). Bearer token required.

Socket: `wss://{reverb_host}:{port}/app/{REVERB_APP_KEY}` (public app key only). Host/port/key come from deployment config [A `app_config.dart`: `REVERB_APP_KEY, REVERB_HOST, REVERB_PORT, REVERB_SCHEME`]; **ask the mobile developer for the staging/prod values** (the remote test host used wss on port 8443 [C]). Reverb origin policy [B `config/reverb.php`]: `allowed_origins` = the comma list in env `REVERB_ALLOWED_ORIGINS` (**default `*`**), plus empty-origin clients only when `REVERB_ALLOW_ORIGINLESS_CLIENTS=true` (mobile apps send no `Origin`). A browser always sends `Origin`, so it works locally by default; **the deployed `REVERB_ALLOWED_ORIGINS` value is unknown [D]** and must include the website origin.

| Channel | Events (payload keys) |
|---|---|
| `private-user.{userId}` | `order.status_changed`; `Illuminate\Notifications\Events\BroadcastNotificationCreated` |
| `private-order.{orderId}` | `order.status_changed`; `driver.location` |

* `order.status_changed` data: `order_id`, `order_number?`, `from`, `status` (machine), `status_labels:{ar,en}`, `tracking` (bool: a driver is delivering), `driver_changed` (bool), `at` (ISO time). The app **re-reads E40** after it. Dedupe key `status:{orderId}:{from}>{status}@{at}` (arrives on both channels).
* `driver.location` data: `driver_id`, `lat`, `lng`, `at`. Payload has **no order id** — take it from the channel name. Dedupe `loc:{orderId}:{driverId}@{at}`. Real positions only; no ETA.
* `BroadcastNotificationCreated` data: `id` (notification uuid), `event`, `title`, `message`, references (same fields as E54); `id` ↔ E54 `id`.
* Channel `order.{id}` is refused for finished orders; leave on `delivered`/`cancelled`. Connect while the page is visible; reconnect with backoff; after reconnect re-read REST state.

---

## 13. Endpoint index

| ID | Method path | Auth | | ID | Method path | Auth |
|---|---|---|---|---|---|---|
| E01 | POST auth/otp/request | – | | E32 | GET offers | ✔ |
| E02 | POST auth/otp/verify | – | | E33 | GET carts | ✔ |
| E03 | POST auth/register | – | | E34 | POST cart/items | ✔ |
| E04 | POST auth/recovery/request | – | | E35 | PATCH cart/items/{id} | ✔ |
| E05 | POST auth/recovery/verify | – | | E36 | DELETE cart/items/{id} | ✔ |
| E06 | POST auth/logout | ✔ | | E37 | DELETE carts/{id} | ✔ |
| E07 | GET me | ✔ | | E38 | POST carts/{id}/checkout | ✔ |
| E08 | PATCH me | ✔ | | E39 | GET orders | ✔ |
| E09 | POST me/avatar | ✔ | | E40 | GET orders/{id} | ✔ |
| E10 | DELETE me/avatar | ✔ | | E41 | POST orders/{id}/cancel | ✔ |
| E11 | POST me/email/verification | ✔ | | E42 | POST orders/{id}/cancellation-request | ✔ |
| E12 | POST me/email/verify | ✔ | | E43 | GET plus/plans | ✔ |
| E13 | GET currencies | ✔ | | E44 | GET plus/membership | ✔ |
| E14 | GET cities | ✔ | | E45 | GET plus/requests | ✔ |
| E15 | POST cities/detect | ✔ | | E46 | POST plus/requests | ✔ |
| E16 | GET addresses | ✔ | | E47 | GET plus/eligible-discounts | ✔ |
| E17 | POST addresses | ✔ | | E48 | GET wallet | ✔ |
| E18 | PATCH addresses/{id} | ✔ | | E49 | GET wallet/transactions | ✔ |
| E19 | DELETE addresses/{id} | ✔ | | E50 | GET payments | ✔ |
| E20 | POST addresses/{id}/default | ✔ | | E51 | GET refunds | ✔ |
| E21 | GET store-categories | ✔ | | E52 | PUT orders/{id}/rating | ✔ |
| E22 | GET product-categories | ✔ | | E53 | PUT orders/{id}/driver-rating | ✔ |
| E23 | GET branches | ✔ | | E54 | GET notifications | ✔ |
| E24 | GET branches/{id} | ✔ | | E55 | GET notifications/unread-count | ✔ |
| E25 | GET branches/{id}/products | ✔ | | E56 | POST notifications/read | ✔ |
| E26 | GET branches/{b}/products/{p} | ✔ | | E57 | POST notifications/{uuid}/read | ✔ |
| E27 | GET sliders | ✔ | | E58 | POST device-tokens (mobile) | ✔ |
| E28 | GET favorites | ✔ | | E59 | PATCH device-tokens/{id} (mobile) | ✔ |
| E29 | POST products/{id}/favorite | ✔ | | E60 | GET content/terms | – |
| E30 | DELETE products/{id}/favorite | ✔ | | E61 | GET content/faqs | – |
| E31 | GET search | ✔ | | E62 | POST broadcasting/auth | ✔ |

**No OTP read-back endpoint:** the former local-only `GET /api/v1/dev/otp` was removed on 2026-12-12. No route returns OTP codes in any environment; staff who must help a customer use the admin "Generate Login Code" action.

## 14. Verification matrix (audit 2026-12-03)

Legend: **A** Flutter source · **B** local Laravel routes/controllers · **O** local OpenAPI (2026-11-15) · **F** Flutter fixture. ✔ = confirmed, – = not present. Shapes confirmed from **A** only are *parser-verified*; they have no captured payload.

| Endpoints | A | B | O | F | Status |
|---|---|---|---|---|---|
| E01–E06 auth | ✔ | ✔ | ✔ | ✔ (`auth/*`) | **Verified** |
| E07, E08 me | ✔ | ✔ | ✔ | ✔ (`profile/*`, `auth/me_*`) | **Verified** |
| E09, E10 avatar | ✔ | ✔ | ✔ | – | Verified by source/OpenAPI; no fixture |
| E11, E12 email verification | ✔ | ✔ | ✔ | – | Verified by source/OpenAPI |
| E13 currencies | ✔ | ✔ | ✔ | ✔ | **Verified** |
| E14–E20 cities, addresses | ✔ | ✔ | ✔ | ✔ | **Verified** |
| E21–E26, E28–E32 catalog, favorites, search, offers | ✔ | ✔ | ✔ | ✔ | **Verified** |
| **E27 sliders** | ✔ | – | – | ✔ (`catalog/sliders_200.json`) | **Deployed-only; fixture + parser only** |
| E33–E38 carts, checkout | ✔ | ✔ | ✔ | ✔ | **Verified**, except per-line prices and `without_free_delivery`/`free_deliveries_remaining` (fixture `cart_item_pricing_200.json`, `carts_200.json`; not in OpenAPI/local backend → PR #11 era) |
| E39–E42 orders, cancel | ✔ | ✔ | ✔ | ✔ | **Verified** (`driver`, `ratings`, `vehicle_type` have no fixture) |
| **E52, E53 order/driver rating** | ✔ | – | – | – | **UNVERIFIED** (PR #12; parser/source only; local backend has only the old `POST products/{id}/rating`) |
| E43–E47 PLUS | ✔ | ✔ | ✔ | ✔ | **Verified** |
| E48–E51 wallet, payments, refunds | ✔ | ✔ | ✔ | ✔ | **Verified** (`credited_to` on refunds: no fixture) |
| E54–E57 notifications | ✔ | ✔ | ✔ | ✔ | **Verified** |
| E58, E59 device tokens (mobile) | ✔ | ✔ | ✔ | ✔ | Verified; **not for web** |
| E60, E61 content | ✔ | ✔ | ✔ | – | Verified by source/OpenAPI |
| E62 broadcasting/auth | ✔ | ✔ | ✔ | – | Verified by source/OpenAPI; browser behaviour unverified |
| Reverb events (`order.status_changed`, `driver.location`, `BroadcastNotificationCreated`) | ✔ (parsers) | partly (config) | – | – | **Parser-verified only** — no captured socket payloads |

Counts: **62** endpoints = **59 verified in OpenAPI + local backend** · **1 deployed-only with fixture (E27)** · **2 unverified (E52, E53)**.

## 15. Compatibility notes
* OpenAPI/local routes **not used** by the app: `GET carts/{cart}`, `DELETE me`, `GET context`, `POST products/{product}/rating`, `GET/DELETE device-tokens` — contracts for web unverified; ask before using.
* Throttled login endpoints: do not auto-retry OTP requests.
* `checkout_key`, `currency_id`, `scheduled_for`, decimal `wallet_amount`: accepted by the server, **not used by the app** — do not use without the backend owner's confirmation.
