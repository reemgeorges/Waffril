# Prompt B — WAFFRLI driver Flutter app (2026-12-20 backend release)

> Copy everything below into the driver app's coding assistant. It describes
> backend changes that are **already live in the API** (Laravel, merged into
> `main`). Examples are real responses captured from the implementation on
> the demo dataset (tokens shortened, long objects trimmed). Do not invent
> fields that are not listed here.

---

You are working on the WAFFRLI **driver** Flutter app (Arabic RTL first,
English LTR). Implement the features below end to end (API layer, models,
state, background location, UI, translations, tests) while keeping the
existing order flow working. Every change on the server is additive.

## 0. Common rules

* Base URL `{API_BASE}/api/v1/driver/…`, envelope `{data, status, error,
  statusCode}`, `Accept-Language: ar|en`, `Authorization: Bearer <driver
  token>` (except `login` and `app-version`). Show `error` as is.
* Codes: 400 validation, 401 token, 403 inactive, 404 not yours / missing,
  409 business conflict (wrong state), 422 invalid transition or "not at the
  office yet", 429 throttled (respect `Retry-After`).
* Every state-changing call is safe to retry (idempotent on the server or
  answered with 409/422 that you can reconcile by re-reading `GET trip` /
  `GET orders/active`).

## 1. App version check

`GET /api/v1/driver/app-version?platform=android|ios&version=<semver>&build=<int>`
— public, advisory, same contract as the customer app: `status` =
`up_to_date | optional | mandatory`, `latest_version`, `latest_build`,
`min_supported_version`, `min_supported_build`, `download_url`, `message`.
Optional → dismissible dialog (remember "later" per version); mandatory →
blocking full-screen update screen. A failed check never blocks login.
Do **not** block an in-progress delivery: if a mandatory update arrives while
the driver has an active trip, show a persistent banner and block only the
start of new work (do not hide active orders).

## 2. Login: Syrian mobile numbers only

`POST /api/v1/driver/login {phone, password, device_name?}`: the phone must be
a Syrian mobile (`09XXXXXXXX`, `+9639XXXXXXXX`, `009639…`); the server
normalizes it to `+9639XXXXXXXX`. Foreign numbers/landlines → 400. Show a fixed
`+963` prefix, validate locally with
`^(?:\+963|00963|963|0)?(9\d{8})$` → `+963$1`, and send the normalized value.

Request: `POST /api/v1/driver/login`

Body:
```json
{
  "phone": "0900550203",
  "password": "••••••"
}
```

