# PROMPT B — WAFFRLI Driver Flutter app

## Status of this handoff (read first)

- **Backend: implemented.** Every endpoint, field, status transition, notification and error code below is implemented and tested in the WAFFRLI Laravel backend (`reemgeorges/Waffril`, PR #39, merged into `main`). The examples are real responses captured from that code on the demo dataset; tokens are removed and long objects trimmed (`…`).
- **Production: confirm before you release.** Before shipping, check that production answers `GET {API_BASE}/api/v1/driver/app-version?platform=android&version=1.0.0` with HTTP 200. A 404 means the backend release is not deployed yet.
- **Flutter app: nothing changed yet.** All the work below is still to do in the driver app.
- **Admin side: already in the dashboard.** These are configured or done by admins in the WAFFRLI dashboard; the app only reads the results:
  - the office location;
  - the pay rates;
  - return requests;
  - trip closure;
  - earnings approval and settlement.

---

You are working on the WAFFRLI **driver** Flutter app (Arabic RTL first, English LTR).

Implement the features below end to end: API client, models, state, background location, UI, translations and tests. Keep the existing order flow working. Every server change is additive.

## 0. Common API rules

- **Base URL:** `{API_BASE}/api/v1/driver/`.
- **Envelope:** `{"data": …, "status": bool, "error": string|null, "statusCode": int}`.
- **Language:** send `Accept-Language: ar` or `en`, and show `error` as is.
- **Auth:** `Authorization: Bearer <driver token>` on everything except `login` and `app-version`.
- **HTTP codes:**
  - 400: validation.
  - 401: token missing or expired.
  - 403: driver deactivated.
  - 404: not yours, or missing.
  - 409: wrong state (business conflict).
  - 422: invalid order transition, or not at the office yet.
  - 429: throttled; respect `Retry-After`.
- After any 409 or 422 on an action, re-read `GET trip` and `GET orders/active` and reconcile: the action may already be done, or an admin changed something.

## 1. App version check

`GET /api/v1/driver/app-version?platform=android|ios&version=<x.y.z>&build=<int>`

- Public (no token), advisory, 60 requests per minute per IP.
- Same contract as the customer app:
  - `status`: `up_to_date`, `optional` or `mandatory`;
  - other fields: `update_available`, `mandatory`, `latest_version`, `latest_build`, `min_supported_version`, `min_supported_build`, `download_url`, `message`;
  - all `latest_*`, `download_url` and `message` are `null` while no policy is enabled (the default).
- `optional`: dismissible dialog; remember "later" per `latest_version`.
- `mandatory`: blocking full-screen Update screen.
- A failed check never blocks login.
- **Never hide an in-progress delivery.** If `mandatory` arrives while `GET trip` is not null:
  - show a persistent banner;
  - keep the active orders and trip usable;
  - show the blocking screen once the trip ends.

Example (Arabic): `GET /api/v1/driver/app-version?platform=android&version=1.9.5&build=1` with a policy of latest 2.3.0 / minimum 2.0.0 returns:
```json
{
  "data": {
    "status": "mandatory", "update_available": true, "mandatory": true,
    "app_type": "driver", "platform": "android",
    "installed_version": "1.9.5", "installed_build": 1,
    "latest_version": "2.3.0", "latest_build": 230,
    "min_supported_version": "2.0.0", "min_supported_build": null,
    "download_url": "https://play.google.com/store/apps/details?id=…",
    "message": "…"
  },
  "status": true, "error": null, "statusCode": 200
}
```
An invalid `version` returns 400 with `"error": "يجب أن يكون الإصدار بالشكل 1.4.2."`.

## 2. Login: Syrian mobile numbers only

`POST /api/v1/driver/login` with `{"phone", "password", "device_name"?}` (throttled).

- The phone must be a Syrian mobile: `09XXXXXXXX`, `9XXXXXXXX`, `+9639XXXXXXXX`, `009639…`, `9639…`; spaces, dashes and Arabic-Indic digits allowed.
- The server normalizes it to `+9639XXXXXXXX` before the lookup. A landline or foreign number returns 400.
- **UI:** a fixed `+963` prefix, the hint `09xx xxx xxx`, and local validation:
  - match `^(?:\+963|00963|963|0)?(9\d{8})$` after converting digits and stripping spaces and dashes;
  - send `+963` + group 1;
  - otherwise show `phoneSyrianOnly`.

Request: `POST /api/v1/driver/login`
```json
{ "phone": "0900550203", "password": "••••••" }
```
Response (200), trimmed:
```json
{ "data": { "token": "<driver token>", "token_type": "Bearer", "driver": { "id": 3, "name": "Fadi Driver", "phone": "+963900550203", "…": "…" } }, "status": true, "error": null, "statusCode": 200 }
```

A foreign number (`{"phone": "+447700900123", …}`) returns:
```json
{ "data": null, "status": false, "error": "رقم الهاتف غير مقبول: أدخل رقم موبايل سوري (09XXXXXXXX أو ‎+9639XXXXXXXX). لا تُقبل الأرقام الأرضية أو أرقام الدول الأخرى.", "statusCode": 400 }
```

## 3. Driver-arrived action (new status `driver_arrived`, «وصل السائق»)

**Per-order flow:** `assigned` → `POST orders/{id}/pickup` → `picked_up` → `POST orders/{id}/arrived` → `driver_arrived` → `POST orders/{id}/deliver` → `delivered`.

New endpoint: `POST /api/v1/driver/orders/{order}/arrived` (no body).

- **Rules:**
  - only the assigned driver may call it; another driver's order returns 404;
  - before pickup it returns **422** (invalid transition);
  - a retry returns 200 with the same order and does **not** notify the customer again;
  - no money moves.
- **Customer side:** the customer gets one push titled «وصل السائق».
- **UI:**
  - show the «وصلت» / "I've arrived" button when `allowed_actions` contains `arrived`, i.e. after pickup;
  - after the arrival, `allowed_actions` is `["deliver", "report_problem"]`.
- **Delivering:** `deliver` is allowed from `driver_arrived` **and still directly from `picked_up`**. The arrival is recommended but never blocks delivery; if it fails offline, queue it (§10).
  - Delivering an already delivered order returns **409** (`already_delivered`): treat it as done after re-reading.
- The order payload adds `timeline.driver_arrived_at`, next to `timeline.picked_up_at` and `timeline.delivered_at`.
- Map the status in lists, details, history, chips and filters. Unknown statuses render with `status_label`.

Request: `POST /api/v1/driver/orders/33/arrived`

Response (200), trimmed:
```json
{
  "data": {
    "message": "تم تسجيل الوصول وإبلاغ العميل.",
    "order": { "id": 33, "order_number": "DEMO-0033", "status": "driver_arrived", "status_label": "وصل السائق", "allowed_actions": ["deliver", "report_problem"], "timeline": { "picked_up_at": "…", "driver_arrived_at": "2026-12-20T19:01:10+00:00", "delivered_at": null }, "…": "…" }
  },
  "status": true, "error": null, "statusCode": 200
}
```

## 4. Multiple simultaneous orders

Admins can assign several orders to the same driver at once, and automatic delivery offers can reach a driver who is already delivering.

- `GET /api/v1/driver/orders/active` returns `data.orders` as a list: **never assume one order**.
- The home screen shows every active order:
  - the **current destination** first (`trip.current_destination`, §5);
  - each order with its own status, actions and timeline.
- Pickup, arrival and delivery are done per order, in any sequence the driver chooses. Delivering one order never ends the others or the trip.
- A `driver.order_assigned` push can arrive during a delivery. Add the order to the list without interrupting navigation (snackbar + badge), then re-read `GET trip`.

## 5. Driver trips (independent of each other)

**What a trip is:**

- It starts **automatically** when an order is assigned to a driver who has no open trip. There is no "start trip" call.
- It groups every order carried until the driver returns to the office, or ends the trip.
- Each driver has at most one open trip. Trips are independent of each other: a completed or closed trip is never reopened.

**Where it starts:** the server records `start.source`:

- `office`: when the driver's last fix (≤ 5 min old) is within the office radius, or when there is no fix;
- `recorded_location`: when the driver is elsewhere; the fix is stored;
- `unknown`: when no office is configured and there is no fix.

**Endpoints:**

| Method | Path | Purpose | Errors |
|---|---|---|---|
| GET | `/trip` | current open trip, or `null` | — |
| GET | `/trips?per_page=&page=` | completed trips, newest first (`data.trips`, `data.pagination`) | — |
| POST | `/trip/return` | start the return to the office (only when no order is open) | 404 no trip · 409 orders open, already returning or no office configured |
| POST | `/trip/finish` | end the trip here, without returning | 404 no trip · 409 orders open, already returning, or **return required** |
| POST | `/trip/arrived-office` | confirm arrival at the office; completes the trip | 409 not returning · **422 too far** (the message includes the meters) |
| GET | `/trip/route` | route to the current destination (§8) | 404 no trip · 409 no destination |

**Optional GPS fix:** `trip/finish`, `trip/arrived-office` (JSON body) and `trip/route` (query) accept:

- `lat`, `lng`;
- `accuracy_m`;
- `recorded_at` (ISO-8601; required when `lat` is sent);
- `is_mocked`.

Send a fresh, real fix.

**Trip object fields:**

- `id`, `status` (`active` | `returning` | `completed` | `cancelled`), `phase`, `phase_label`, `started_at`.
- `start`: `{source, lat, lng}`.
- `office`: `{name, lat, lng}` or `null`.
- `return`: `{required, requested_by_admin_at, started_at, returned_at}`.
- `current_destination`: `{kind: store|customer|office, order_id, lat, lng}` or `null`.
- `orders`: list of `{order_id, order_number, sequence, status, status_label, outcome, attached_at, picked_up_at, arrived_at, delivered_at}`; `outcome` is `null`, `delivered`, `cancelled` or `reassigned`.
- `distances`: `{actual_m, actual_kind, return_actual_m, estimated_m, estimated_kind, return_estimated_m, payable_m, payable_basis}`.
- `earnings`: `{currency, amount, adjustment, total, settlement_status, settlement_status_label}` or `null`.
- `completion`: `null`, `returned_to_office`, `ended_without_return`, `closed_by_admin`, `auto_closed` or `no_orders`.
- `completed_at`, `allowed_actions`.

**`phase` drives the UI:**

| `phase` | Screen |
|---|---|
| `delivering` | The active orders; navigate to `current_destination` (the first open order in trip sequence: its store if assigned, its customer after pickup). |
| `awaiting_return_decision` | Every order is finished: the **return decision** screen (§6). |
| `returning` | "في طريق العودة إلى المكتب": navigation to the office and the «وصلت إلى المكتب» button. |
| `completed` | Trip summary: orders, distances, earnings if not null. |

**Other rules:**

- If an order is reassigned before pickup and the trip carried nothing else, the trip is `cancelled` (`completion: no_orders`).
- An open trip with no order and **no activity** for the admin-set time (default 120 minutes) is closed automatically: `completion: auto_closed`, no return counted. Validated GPS movement counts as activity. The next order starts a new trip; never rely on a trip staying open forever.

Example: multiple orders on board, one already arrived. `GET /api/v1/driver/trip` returns (trimmed):
```json
{
  "data": {
    "trip": {
      "id": 21, "status": "active", "phase": "delivering", "phase_label": "قيد التوصيل",
      "started_at": "2026-12-20T18:20:00+00:00",
      "start": { "source": "unknown", "lat": null, "lng": null },
      "office": null,
      "return": { "required": false, "requested_by_admin_at": null, "started_at": null, "returned_at": null },
      "current_destination": { "kind": "customer", "order_id": 34, "lat": 33.518, "lng": 36.286 },
      "orders": [
        { "order_id": 34, "order_number": "DEMO-0034", "sequence": 1, "status": "picked_up", "status_label": "تم الاستلام من الفرع", "outcome": null, "attached_at": "2026-12-20T18:20:00+00:00", "picked_up_at": "2026-12-20T18:32:00+00:00", "arrived_at": null, "delivered_at": null },
        { "order_id": 36, "order_number": "DEMO-0036", "sequence": 2, "status": "driver_arrived", "status_label": "وصل السائق", "outcome": null, "attached_at": "2026-12-20T18:41:00+00:00", "picked_up_at": "2026-12-20T18:50:00+00:00", "arrived_at": "2026-12-20T18:59:00+00:00", "delivered_at": null }
      ],
      "distances": { "actual_m": 0, "actual_kind": "gps_validated", "return_actual_m": 0, "estimated_m": null, "estimated_kind": null, "return_estimated_m": null, "payable_m": null, "payable_basis": null },
      "earnings": null, "completion": null, "completed_at": null, "allowed_actions": []
    }
  },
  "status": true, "error": null, "statusCode": 200
}
```

In the demo, `start.source` is `unknown` and `office` is `null` because this trip began before an office was configured. In production, configure the office first.

## 6. Office location and the return-to-office decision

**Office settings:**

- Admins set the office in the dashboard (Platform Settings → Office & driver pay): name, address, map position, arrival radius (default 300 m), return policy, and pay rates.
- The app never hard-codes the office: it reads `trip.office`, or `current_destination` when `kind` is `office`.
- `trip.office` is filled when the trip starts, if an office is configured. Otherwise it is filled when the return starts.

**Return decision.** When `phase` is `awaiting_return_decision`, show both buttons from `allowed_actions`:

- «العودة إلى المكتب» (`return_to_office`) → `POST trip/return`;
- «إنهاء الرحلة دون العودة» (`finish_without_return`) → `POST trip/finish` with the current fix. The trip completes where the driver is (`completion: ended_without_return`) and no return distance is added.

**Return required.** When `return.required` is true, `allowed_actions` is only `["return_to_office"]`:

- hide the finish button;
- `trip/finish` answers 409 (`return_required`).

**Returning:**

1. `POST trip/return` → `phase: returning`, `current_destination.kind: office`.
2. Navigate to the office (§8).
3. On arrival, `POST trip/arrived-office` with the current fix:
   - **422** when the fix is farther than radius + accuracy. Show the message (it includes the meters) and let the driver retry.
   - With no usable fix the arrival is accepted and flagged for admin review.

**A new order while returning:** the trip switches back to `delivering`, in the same trip. The distance driven so far is kept, counted once.

Example: after the last delivery, `GET /api/v1/driver/trip` returns (trimmed):
```json
{ "data": { "trip": { "id": 20, "status": "active", "phase": "awaiting_return_decision", "phase_label": "بانتظار قرار العودة", "current_destination": null, "return": { "required": false, "requested_by_admin_at": null, "started_at": null, "returned_at": null }, "allowed_actions": ["return_to_office", "finish_without_return"], "…": "…" } }, "status": true, "error": null, "statusCode": 200 }
```

`POST /api/v1/driver/trip/return` while an order is still open returns:
```json
{ "data": null, "status": false, "error": "أنهِ الطلبات المفتوحة أو سلّمها أولاً.", "statusCode": 409 }
```

`POST /api/v1/driver/trip/return` returns (trimmed):
```json
{
  "data": {
    "message": "بدأت العودة إلى المكتب.",
    "trip": { "id": 20, "status": "returning", "phase": "returning", "phase_label": "في طريق العودة إلى المكتب", "office": { "name": "المكتب الرئيسي", "lat": 33.5138, "lng": 36.2765 }, "return": { "required": false, "requested_by_admin_at": null, "started_at": "2026-12-20T19:02:23+00:00", "returned_at": null }, "current_destination": { "kind": "office", "order_id": null, "lat": 33.5138, "lng": 36.2765 }, "allowed_actions": ["arrived_at_office"], "…": "…" }
  },
  "status": true, "error": null, "statusCode": 200
}
```

`POST /api/v1/driver/trip/arrived-office` too far away, with body:
```json
{ "lat": 33.53, "lng": 36.2765, "accuracy_m": 8, "recorded_at": "2026-12-20T19:02:23+00:00" }
```
returns:
```json
{ "data": null, "status": false, "error": "أنت على بعد 1801 م تقريباً من المكتب. أكّد عند الوصول.", "statusCode": 422 }
```

The same call at the office, with body:
```json
{ "lat": 33.5139, "lng": 36.2766, "accuracy_m": 8, "recorded_at": "2026-12-20T19:02:23+00:00" }
```
returns (trimmed):
```json
{
  "data": {
    "message": "تم تأكيد الوصول إلى المكتب. اكتملت الرحلة.",
    "trip": {
      "id": 20, "status": "completed", "phase": "completed", "phase_label": "مكتملة",
      "return": { "required": false, "requested_by_admin_at": null, "started_at": "2026-12-20T19:02:23+00:00", "returned_at": "2026-12-20T19:02:23+00:00" },
      "distances": { "actual_m": 0, "actual_kind": "gps_validated", "return_actual_m": 0, "estimated_m": 6676, "estimated_kind": "approximate_estimate", "return_estimated_m": 1275, "payable_m": 5401, "payable_basis": "estimated" },
      "earnings": { "currency": { "code": "USD", "symbol": "$", "decimals": 2, "denomination": null }, "amount": "4.45", "adjustment": "0.00", "total": "4.45", "settlement_status": "pending_review", "settlement_status_label": "بانتظار المراجعة" },
      "completion": "returned_to_office", "completed_at": "2026-12-20T19:02:23+00:00", "allowed_actions": [], "…": "…"
    }
  },
  "status": true, "error": null, "statusCode": 200
}
```

How to read this demo result:

- `actual_m` is 0 because the demo sent no GPS samples. The admins had allowed estimates in that case, so `payable_basis` is `estimated`.
- Return distance is not payable in this demo policy: `payable_m` = 6676 − 1275.
- The estimate is `approximate_estimate` because routing was off in the demo environment.

`POST /api/v1/driver/trip/finish` (driver 4, two orders delivered), with body:
```json
{ "lat": 33.52, "lng": 36.29, "accuracy_m": 10, "recorded_at": "2026-12-20T19:02:23+00:00" }
```
returns (trimmed):
```json
{ "data": { "message": "انتهت الرحلة.", "trip": { "id": 21, "status": "completed", "completion": "ended_without_return", "distances": { "actual_m": 0, "return_actual_m": 0, "estimated_m": 10382, "estimated_kind": "approximate_estimate", "return_estimated_m": null, "payable_m": 10382, "payable_basis": "estimated", "…": "…" }, "earnings": { "amount": "7.69", "adjustment": "0.00", "total": "7.69", "settlement_status": "pending_review", "…": "…" }, "…": "…" } }, "status": true, "error": null, "statusCode": 200 }
```

## 7. Mandatory administrative return requests and other trip notifications

**Admin return request:**

- Push and realtime event `driver.trip_return_requested`, data `{event, notification_id, trip_id}`.
- Title «رحلة وفرلي» / "WAFFRLI trip"; body «يرجى العودة إلى المكتب … بعد إتمام التوصيلات.» / "Please return to the office … after your deliveries." (`…` is the office name).
- From then on `return.required` is true and `return.requested_by_admin_at` is set.
- In the app:
  - show a persistent banner «طلبت الإدارة العودة إلى المكتب»;
  - re-read `GET trip`;
  - hide «إنهاء الرحلة دون العودة».

**Admin closed the trip:**

- Event `driver.trip_closed`, data `{event, notification_id, trip_id}`.
- Body «أغلق فريق العمليات رحلتك الحالية.» / "Your current trip was closed by the operations team.".
- Re-read; the trip becomes `completion: closed_by_admin`. Show the summary.

**Existing events (unchanged):**

- `driver.order_assigned`, `driver.order_unassigned`, `driver.order_cancelled`;
- `driver.offer_created` for delivery offers.
- On any of them, re-read `GET orders/active` and `GET trip`.

**Channels:**

- Push via FCM: `data.event` plus ids, all strings.
- Realtime on `private-driver.{id}`:
  - `notification.created`, carrying `{event, title, message, …ids}`;
  - `order.status_changed`.
- Stored: `GET /api/v1/driver/notifications`.
- Deduplicate on `notification_id`.

## 8. OSRM navigation

**Which endpoint:**

- Use `GET /api/v1/driver/trip/route` for the current destination: the office while returning, otherwise the next open order of the trip.
- `GET /api/v1/driver/orders/{order}/route` (existing) gives the route for one specific order.
- Both share the same contract; `trip/route` adds `trip_id` and uses `leg: to_office` while returning.
- `trip/route` answers 409 when there is no destination (`awaiting_return_decision`).

**Route fields:** `leg` (`to_store` | `to_customer` | `to_office`), `destination`, `origin`, `available`, `reason`, `distance_m`, `duration_s`, `eta_at`, `eta_kind`, `geometry`, `steps`, `annotations`, `straight_line_distance_m`.

- `eta_kind` is `estimated_without_traffic`: free-flow estimates from the company OSRM, never live traffic.
- `geometry` is a list of `[lat, lng]`.

**Origin fix:**

- Send a fresh fix in the query: `lat`, `lng`, `accuracy_m` ≤ 50, `recorded_at` ≤ 30 s old, `is_mocked`.
- Without a fix, the driver's last reported position is used if it is ≤ 30 s old.
- Throttled to 20 requests per minute per driver.

**When `available` is false:**

- `reason` is one of `no_recent_fix`, `stale_fix`, `inaccurate_fix`, `mocked_location`, `invalid_coordinates`, `destination_unavailable`, `routing_unavailable`.
- Show the reason and offer "open in Google Maps" to `destination`.
- **Never** draw `straight_line_distance_m` or a straight line as a road.

**Re-routing:** re-request when the driver leaves the polyline by more than 150 m, at most every 20 s.

Example: `GET /api/v1/driver/trip/route` while returning, without a recent fix:
```json
{
  "data": { "route": {
    "trip_id": 20, "order_id": null, "order_status": null, "leg": "to_office",
    "destination": { "lat": 33.5138, "lng": 36.2765, "kind": "office" }, "origin": null,
    "eta_kind": "estimated_without_traffic", "computed_at": "2026-12-20T19:02:23+00:00",
    "available": false, "reason": "no_recent_fix", "source": null,
    "distance_m": null, "duration_s": null, "eta_at": null, "straight_line_distance_m": null,
    "geometry": null, "annotations": null, "steps": []
  } },
  "status": true, "error": null, "statusCode": 200
}
```

## 9. GPS distance tracking

The **actual** trip distance comes only from the existing movement endpoint.

`POST /api/v1/driver/location` with:
```json
{ "lat": 33.5138, "lng": 36.2765, "accuracy_m": 8, "sample_id": "<uuid v4>", "recorded_at": "2026-12-20T19:02:23.000Z" }
```

**Field rules:**

- `sample_id`, `recorded_at` and `accuracy_m` are required together.
- `recorded_at` is ISO-8601 with `Z` or an offset, the device time of the fix.
- `sample_id` is unique per sample.

**Server validation:**

- refuses samples older than 45 s or in the future;
- refuses accuracy worse than 50 m;
- refuses duplicate `sample_id`s and out-of-order samples;
- refuses jumps and gaps.

Each validated segment counts **once** for the trip, however many orders share it. The reply includes `tracking.status` (`recorded`, `baseline`, `duplicate`, `out_of_order`, `stale_or_future`, `poor_accuracy`, `before_work_session`) and `tracking.distance_m`.

**What the app does:**

- Send samples while a trip is open, including the `awaiting_return_decision` and `returning` phases when there is no order.
  - The server accepts samples while a trip is open even if the driver is offline.
  - With no trip, no order and the driver offline, it answers 409.
- One request per sample, about every 10–15 s or 30–50 m, whichever comes first. No batching; drop samples older than 30 s from any queue.
- **Background:**
  - Android: a foreground service with a persistent notification while a trip is open.
  - iOS: "Always" location permission, with significant-change as a fallback.
  - Stop when `GET trip` returns `null` and there are no active orders.
- Show «إشارة GPS ضعيفة» when the last fix is older than 30 s or less accurate than 50 m.

**Distance labels:** never present an estimate as the driven distance.

- «المسافة الفعلية (GPS)» = `actual_m`.
- «المسافة التقديرية» = `estimated_m`; add «تقريبية» when `estimated_kind` is `approximate_estimate`.
- «المسافة المحتسبة» = `payable_m`.
- `estimated_m` and `payable_m` are null until the trip is completed.

## 10. Trip earnings

**When there are earnings:**

- `earnings` is `null` unless the company enabled driver pay. Pay is off by default and the rates are admin settings.
- Earnings are computed by the server when the trip completes: base + per km × payable km + per delivered order, with a minimum per trip, plus any admin adjustment.
- Return distance is paid only if the policy says so.
- Estimated distance is used only if allowed and there is no GPS distance.

**What the app shows:**

- `amount`, `adjustment` and `total` as strings, in the displayed denomination of `earnings.currency`. **Never compute money in the app.**
- The settlement status from `settlement_status_label`: `pending_review` «بانتظار المراجعة», `approved` «معتمدة», `settled` «مسدَّدة».
- `GET /api/v1/driver/trips?per_page=20&page=N` gives the earnings history: `data.trips` items have the same shape as `GET trip`, plus `data.pagination`.

## 11. Offline behaviour and retries

- **Queue when offline,** and replay **in order** on reconnect: `pickup`, `arrived`, `deliver`, `trip/return`, `trip/finish`, `trip/arrived-office`.
  - Send the fix captured when the driver pressed the button, with its real `recorded_at`.
  - On a 409 or 422 after a replay, re-read `GET trip` and `GET orders/{id}` and reconcile.
- **Safe repeats:**
  - `arrived` is idempotent (200 again);
  - a repeated `deliver` is answered 409 (`already_delivered`);
  - a repeated `trip/return` is answered 409 (`already_returning`).
- **Location samples:** keep only the last 30 s.
- **Cached trip:** show it read-only with a "last updated" time. Never show a stale position as live.

## 12. Translations (ar / en)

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

Prefer the server's `phase_label`, `status_label`, `settlement_status_label`, `message` and `error` when present.

## 13. Screens to build or change

1. Update screen and dialog.
2. Login: `+963` prefix and validation.
3. Home: several active orders, the current destination first, trip status header.
4. Order detail: the «وصلت» button and `timeline.driver_arrived_at`.
5. Return decision screen (two buttons, or one when the return is required).
6. Returning-to-office navigation screen with «وصلت إلى المكتب».
7. Trip summary and trip history with earnings.
8. Banners: return requested, GPS weak, mandatory update during a trip.

## 14. Compatibility requirements

- Parse every new field as optional: the trip endpoints, `timeline.driver_arrived_at`, `allowed_actions` values.
- The server keeps working with older driver apps:
  - `deliver` from `picked_up` is still valid;
  - trips close automatically when no app ends them.

## 15. Verification scenarios

1. **Arrival:**
   - the button appears after pickup;
   - a double tap sends one customer push (a retry returns 200);
   - before pickup returns 422;
   - delivering from `picked_up` still works.
2. **Two orders:**
   - both listed, with independent pickup / arrived / deliver;
   - delivering one keeps the trip in `delivering`.
3. **Decision:**
   - after the last delivery, two buttons;
   - finish → `ended_without_return`;
   - return → `returning` → arrived-office far → 422 → near → `returned_to_office`.
4. **Admin return request:**
   - the push shows a banner;
   - the finish button is hidden;
   - `trip/finish` returns 409.
5. **New order while returning:** back to `delivering`, same trip id, `return_actual_m` reset to 0.
6. **Admin closes the trip:** `driver.trip_closed` push, then the summary with `closed_by_admin`.
7. **GPS:**
   - unique `sample_id`s;
   - background sampling during `returning` without orders;
   - stale fixes show the GPS-weak banner;
   - `tracking.status` handled.
8. **Navigation:**
   - `available: false` reasons shown;
   - no straight line drawn;
   - the external maps fallback works.
9. **Offline:** queue `arrived` and `deliver`, reconnect, replay in order; a 409 reconciles.
10. **Earnings:** `null` when pay is disabled; strings shown as returned; settlement labels.
11. **Login:** `0900550203` accepted; `+44…` rejected locally and by the server (400).
12. **RTL and LTR:** screenshots of every new screen.
