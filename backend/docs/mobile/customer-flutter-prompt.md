# PROMPT A — WAFFRLI Customer Flutter app

## Status of this handoff (read first)

- **Backend: implemented.** Every endpoint, field, status and notification below is implemented and tested in the WAFFRLI Laravel backend (`reemgeorges/Waffril`, PR #39, merged into `main`). The examples are real responses captured from that code on the demo dataset; tokens are removed and long objects trimmed (`…`).
- **Production: confirm before you release.** Before shipping, check that production answers the new endpoint: `GET {API_BASE}/api/v1/customer/app-version?platform=android&version=1.0.0` must return HTTP 200 with a `data.status` field. A 404 means the backend release is not deployed yet.
- **Flutter app: nothing changed yet.** All the work in "What you must build" is still to do in the customer app.

---

You are working on the WAFFRLI **customer** Flutter app (Arabic RTL first, English LTR).

Implement the features below end to end: API client, models, state, UI, translations and tests. Keep every existing flow working. Every server change is additive, so an older app version keeps working against the new backend.

## 0. Common API rules (unchanged, for reference)

- **Base URL:** `{API_BASE}/api/v1/customer/`.
- **Envelope:** every response is `{"data": …, "status": true|false, "error": string|null, "statusCode": int}`.
- **Language:** send `Accept-Language: ar` or `en` (the app language). Messages, labels and errors come back in that language; show `error` as is.
- **Auth:** `Authorization: Bearer <customer token>` on every endpoint except the public ones marked *public* below.
- **HTTP codes used here:**
  - 400: validation (FormRequest), e.g. phone or app-version input.
  - 401: missing or expired token.
  - 403: forbidden; here, ordering blocked.
  - 404: not found.
  - 409: business conflict.
  - 422: validation on some customer endpoints, e.g. an invalid `sort_seed`.
  - 429: throttled; respect `Retry-After`.

## 1. App version check (mandatory / optional update)

`GET /api/v1/customer/app-version?platform=android|ios&version=<x.y.z>&build=<int>` (*public*)

- No token. Throttled to 60 requests per minute per IP.
- **Advisory:** the server never refuses login, OTP or any other call because of the app version.
- Query parameters:
  - `platform`: required, `android` or `ios`.
  - `version`: required. Numeric version of 1 to 4 parts, such as `2.2.0`. A `v` prefix and `-beta` / `+45` suffixes are accepted and ignored.
  - `build`: optional integer.
- Values come from `package_info_plus`: `version` and `buildNumber`.
- Response fields: `status`, `update_available`, `mandatory`, `app_type`, `platform`, `installed_version`, `installed_build`, `latest_version`, `latest_build`, `min_supported_version`, `min_supported_build`, `download_url`, `message`.
- How the server decides `status`:
  - It compares numerically, part by part, then by build (`1.10.0` > `1.9.9`). Never compare versions in the app; trust `status`.
  - Below the minimum supported (version, build): `mandatory`.
  - Below the latest (version, build): the admin's mode, `optional` or `mandatory`.
  - Otherwise: `up_to_date`.
  - While an admin hasn't enabled a policy (the default), always `up_to_date`, with the `latest_*` fields, `download_url` and `message` set to `null`.
- `message` is in the request language: the admin's text, or a default text.

**When to call:** on every cold start, and when the app returns to the foreground after more than one hour. Run it in parallel with the session restore.

**Behaviour per `status`:**

| `status` | What the app does |
|---|---|
| `up_to_date` | Nothing. |
| `optional` | Dismissible dialog or bottom sheet: title «يتوفر تحديث جديد», body `message`, buttons «تحديث» (opens `download_url`) and «لاحقاً». Store "later" per `latest_version` in shared preferences, so the dialog is not shown again for that version. |
| `mandatory` | Full-screen **blocking** Update screen: no back, no dismiss. Shows `message` and a «تحديث الآن» button that opens `download_url`. Re-check on every resume; leave the screen only when the answer is no longer `mandatory`. |

- On a network error, 5xx or 429: do **not** block; continue as `up_to_date` and retry on the next launch.
- If `download_url` is `null`, open the app's own store page (package id / App Store id from your config).

Example: `status: mandatory` (Arabic):

Request: `GET /api/v1/customer/app-version?platform=android&version=1.9.5&build=1`

Response (200):
```json
{
  "data": {
    "status": "mandatory",
    "update_available": true,
    "mandatory": true,
    "app_type": "customer",
    "platform": "android",
    "installed_version": "1.9.5",
    "installed_build": 1,
    "latest_version": "2.3.0",
    "latest_build": 230,
    "min_supported_version": "2.0.0",
    "min_supported_build": null,
    "download_url": "https://play.google.com/store/apps/details?id=com.waffrli.customer",
    "message": "يتوفر تحديث جديد لوفرلي."
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

Example: `status: optional`. Same policy, `version=2.2.0&build=1`: identical fields except `"status": "optional"`, `"mandatory": false` and `installed_*`.

Example: `status: up_to_date`. Same policy, `version=2.3.0&build=230`:

- `"status": "up_to_date"`, `"update_available": false`, `"mandatory": false`, `"message": null`.
- `latest_*` and `download_url` are still present.
- Note that `version=2.3.0&build=1` is `optional` here, because build 1 is lower than the latest build 230.

Invalid input (fix your build if you ever see this):

Request: `GET /api/v1/customer/app-version?platform=android&version=abc`

Response (400):
```json
{ "data": null, "status": false, "error": "يجب أن يكون الإصدار بالشكل 1.4.2.", "statusCode": 400 }
```

## 2. Store lists: a new random order on every launch, stable pagination

`GET /api/v1/customer/branches?page=&per_page=&store_category_id=&search=&sort_seed=` (token required) now returns `data.sort_seed` next to `pagination`.

- The order is random per session. No store is permanently first: admin sort order, featured flags and creation dates give no priority.
- Eligibility filters are unchanged: city, active status, category and search.
- **New launch / new home session:** request page 1 **without** `sort_seed`. The server draws a new random order and returns its seed, a 12-character hex string.
- Keep that seed in memory for the session. Send it on **every following page**, on load-more, on category filter changes and on the store list screens of the same session. The same seed returns the same order, with no duplicates and no gaps across pages.
- **Pull-to-refresh on Home** starts a new session: drop the seed, request page 1 without it, keep the new seed.
- Do not persist store lists or the seed across launches, and do not sort stores in the app.
- `GET /api/v1/customer/search?q=&sort_seed=` accepts the same seed; send the session seed.
- Banners and sliders are unchanged and separate.
- Older app versions that never send a seed still page correctly: the server remembers the customer's current session seed for pages 2+.
- `sort_seed` must match `^[A-Za-z0-9_-]{1,64}$`; anything else returns 422.

Request: `GET /api/v1/customer/branches?per_page=2`

Response (200), trimmed:
```json
{
  "data": {
    "branches": [
      { "id": 8, "name": "فرع المزة", "store": { "id": 4, "name": "صيدلية الشفاء", "logo_url": null, "plus_discount_percent": null, "categories": [{ "id": 3, "name": "صيدليات" }] }, "is_open_now": true, "is_accepting_orders": true, "min_order": null, "…": "…" },
      { "id": 1, "name": "فرع المزة", "store": { "id": 1, "name": "مشاوي الشامي", "…": "…" }, "is_open_now": true, "is_accepting_orders": true, "min_order": null, "…": "…" }
    ],
    "pagination": { "current_page": 1, "per_page": 2, "total": 8, "last_page": 4 },
    "sort_seed": "b0c5385f1adf"
  },
  "status": true, "error": null, "statusCode": 200
}
```

Next page of the same session: `GET /api/v1/customer/branches?per_page=2&page=2&sort_seed=b0c5385f1adf`. The response echoes the same `sort_seed`.

## 3. Multiple support phone numbers

`GET /api/v1/customer/auth/support` (*public*, 30 requests per minute per IP)

- New field `support_phones`: the **active** support numbers in the admins' order. Each item has:
  - `phone`: E.164;
  - `label`: in the request language, or `null`;
  - `is_whatsapp`: bool;
  - `whatsapp_url`: `https://wa.me/…` or `null`.
- `support_phone` and `support_whatsapp` are kept for older apps. Ignore them when `support_phones` is non-empty.
- `support_email` and `company` are unchanged.

**UI:** a «تواصل مع الدعم» / "Contact support" section on the login and OTP screens, the help/FAQ screen and the ordering-blocked banner (§5).

- One row per number:
  - its label, if any;
  - the number, shown LTR;
  - a call button (`tel:`);
  - a WhatsApp button only when `whatsapp_url` is set. Open it with `url_launcher` in external mode, and only if the host is `wa.me`.
- A `mailto:` row when `support_email` is set.
- Hide the section when there is no number and no e-mail.

Request: `GET /api/v1/customer/auth/support` (`Accept-Language: ar`)

Response (200):
```json
{
  "data": {
    "support_phone": "+963900550190",
    "support_whatsapp": "+963900550191",
    "otp_assistance_enabled": false,
    "support_email": null,
    "company": { "head_office_location": null, "commercial_registration_details": null },
    "support_phones": [
      { "phone": "+963944111222", "label": "خدمة العملاء", "is_whatsapp": true, "whatsapp_url": "https://wa.me/963944111222" },
      { "phone": "+963112223333", "label": null, "is_whatsapp": false, "whatsapp_url": null }
    ]
  },
  "status": true, "error": null, "statusCode": 200
}
```

## 4. New order status `driver_arrived` («وصل السائق») and its notification

**Status flow:** `pending → accepted → assigned → picked_up → driver_arrived → delivered`; `cancelled` is possible from every non-final status.

- `picked_up → delivered` without the arrival remains valid, because older driver apps never send it. **Never require the arrival step.**
- Map `driver_arrived` everywhere a status is used:
  - enums and parsers: an unknown status must not crash; render its `status_label`;
  - chips and badges, in the same colour family as "on the way";
  - the "current orders" filter: it is an active status;
  - the tracking timeline: a new step between «مع المندوب» (`picked_up`) and «تم التوصيل»;
  - order details;
  - history: `status_history` items have `to: "driver_arrived"`.
- `GET /api/v1/customer/orders/{id}` adds `data.driver_arrived_at` (ISO-8601 or `null`).
- The order stays active:
  - keep the live map, the realtime subscription and the polling;
  - `realtime_channel` stays `order.{id}`;
  - keep using `can_request_cancellation` from the API.
- **Texts:**
  - status: ar «وصل السائق», en "Driver Arrived";
  - timeline body: ar «وصل السائق إلى موقعك، يرجى الاستعداد لاستلام طلبك.», en "Your driver has arrived at your location. Please get ready to receive your order.".

**Notification (sent once per arrival).** A retry by the driver sends nothing again.

- **Push (FCM):**
  - title «وصل السائق» / "Driver Arrived";
  - body «وصل السائق إلى موقعك، يرجى الاستعداد لاستلام طلبك.» / the English text above;
  - the text is in the customer's saved language;
  - data: `event = "order.driver_arrived"`, `notification_id`, `order_id`, `order_number`, all strings.
- **Realtime (Reverb / Pusher protocol):**
  - `private-order.{id}` receives event `order.status_changed` with `{order_id, order_number, from: "picked_up", status: "driver_arrived", …}`;
  - `private-user.{id}` receives the stored notification as event `notification.created` with `{event: "order.driver_arrived", title, message, order_id, order_number}`.
- **Stored:** `GET /api/v1/customer/notifications` lists it with `event: "order.driver_arrived"` and `references.order_id`.
- Tapping the push or the in-app notification opens the order tracking screen.
- Deduplicate on `notification_id`, because push and realtime can both arrive.

## 5. Ordering blocked by an admin

An admin can block a customer from placing **new** orders, by account or by phone number.

- A blocked customer can still log in, browse, see orders and track them. Existing orders are not cancelled.
- Only checkout is refused:

Request: `POST /api/v1/customer/carts/{cart}/checkout` (header `Idempotency-Key: <uuid>`, as today)

Response (403):
```json
{ "data": null, "status": false, "error": "لا يمكن لحسابك إنشاء طلبات جديدة حالياً. يرجى التواصل مع خدمة العملاء.", "statusCode": 403 }
```
English text: "Your account cannot place new orders at the moment. Please contact customer support."

`GET /api/v1/customer/me` has a new field `data.user.can_place_orders` (bool):

Response (200), trimmed:
```json
{
  "data": { "user": { "id": 6, "first_name": "Omar", "phone": "+963900550106", "account_status": "active", "can_place_orders": false, "…": "…" } },
  "status": true, "error": null, "statusCode": 200
}
```

- **When `can_place_orders` is false:**
  - show a non-dismissable banner on the cart and checkout screens, with the support section of §3;
  - disable "Place order";
  - keep the cart.
- **Always handle the 403 on checkout:** the block can start between loading the profile and checking out.
  - Show `error` and keep the cart.
  - Re-read `me`.
  - Do not log the user out.
- Unblocking takes effect immediately. Re-read `me` on app resume and when the cart opens.

## 6. Syrian mobile numbers only (login, registration, OTP, recovery)

These endpoints accept **Syrian mobile numbers only**: `POST /api/v1/customer/auth/otp/request`, `POST …/auth/otp/verify`, `POST …/auth/recovery/request` and `POST …/auth/recovery/verify`.

- Accepted spellings: `09XXXXXXXX`, `9XXXXXXXX`, `+9639XXXXXXXX`, `009639XXXXXXXX`, `9639XXXXXXXX`. Spaces, dashes and Arabic-Indic digits are allowed.
- The server normalizes every spelling to `+9639XXXXXXXX`; one account per canonical number.
- A landline (`011…`), a foreign number, a wrong length, or `country_code` other than `963` returns **400 before any OTP is generated or sent**.

**What the app does:**

- Remove the country picker. Show a fixed `+963` prefix (LTR) and the hint `09xx xxx xxx`.
- Validate locally before calling the API:
  1. convert Arabic-Indic digits (`٠-٩`, `۰-۹`) to Latin;
  2. remove spaces, dashes, dots and parentheses;
  3. match `^(?:\+963|00963|963|0)?(9\d{8})$` and build `+963` + group 1;
  4. otherwise show `phoneSyrianOnly` (§7).
- Send the normalized `+9639XXXXXXXX` and keep it for the OTP screen, resend and recovery. Show the server `error` on a 400.

Request: `POST /api/v1/customer/auth/otp/request`
```json
{ "phone": "+12025550123" }
```
Response (400):
```json
{ "data": null, "status": false, "error": "رقم الهاتف غير مقبول: أدخل رقم موبايل سوري (09XXXXXXXX أو ‎+9639XXXXXXXX). لا تُقبل الأرقام الأرضية أو أرقام الدول الأخرى.", "statusCode": 400 }
```
English `error`: "This phone number is not accepted: enter a Syrian mobile number (09XXXXXXXX or +9639XXXXXXXX). Landlines and numbers from other countries are not accepted."

Request: `POST /api/v1/customer/auth/otp/request`
```json
{ "phone": "0991234567" }
```
Response (200):
```json
{ "data": { "message": "تم إرسال رمز التحقق.", "channel": "sms", "expires_in": 600, "resend_in": 60, "resend_in_source": "resend_cooldown" }, "status": true, "error": null, "statusCode": 200 }
```

## 7. Translations to add (ar / en)

| key | ar | en |
|---|---|---|
| statusDriverArrived | وصل السائق | Driver Arrived |
| stepDriverArrivedBody | وصل السائق إلى موقعك، يرجى الاستعداد لاستلام طلبك. | Your driver has arrived at your location. Please get ready to receive your order. |
| phoneSyrianOnly | أدخل رقم موبايل سوري (09XXXXXXXX). لا تُقبل الأرقام الأرضية أو أرقام الدول الأخرى. | Enter a Syrian mobile number (09XXXXXXXX). Landlines and numbers from other countries are not accepted. |
| supportContactsTitle | تواصل مع الدعم | Contact support |
| supportWhatsapp | واتساب | WhatsApp |
| updateAvailableTitle | يتوفر تحديث جديد | Update available |
| updateRequiredTitle | التحديث مطلوب | Update required |
| updateNow | تحديث الآن | Update now |
| updateLater | لاحقاً | Later |
| orderingBlockedTitle | الطلب غير متاح لحسابك | Ordering unavailable |

The WAFFRLI website already uses the first five keys with these exact texts. Prefer the server's `message`, `error` and `status_label` texts when present.

## 8. Screens to build or change

1. Update screen (mandatory) and update dialog (optional).
2. Home and store lists: the session seed, pull-to-refresh as a new session, no persisted order.
3. Login / OTP: fixed `+963`, local validation, support section.
4. Help / FAQ: support section.
5. Order tracking, details and list: the `driver_arrived` step, chip, filter and `driver_arrived_at`.
6. Notifications: `order.driver_arrived` routing and deduplication.
7. Cart and checkout: the blocked banner and 403 handling.

## 9. Compatibility requirements

- Parse every new field as optional, with safe defaults when absent: `sort_seed`, `support_phones`, `can_place_orders`, `driver_arrived_at`.
- Unknown order statuses render with `status_label` and never crash.
- The version check never blocks the app when it fails.

## 10. Verification scenarios (write these as tests and run them on staging)

1. **Version check:**
   - `up_to_date`: nothing shown;
   - `optional`: dialog, then "Later", then not shown again on the next launch;
   - `mandatory`: the screen cannot be dismissed and opens the store;
   - network failure or 429: the app opens normally.
2. **Store seed:**
   - page 1 without a seed returns one; pages 2–N send it, with no duplicate ids;
   - pull-to-refresh returns a new seed and a different order;
   - relaunching gives a new order.
3. **Support:** two numbers, one with WhatsApp: two rows and one WhatsApp button; an empty list hides the section.
4. **`driver_arrived`:**
   - timeline, chip and filter;
   - one push opens tracking;
   - push + realtime with the same `notification_id` show once;
   - an order delivered directly from `picked_up` still renders correctly.
5. **Blocked:**
   - `can_place_orders: false` shows the banner and disables Place order;
   - a 403 on checkout keeps the cart and shows the message;
   - after unblocking, resuming the app restores ordering.
6. **Phone:**
   - `0991234567`, `+963 99 123 4567` and `٠٩٩١٢٣٤٥٦٧` are accepted and sent as `+963991234567`;
   - `0112345678`, `+44…` and `099123456` are rejected locally;
   - a server 400 is shown.
7. **RTL and LTR:** screenshots of every new or changed screen.
