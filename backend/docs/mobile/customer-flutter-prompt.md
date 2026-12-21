# Prompt A — WAFFRLI customer Flutter app (2026-12-20 backend release)

> Copy everything below into the customer app's coding assistant. It describes
> backend changes that are **already live in the API** (Laravel, branch merged
> into `main` with PR "WAFFRLI production features"). The examples are real
> responses captured from the implementation on the demo dataset (tokens and
> some long objects shortened). Do not invent fields that are not listed here.

---

You are working on the WAFFRLI **customer** Flutter app (Arabic RTL first,
English LTR). The backend added the features below. Implement them end to end
(API layer, models, state, UI, translations, tests), keep every existing flow
working, and stay backward compatible: every new response field is additive
and older app versions keep working.

## 0. Common rules

* Base URL: `{API_BASE}/api/v1/customer/…`. Envelope on every response:
  `{"data": …, "status": bool, "error": string|null, "statusCode": int}`.
* Send `Accept-Language: ar|en` (the app language): every message, label and
  error text comes back in that language; show `error` as is.
* Auth: `Authorization: Bearer <token>` (Sanctum) except the public endpoints
  below. Error codes used here: 400 validation (FormRequest), 401 token, 403
  forbidden / ordering blocked, 404, 409 business conflict, 422 validation on
  some customer endpoints, 429 throttled (respect `Retry-After`).

## 1. App version check (new screen + startup check)

`GET /api/v1/customer/app-version?platform=android|ios&version=<semver>&build=<int>`
— public (no token), throttled 60/min/IP, **advisory**: no other endpoint is
ever refused because of the app version, so login and OTP must keep working.

Call it on every cold start (and when the app returns to the foreground after
> 1 hour), before or in parallel with the session restore. Use the package
version (`package_info_plus`: `version` = "2.2.0", `buildNumber` = "220").

| `status` | UI |
|---|---|
| `up_to_date` | nothing |
| `optional` | dismissible dialog/bottom sheet: `message`, buttons «تحديث» (open `download_url`) and «لاحقاً»; remember "later" for this `latest_version` (shared preferences) so it is not shown on every launch |
| `mandatory` | full-screen blocking update screen (no back, no dismiss): `message`, button «تحديث الآن» opens `download_url`; re-check when the app resumes |

If the call fails (network, 5xx, 429), do **not** block the user: continue as
`up_to_date` and retry on the next launch. If `download_url` is null, open the
store page of the app (Play Store / App Store id from your config). Fields:
`status, update_available, mandatory, app_type, platform, installed_version,
installed_build, latest_version, latest_build, min_supported_version,
min_supported_build, download_url, message`. Never compare versions in the app
to decide; trust `status` (the server compares numerically, 1.10.0 > 1.9.9).

Mandatory example (Arabic):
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

Optional example:
Request: `GET /api/v1/customer/app-version?platform=android&version=2.2.0&build=1`