Response (200):
```json
{
  "data": {
    "token": "<driver token>",
    "token_type": "Bearer",
    "driver": {
      "id": 3,
      "name": "Fadi Driver",
      "phone": "+963900550203"
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

Request: `POST /api/v1/driver/login`

Body:
```json
{
  "phone": "+447700900123",
  "password": "••••"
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


## 3. New order status `driver_arrived` («وصل السائق»)

Flow per order: `assigned → (pickup) picked_up → (arrived) driver_arrived →
(deliver) delivered`. New endpoint:

`POST /api/v1/driver/orders/{order}/arrived` (no body) — only the assigned
driver (others 404); before pickup 422; a retry returns 200 with the same order
and **does not notify the customer again**; no money moves. The customer gets
one push «وصل السائق».

* Show a «وصلت» / "I've arrived" button when `allowed_actions` contains
  `arrived` (after pickup). After it, `allowed_actions` = `["deliver",
  "report_problem"]`.
* `deliver` stays allowed from `picked_up` too, so the arrival step is
  recommended but not mandatory (keep the flow working if the call fails
  offline: queue it, see §8).
* Order payloads have `timestamps.driver_arrived_at`; map the status
  everywhere (lists, details, history, chips, filters). Unknown statuses must
  render with `status_label`.

Request: `POST /api/v1/driver/orders/33/arrived`

Response (200):
```json
{
  "data": {
    "message": "تم تسجيل الوصول وإبلاغ العميل.",
    "order": {
      "id": 33,
      "order_number": "DEMO-0033",
      "status": "driver_arrived",
      "status_label": "وصل السائق",
      "allowed_actions": [
        "deliver",
        "report_problem"
      ]
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```


## 4. Multiple simultaneous orders

Admins can now assign several orders to the same driver at the same time
(and automatic offers may reach a driver who is already delivering).

* `GET orders/active` can return several orders; never assume one. The home
  screen shows all active orders, the **current destination** first (see the
  trip below), each with its own status, actions and timeline.
* Each order is picked up / marked arrived / delivered independently, in any
  order the driver chooses. Delivering one order never ends the others or
  the trip.
* New `driver.order_assigned` pushes may arrive during a delivery: add the
  order to the list without interrupting navigation (snackbar + badge).

## 5. Trips, office return and earnings

A **trip** starts with the first order assigned to the driver (from the office,
or from the driver's recorded location when not at the office) and groups
every order carried until the driver returns to the office or ends the trip.

### Endpoints

| Method | Path | Purpose |
|---|---|---|
| GET | `/trip` | current open trip or `null` |
| GET | `/trips?per_page=&page=` | completed trips (newest first) with distances and earnings |
| POST | `/trip/return` | «العودة إلى المكتب»: start the return (only when no order is open) |
| POST | `/trip/finish` | «إنهاء الرحلة دون العودة»: end here; optional fix body |
| POST | `/trip/arrived-office` | confirm arrival at the office; optional fix body |
| GET | `/trip/route` | route to the current destination (query fix optional) |

Optional fix (body for POST, query for GET): `lat`, `lng`, `accuracy_m`,
`recorded_at` (ISO-8601), `is_mocked`.

### Trip object

`id, status (active|returning|completed|cancelled), phase, phase_label,
started_at, start {source: office|recorded_location|unknown, lat, lng},
office {name, lat, lng}|null, return {required, requested_by_admin_at,
started_at, returned_at}, current_destination {kind: store|customer|office,
order_id, lat, lng}|null, orders [{order_id, order_number, sequence, status,
status_label, outcome: null|delivered|cancelled|reassigned, attached_at,
picked_up_at, arrived_at, delivered_at}], distances {actual_m, actual_kind:
"gps_validated", return_actual_m, estimated_m, estimated_kind:
road_estimate|approximate_estimate|null, return_estimated_m, payable_m,
payable_basis: actual|estimated|none}, earnings {currency, amount,
adjustment, total, settlement_status, settlement_status_label}|null,
completion: null|returned_to_office|ended_without_return|closed_by_admin|auto_closed|no_orders,
completed_at, allowed_actions`.

`phase` drives the UI:

| phase | UI |
|---|---|
| `delivering` | active orders; navigate to `current_destination` |
| `awaiting_return_decision` | no open order: show two buttons from `allowed_actions`: «العودة إلى المكتب» (`return_to_office`) and «إنهاء الرحلة دون العودة» (`finish_without_return`, absent when `return.required`) |
| `returning` | "Returning to office": navigation to the office, button «وصلت إلى المكتب» (`arrived_at_office`) |
| `completed` | summary (distances, earnings if not null) |

Multiple orders on board (real example):
Request: `GET /api/v1/driver/trip`

Response (200):
```json
{
  "data": {
    "trip": {
      "id": 21,
      "status": "active",
      "phase": "delivering",
      "phase_label": "قيد التوصيل",
      "started_at": "2026-12-20T18:20:00+00:00",
      "start": {
        "source": "unknown",
        "lat": null,
        "lng": null
      },
      "office": null,
      "return": {
        "required": false,
        "requested_by_admin_at": null,
        "started_at": null,
        "returned_at": null
      },
      "current_destination": {
        "kind": "customer",
        "order_id": 34,
        "lat": 33.518,
        "lng": 36.286
      },
      "orders": [
        {
          "order_id": 34,
          "order_number": "DEMO-0034",
          "sequence": 1,
          "status": "picked_up",
          "status_label": "تم الاستلام من الفرع",
          "outcome": null,
          "attached_at": "2026-12-20T18:20:00+00:00",
          "picked_up_at": "2026-12-20T18:32:00+00:00",
          "arrived_at": null,
          "delivered_at": null
        },
        {
          "order_id": 36,
          "order_number": "DEMO-0036",
          "sequence": 2,
          "status": "driver_arrived",
          "status_label": "وصل السائق",
          "outcome": null,
          "attached_at": "2026-12-20T18:41:00+00:00",
          "picked_up_at": "2026-12-20T18:50:00+00:00",
          "arrived_at": "2026-12-20T18:59:00+00:00",
          "delivered_at": null
        }
      ],
      "distances": {
        "actual_m": 0,
        "actual_kind": "gps_validated",
        "return_actual_m": 0,
        "estimated_m": null,
        "estimated_kind": null,
        "return_estimated_m": null,
        "payable_m": null,
        "payable_basis": null
      },
      "earnings": null,
      "completion": null,
      "completed_at": null,
      "allowed_actions": []
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

After the last delivery (awaiting decision):
Request: `GET /api/v1/driver/trip`

Response (200):
```json
{
  "data": {
    "trip": {
      "id": 20,
      "status": "active",
      "phase": "awaiting_return_decision",
      "phase_label": "بانتظار قرار العودة",
      "started_at": "2026-12-20T18:35:00+00:00",
      "start": {
        "source": "unknown",
        "lat": null,
        "lng": null
      },
      "office": null,
      "return": {
        "required": false,
        "requested_by_admin_at": null,
        "started_at": null,
        "returned_at": null
      },
      "current_destination": null,
      "orders": [
        {
          "order_id": 33,
          "order_number": "DEMO-0033",
          "sequence": 1,
          "status": "delivered",
          "status_label": "تم التوصيل",
          "outcome": "delivered",
          "attached_at": "2026-12-20T18:35:00+00:00",
          "picked_up_at": "2026-12-20T18:52:00+00:00",
          "arrived_at": "2026-12-20T19:02:23+00:00",
          "delivered_at": "2026-12-20T19:02:23+00:00"
        }
      ],
      "distances": {
        "actual_m": 0,
        "actual_kind": "gps_validated",
        "return_actual_m": 0,
        "estimated_m": null,
        "estimated_kind": null,
        "return_estimated_m": null,
        "payable_m": null,
        "payable_basis": null
      },
      "earnings": null,
      "completion": null,
      "completed_at": null,
      "allowed_actions": [
        "return_to_office",
        "finish_without_return"
      ]
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

Return refused while an order is open (409):
Request: `POST /api/v1/driver/trip/return`

Response (409):
```json
{
  "data": null,
  "status": false,
  "error": "أنهِ الطلبات المفتوحة أو سلّمها أولاً.",
  "statusCode": 409
}
```

Start the return:
Request: `POST /api/v1/driver/trip/return`

Response (200):
```json
{
  "data": {
    "message": "بدأت العودة إلى المكتب.",
    "trip": {
      "id": 20,
      "status": "returning",
      "phase": "returning",
      "phase_label": "في طريق العودة إلى المكتب",
      "started_at": "2026-12-20T18:35:00+00:00",
      "start": {
        "source": "unknown",
        "lat": null,
        "lng": null
      },
      "office": {
        "name": "المكتب الرئيسي",
        "lat": 33.5138,
        "lng": 36.2765
      },
      "return": {
        "required": false,
        "requested_by_admin_at": null,
        "started_at": "2026-12-20T19:02:23+00:00",
        "returned_at": null
      },
      "current_destination": {
        "kind": "office",
        "order_id": null,
        "lat": 33.5138,
        "lng": 36.2765
      },
      "orders": [
        {
          "order_id": 33,
          "order_number": "DEMO-0033",
          "sequence": 1,
          "status": "delivered",
          "status_label": "تم التوصيل",
          "outcome": "delivered",
          "attached_at": "2026-12-20T18:35:00+00:00",
          "picked_up_at": "2026-12-20T18:52:00+00:00",
          "arrived_at": "2026-12-20T19:02:23+00:00",
          "delivered_at": "2026-12-20T19:02:23+00:00"
        }
      ],
      "distances": {
        "actual_m": 0,
        "actual_kind": "gps_validated",
        "return_actual_m": 0,
        "estimated_m": null,
        "estimated_kind": null,
        "return_estimated_m": null,
        "payable_m": null,
        "payable_basis": null
      },
      "earnings": null,
      "completion": null,
      "completed_at": null,
      "allowed_actions": [
        "arrived_at_office"
      ]
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

Route to the office (no recent fix → `available: false` with a reason; never
draw a straight line as a road):
Request: `GET /api/v1/driver/trip/route`

Response (200):
```json
{
  "data": {
    "route": {
      "trip_id": 20,
      "order_id": null,
      "order_status": null,
      "leg": "to_office",
      "destination": {
        "lat": 33.5138,
        "lng": 36.2765,
        "kind": "office"
      },
      "origin": null,
      "eta_kind": "estimated_without_traffic",
      "computed_at": "2026-12-20T19:02:23+00:00",
      "available": false,
      "reason": "no_recent_fix",
      "source": null,
      "distance_m": null,
      "duration_s": null,
      "eta_at": null,
      "straight_line_distance_m": null,
      "geometry": null,
      "annotations": null,
      "steps": []
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

Arrival too far from the office (422, includes the distance):
Request: `POST /api/v1/driver/trip/arrived-office`

Body:
```json
{
  "lat": 33.53,
  "lng": 36.2765,
  "accuracy_m": 8,
  "recorded_at": "2026-12-20T19:02:23+00:00"
}
```

Response (422):
```json
{
  "data": null,
  "status": false,
  "error": "أنت على بعد 1801 م تقريباً من المكتب. أكّد عند الوصول.",
  "statusCode": 422
}
```

Arrival confirmed (trip completed, earnings computed because the admins
enabled driver pay; `payable_basis: estimated` here because the demo trip has
no GPS samples):
Request: `POST /api/v1/driver/trip/arrived-office`

Body:
```json
{
  "lat": 33.5139,
  "lng": 36.2766,
  "accuracy_m": 8,
  "recorded_at": "2026-12-20T19:02:23+00:00"
}
```

Response (200):
```json
{
  "data": {
    "message": "تم تأكيد الوصول إلى المكتب. اكتملت الرحلة.",
    "trip": {
      "id": 20,
      "status": "completed",
      "phase": "completed",
      "phase_label": "مكتملة",
      "started_at": "2026-12-20T18:35:00+00:00",
      "start": {
        "source": "unknown",
        "lat": null,
        "lng": null
      },
      "office": {
        "name": "المكتب الرئيسي",
        "lat": 33.5138,
        "lng": 36.2765
      },
      "return": {
        "required": false,
        "requested_by_admin_at": null,
        "started_at": "2026-12-20T19:02:23+00:00",
        "returned_at": "2026-12-20T19:02:23+00:00"
      },
      "current_destination": null,
      "orders": [
        {
          "order_id": 33,
          "order_number": "DEMO-0033",
          "sequence": 1,
          "status": "delivered",
          "status_label": "تم التوصيل",
          "outcome": "delivered",
          "attached_at": "2026-12-20T18:35:00+00:00",
          "picked_up_at": "2026-12-20T18:52:00+00:00",
          "arrived_at": "2026-12-20T19:02:23+00:00",
          "delivered_at": "2026-12-20T19:02:23+00:00"
        }
      ],
      "distances": {
        "actual_m": 0,
        "actual_kind": "gps_validated",
        "return_actual_m": 0,
        "estimated_m": 6676,
        "estimated_kind": "approximate_estimate",
        "return_estimated_m": 1275,
        "payable_m": 5401,
        "payable_basis": "estimated"
      },
      "earnings": {
        "currency": {
          "code": "USD",
          "symbol": "$",
          "decimals": 2,
          "denomination": null
        },
        "amount": "4.45",
        "adjustment": "0.00",
        "total": "4.45",
        "settlement_status": "pending_review",
        "settlement_status_label": "بانتظار المراجعة"
      },
      "completion": "returned_to_office",
      "completed_at": "2026-12-20T19:02:23+00:00",
      "allowed_actions": []
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

Ending the trip without returning:
Request: `POST /api/v1/driver/trip/finish`

Body:
```json
{
  "lat": 33.52,
  "lng": 36.29,
  "accuracy_m": 10,
  "recorded_at": "2026-12-20T19:02:23+00:00"
}
```

Response (200):
```json
{
  "data": {
    "message": "انتهت الرحلة.",
    "trip": {
      "id": 21,
      "status": "completed",
      "phase": "completed",
      "phase_label": "مكتملة",
      "started_at": "2026-12-20T18:20:00+00:00",
      "start": {
        "source": "unknown",
        "lat": null,
        "lng": null
      },
      "office": null,
      "return": {
        "required": false,
        "requested_by_admin_at": null,
        "started_at": null,
        "returned_at": null
      },
      "current_destination": null,
      "orders": [
        {
          "order_id": 34,
          "order_number": "DEMO-0034",
          "sequence": 1,
          "status": "delivered",
          "status_label": "تم التوصيل",
          "outcome": "delivered",
          "attached_at": "2026-12-20T18:20:00+00:00",
          "picked_up_at": "2026-12-20T18:32:00+00:00",
          "arrived_at": null,
          "delivered_at": "2026-12-20T19:02:23+00:00"
        },
        {
          "order_id": 36,
          "order_number": "DEMO-0036",
          "sequence": 2,
          "status": "delivered",
          "status_label": "تم التوصيل",
          "outcome": "delivered",
          "attached_at": "2026-12-20T18:41:00+00:00",
          "picked_up_at": "2026-12-20T18:50:00+00:00",
          "arrived_at": "2026-12-20T18:59:00+00:00",
          "delivered_at": "2026-12-20T19:02:23+00:00"
        }
      ],
      "distances": {
        "actual_m": 0,
        "actual_kind": "gps_validated",
        "return_actual_m": 0,
        "estimated_m": 10382,
        "estimated_kind": "approximate_estimate",
        "return_estimated_m": null,
        "payable_m": 10382,
        "payable_basis": "estimated"
      },
      "earnings": {
        "currency": {
          "code": "USD",
          "symbol": "$",
          "decimals": 2,
          "denomination": null
        },
        "amount": "7.69",
        "adjustment": "0.00",
        "total": "7.69",
        "settlement_status": "pending_review",
        "settlement_status_label": "بانتظار المراجعة"
      },
      "completion": "ended_without_return",
      "completed_at": "2026-12-20T19:02:23+00:00",
      "allowed_actions": []
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

History:
Request: `GET /api/v1/driver/trips?per_page=1`

Response (200):
```json
{
  "data": {
    "trips": [
      "<trip object, same shape as GET trip>"
    ],
    "pagination": {
      "current_page": 1,
      "per_page": 1,
      "total": 3,
      "last_page": 3
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```


### Rules to respect

* **Return is optional by default**. When `return.required` is true (company
  policy or an admin request), only «العودة إلى المكتب» is offered; `finish`
  answers 409 with a message. An admin request arrives as a push
  `driver.trip_return_requested` (title «رحلة وفرلي», body «يرجى العودة إلى
  المكتب … بعد إتمام التوصيلات.»): show it and re-read `GET trip`. The admin may
  also close the trip (`driver.trip_closed` push): re-read and show the
  summary.
* A new order assigned while returning switches the trip back to
  `delivering` (same trip; nothing is lost). Re-read `GET trip` on every
  `driver.order_assigned` push and realtime order event.
* A trip with no order and no activity for a while (admin setting, default
  120 minutes) is closed automatically (`completion: auto_closed`, no return
  counted). The app must not rely on a trip staying open forever.
* Never show `estimated_m` as the driven distance. Label clearly: «المسافة
  الفعلية (GPS)» = `actual_m`, «المسافة التقديرية» = `estimated_m` (with
  "approximate" when `estimated_kind` is `approximate_estimate`), «المسافة
  المحتسبة» = `payable_m`. `earnings` is null unless the company enabled driver
  pay; show «بانتظار المراجعة / معتمدة / مسدَّدة» from `settlement_status_label`.
* Do not compute money in the app; show the strings from the API (displayed
  denomination of `earnings.currency`).

## 6. GPS and actual distance

The actual trip distance comes **only** from the existing movement endpoint
(`POST /api/v1/driver/location` with `{lat, lng, accuracy_m, sample_id,
recorded_at}`), validated on the server (accuracy, staleness, duplicates,
ordering, jumps, gaps) and counted once per segment for the whole trip.

* Keep sending samples while the trip is open — including the
  `awaiting_return_decision` and `returning` phases when there is no order
  (the server now accepts samples while a trip is open even if the driver is
  offline).
* Every sample needs a unique `sample_id` (UUID) and the device time of the
  fix `recorded_at` (UTC ISO-8601, ≤ 45 s old); send good fixes (accuracy ≤
  the server limit), no mocked locations. Throttle to one sample per
  10–15 s or 30–50 m, whichever first; batch nothing (one request per sample).
* Background location: Android foreground service with a persistent
  notification while a trip is open; iOS "always" permission with
  significant-change fallback. Stop when `GET trip` returns null.
* Show "GPS weak / stale" in the app when fixes are older than 30 s or less
  accurate than 50 m; never present a stale position as live.

## 7. Navigation and destinations

* Current destination = `trip.current_destination` (office while
  `returning`). For an order use the existing `GET
  orders/{order}/route`; for the office (or simply always) use `GET
  trip/route`, which returns the same route contract with `leg: to_office`
  while returning (`trip_id` added).
* Routes come from the company's OSRM (free-flow estimates, `eta_kind:
  estimated_without_traffic`). When `available` is false, show the reason
  (`no_recent_fix`, `stale_fix`, `inaccurate_fix`, `mocked_location`,
  `routing_unavailable` …) and offer "open in Google Maps" to the destination
  coordinates; never draw `straight_line_distance_m` as a road.
* Re-request the route when the driver deviates (> 150 m from the polyline)
  and at most every 20 s; respect 429.

## 8. Offline and retries

* Queue `pickup`, `arrived`, `deliver`, `trip/return`, `trip/finish`,
  `trip/arrived-office` when offline; replay in order on reconnect. On 409/422
  after a replay, re-read `GET trip` and `GET orders/{id}` and reconcile
  (the action may already be done, or the admin changed the trip).
* `arrived` is idempotent; `deliver` with the same cash is answered 422 when
  already delivered (existing behaviour) — treat as done after re-reading.
* Location samples: keep at most the last 30 s in a queue; drop older ones
  (the server refuses samples older than 45 s).

## 9. Translations (ar / en)

| key | ar | en |
|---|---|---|
| orderArrivedButton | وصلت | I've arrived |
| statusDriverArrived | وصل السائق | Driver Arrived |
| tripReturnToOffice | العودة إلى المكتب | Return to office |
| tripFinishWithoutReturn | إنهاء الرحلة دون العودة | End trip without returning |
| tripArrivedAtOffice | وصلت إلى المكتب | I've arrived at the office |
| tripReturning | في طريق العودة إلى المكتب | Returning to office |
| tripAwaitingDecision | انتهت التوصيلات: اختر العودة أو إنهاء الرحلة | Deliveries done: return or end the trip |
| tripReturnRequired | طلبت الإدارة العودة إلى المكتب | Operations asked you to return to the office |
| distanceActual | المسافة الفعلية (GPS) | Actual distance (GPS) |
| distanceEstimated | المسافة التقديرية | Estimated distance |
| distanceApproximate | تقريبية | approximate |
| distancePayable | المسافة المحتسبة | Payable distance |
| tripEarnings | أرباح الرحلة | Trip earnings |
| settlementPendingReview | بانتظار المراجعة | Pending review |
| settlementApproved | معتمدة | Approved |
| settlementSettled | مسدَّدة | Settled |
| gpsWeak | إشارة GPS ضعيفة | Weak GPS signal |
| phoneSyrianOnly | أدخل رقم موبايل سوري (09XXXXXXXX). لا تُقبل الأرقام الأرضية أو أرقام الدول الأخرى. | Enter a Syrian mobile number (09XXXXXXXX). Landlines and numbers from other countries are not accepted. |
| updateRequiredTitle | التحديث مطلوب | Update required |
| updateNow | تحديث الآن | Update now |

Prefer the server's `phase_label`, `status_label` and
`settlement_status_label` when present.

## 10. Backward compatibility and tests

* Older driver apps keep working: `deliver` from `picked_up` is still valid,
  trips close automatically when no app ends them, every new field is
  additive. Parse all new fields as optional.
* Tests: arrival button visibility and idempotent retry; several active
  orders with independent actions; trip phases and the two-button decision
  (with/without `return.required`); return interrupted by a new order;
  office arrival 422 handling; route `available: false` reasons; offline
  queue replay and reconciliation; GPS sampling cadence and `sample_id`
  uniqueness; RTL/LTR screenshots of the trip screens; version check states.