Response (200):
```json
{
  "data": {
    "status": "optional",
    "update_available": true,
    "mandatory": false,
    "app_type": "customer",
    "platform": "android",
    "installed_version": "2.2.0",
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

Up to date:
Request: `GET /api/v1/customer/app-version?platform=android&version=2.3.0&build=1`

Response (200):
```json
{
  "data": {
    "status": "optional",
    "update_available": true,
    "mandatory": false,
    "app_type": "customer",
    "platform": "android",
    "installed_version": "2.3.0",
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

Invalid version (fix your build if you ever see this):
Request: `GET /api/v1/customer/app-version?platform=android&version=abc`

Response (400):
```json
{
  "data": null,
  "status": false,
  "error": "يجب أن يكون الإصدار بالشكل 1.4.2.",
  "statusCode": 400
}
```


## 2. Store list: new random order every launch

`GET /api/v1/customer/branches?page=&per_page=&store_category_id=&search=&sort_seed=`
now returns `data.sort_seed` (string) next to `pagination`.

* On a new app launch / new home session: request page 1 **without**
  `sort_seed`. The server draws a new random order and returns its seed.
* Keep that seed in memory for the session and send it on **every following
  page** and on pull-to-load-more, category filter changes and the store list
  screens of the same session, so pagination has no duplicates and no gaps.
* Pull-to-refresh on Home = a new session: drop the seed, request page 1
  without it, store the new one.
* Do not cache store lists across launches (no persisted order). Do not sort
  stores client side. Search (`GET search?q=&sort_seed=`) also accepts the
  seed; send the same one. Banners/sliders are unchanged and separate.
* Older app versions (no seed) still work: the server remembers the
  customer's current session seed for pages 2+.

Request: `GET /api/v1/customer/branches?per_page=2`

Response (200):
```json
{
  "data": {
    "branches": [
      {
        "id": 8,
        "name": "فرع المزة",
        "address": "فرع المزة، دمشق",
        "lat": 33.508,
        "lng": 36.255,
        "store": {
          "id": 4,
          "name": "صيدلية الشفاء",
          "logo_url": null,
          "plus_discount_percent": null,
          "categories": [
            {
              "id": 3,
              "name": "صيدليات"
            }
          ]
        },
        "is_open_now": true,
        "is_accepting_orders": true,
        "min_order": null
      },
      {
        "id": 1,
        "name": "فرع المزة",
        "address": "فرع المزة، دمشق",
        "lat": 33.505,
        "lng": 36.245,
        "store": {
          "id": 1,
          "name": "مشاوي الشامي",
          "logo_url": null,
          "plus_discount_percent": null,
          "categories": [
            {
              "id": 1,
              "name": "مطاعم"
            }
          ]
        },
        "is_open_now": true,
        "is_accepting_orders": true,
        "min_order": null
      }
    ],
    "pagination": {
      "current_page": 1,
      "per_page": 2,
      "total": 8,
      "last_page": 4
    },
    "sort_seed": "b0c5385f1adf"
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

Next page with the same seed:
``GET /api/v1/customer/branches?per_page=2&page=2&sort_seed=3a854f4dd11d``

## 3. Support numbers (login / OTP / help screens)

`GET /api/v1/customer/auth/support` (public) adds `support_phones`, the list
of **active** support numbers in the admins' order:
`[{phone (E.164), label (in the request language, or null), is_whatsapp,
whatsapp_url ("https://wa.me/…" or null)}]`. `support_phone` and
`support_whatsapp` are kept for compatibility (do not use them when
`support_phones` is non-empty).

UI: a "تواصل مع الدعم / Contact support" section (OTP screen, login screen,
help/FAQ, blocked-ordering message): one row per number with its label (if
any), a call button (`tel:`), and a WhatsApp button only when `whatsapp_url`
is set (open it with `url_launcher` in external mode; open only `https://wa.me`
URLs). Show `support_email` as a `mailto:` row when set. Hide the section when
the list is empty and no email is set.

Request: `GET /api/v1/customer/auth/support`

Response (200):
```json
{
  "data": {
    "support_phone": "+963900550190",
    "support_whatsapp": "+963900550191",
    "otp_assistance_enabled": false,
    "support_email": null,
    "company": {
      "head_office_location": null,
      "commercial_registration_details": null
    },
    "support_phones": [
      {
        "phone": "+963944111222",
        "label": "خدمة العملاء",
        "is_whatsapp": true,
        "whatsapp_url": "https://wa.me/963944111222"
      },
      {
        "phone": "+963112223333",
        "label": null,
        "is_whatsapp": false,
        "whatsapp_url": null
      }
    ]
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```


## 4. New order status `driver_arrived` («وصل السائق»)

Statuses: `pending → accepted → assigned → picked_up → driver_arrived →
delivered` (+ `cancelled`). `picked_up → delivered` without the arrival
remains possible (older driver apps), so never require the arrival step.

* Add `driver_arrived` everywhere a status is mapped: enums/parsers
  (unknown statuses must not crash: fall back to `status_label`), badges and
  chips (same colour family as on-the-way), order list filters (active),
  tracking timeline (new step between "with the driver" and "delivered"),
  order details, history (`status_history` has `to: "driver_arrived"`).
* Order detail adds `driver_arrived_at` (ISO-8601 or null).
* Labels: ar «وصل السائق», en "Driver Arrived". Timeline body: ar «وصل السائق
  إلى موقعك، يرجى الاستعداد لاستلام طلبك.», en "Your driver has arrived at
  your location. Please get ready to receive your order."
* The order is still "active": keep the live map, the realtime subscription
  (`private-order.{id}`) and polling, cancellation-request rules as for
  `picked_up` (`can_request_cancellation` from the API).

### Push / realtime

The customer receives one notification when the driver arrives:
* FCM data: `event = "order.driver_arrived"`, `order_id`, `order_number`,
  `notification_id`; title «وصل السائق» / "Driver Arrived"; body «وصل السائق
  إلى موقعك، يرجى الاستعداد لاستلام طلبك.».
* Realtime: the existing status-changed event on `private-order.{id}` with
  status `driver_arrived` and the stored notification in
  `GET notifications` (`type` contains `order.driver_arrived`).
* Tapping the notification opens the order tracking screen. Deduplicate by
  `notification_id` (push + realtime may both arrive); the server never sends
  it twice for the same arrival.

## 5. Ordering blocked by an admin

A blocked customer can still log in, browse, see orders and track them, but
**checkout** answers 403:
Request: `POST /api/v1/customer/carts/{cart}/checkout` (header `Idempotency-Key: <uuid>`)

Response (403):
```json
{
  "data": null,
  "status": false,
  "error": "لا يمكن لحسابك إنشاء طلبات جديدة حالياً. يرجى التواصل مع خدمة العملاء.",
  "statusCode": 403
}
```
(English: "Your account cannot place new orders at the moment. Please contact customer support.")

`GET /api/v1/customer/me` → `data.user.can_place_orders` (bool, additive):
Request: `GET /api/v1/customer/me`

Response (200):
```json
{
  "data": {
    "user": {
      "id": 6,
      "first_name": "Omar",
      "phone": "+963900550106",
      "account_status": "active",
      "can_place_orders": false
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

* When `can_place_orders` is false: show a non-dismissable banner on cart and
  checkout («لا يمكن لحسابك إنشاء طلبات جديدة حالياً…» from the API error, or
  your own copy) with the support contacts of section 3, and disable the
  "Place order" button. Still handle the 403 on checkout (the block can start
  between the profile load and checkout): show `error`, keep the cart, refresh
  `me`.
* Do not log the user out; existing orders are not cancelled. Unblocking is
  immediate: re-read `me` on app resume and on cart open.

## 6. Syrian mobile numbers only (login, register, OTP, recovery)

All phone endpoints (`auth/otp/request`, `auth/otp/verify`,
`auth/recovery/request`, `auth/recovery/verify`) accept **Syrian mobile
numbers only**: `09XXXXXXXX`, `9XXXXXXXX`, `+9639XXXXXXXX`, `009639XXXXXXXX`
(spaces/dashes/Arabic-Indic digits allowed). The server normalizes to
`+9639XXXXXXXX`; a landline (`011…`), a foreign number or `country_code` ≠ 963
→ 400 **before any OTP is sent**.

* Remove the country picker; show a fixed `+963` prefix (LTR) and the hint
  `09xx xxx xxx`.
* Validate locally with the same rule before calling the API:
  normalize (Arabic-Indic → Latin, strip spaces/dashes/parentheses), accept
  `^(?:\+963|00963|963|0)?(9\d{8})$` → `+963$1`; otherwise show «أدخل رقم
  موبايل سوري (09XXXXXXXX). لا تُقبل الأرقام الأرضية أو أرقام الدول الأخرى.» /
  "Enter a Syrian mobile number (09XXXXXXXX). Landlines and numbers from other
  countries are not accepted."
* Always send the normalized `+9639XXXXXXXX` (store it for the OTP screen and
  resend). Show the server `error` for a 400.

Request: `POST /api/v1/customer/auth/otp/request`

Body:
```json
{
  "phone": "+12025550123"
}
```

Response (400):
```json
{
  "data": null,
  "status": false,
  "error": "رقم الهاتف غير مقبول: أدخل رقم موبايل سوري (09XXXXXXXX أو ‎+9639XXXXXXXX). لا تُقبل الأرقام الأرضية أو أرقام الدول الأخرى.",
  "statusCode": 400
}
```

Request: `POST /api/v1/customer/auth/otp/request`

Body:
```json
{
  "phone": "0991234567"
}
```

Response (200):
```json
{
  "data": {
    "message": "تم إرسال رمز التحقق.",
    "channel": "sms",
    "expires_in": 600,
    "resend_in": 60,
    "resend_in_source": "resend_cooldown"
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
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

(The website already uses the first five keys with these exact texts.)

## 8. Backward compatibility and tests

* Every new field is optional in parsing (`sort_seed`, `support_phones`,
  `can_place_orders`, `driver_arrived_at`): default safely when absent.
* Unknown order statuses must render with `status_label` and never crash.
* Widget/unit tests: version-check states (up/optional/mandatory/failure →
  not blocking), seed kept across pages and reset on refresh, support list
  rendering (with/without WhatsApp), `driver_arrived` in timeline and chips,
  push deduplication, blocked checkout (403 + banner), Syrian phone
  validation (accept/reject table above), RTL/LTR golden screenshots of the
  new screens.
