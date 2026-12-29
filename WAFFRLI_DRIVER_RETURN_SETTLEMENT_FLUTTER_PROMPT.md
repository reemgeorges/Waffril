# PROMPT A — WAFFRLI Driver Flutter app: return to office, distances and zero-balance settlement

You are working on the existing WAFFRLI **driver** Flutter app (Arabic RTL first, English LTR). Implement exactly what is described here, with tests. Everything not mentioned stays as it is, including one device per driver (`installation_id`, takeover, `session.realtime_channel`), store preparation, restaurant payments and holds, late restaurant payments, offers and GPS reporting. Use only the endpoints, fields and codes below. If something is missing, ask; do not invent it.

## 0. General

- API: `{API_BASE}/api/v1/driver/…`. Same token, headers (`Accept: application/json`, `Accept-Language: ar|en`, `Authorization: Bearer …`) and envelope as today: `{"data", "status", "error", "statusCode"}`, with `"error_code"` on many refusals.
- Show the text in `error` or `data.message`: it is already in the user's language. Decide only on the HTTP status, `error_code`, `outcome` and `status`, never on the text.
- Distances are integers in **metres**. Money values are **strings** in the displayed denomination: show them as received, never parse them to `double`, never calculate with them.
- Contract: `backend/docs/waffrli/openapi/waffrli-api.yaml`. Bruno: `backend/api-tests/bruno/WAFFRLI-Driver`, folders `14 Trips` and `08 Cash and Settlements`.
- Detect the backend version by presence: `trip.unfinished_orders` exists only on the new backend. Section 9 covers the old one.

## 1. What changes

| Before | Now |
|---|---|
| "Return to office" started a `returning` phase | It records the road distance and **completes the trip at once** |
| "I arrived at the office" / "End trip" after the return | **Remove both from this flow.** The driver does not have to go to the office |
| The return was judged from the trip shown | Refused while **any** assigned order is unfinished, in any trip |
| A new order during the return resumed the same trip | The trip is already finished; a new order starts **another trip** |
| One distance | Three: delivery, return, total |
| No settlement request in the app | `POST cash/settlements`; a zero balance is settled automatically |

## 2. When to show and enable "Return to office" / «العودة إلى المكتب»

From `GET trip` → `data.trip`:

| State | Button |
|---|---|
| `trip` is `null` | hidden |
| `allowed_actions` contains `return_to_office` | shown, enabled |
| trip open and `unfinished_orders > 0` | shown, disabled, with the hint in section 8 (`returnBlockedHint`) and the number of orders |
| request running | disabled, with a spinner |

- `allowed_actions` is the authority for enabling. Do not work it out from the visible orders.
- `finish_without_return` in `allowed_actions` keeps today's button "End trip without returning" (`POST trip/finish`). It is absent when the administrator requires the return.
- An offer that has not been accepted does not block the return.

`GET /api/v1/driver/trip`, last order delivered (shortened: other fields are unchanged):

```json
{ "data": { "trip": {
    "id": 1, "status": "active", "phase": "awaiting_return_decision", "phase_label": "Waiting for return decision",
    "office": { "name": "Head office", "lat": 33.5, "lng": 36.3 },
    "return": { "required": false, "requested_by_admin_at": null, "started_at": null, "returned_at": null },
    "current_destination": null,
    "return_lock": null,
    "unfinished_orders": 0,
    "distances": { "delivery_m": 222, "return_m": null, "total_m": 222, "return_pending": false },
    "earnings": null, "completion": null, "completed_at": null,
    "allowed_actions": ["return_to_office", "finish_without_return"] } },
  "status": true, "error": null, "statusCode": 200 }
```

## 3. The request

`POST /api/v1/driver/trip/return`

```json
{ "lat": 33.502, "lng": 36.3, "accuracy_m": 10, "recorded_at": "2026-12-29T21:55:48Z", "is_mocked": false }
```

- Take a **new** GPS fix when the button is pressed (high accuracy, timeout about 10 seconds) and send its real accuracy, time and mock flag. `lat`, `lng` and `recorded_at` go together.
- No fix in time: send `{}`. The server then uses the last reported position if it is recent enough.
- Never send an old saved position with a new time. Never hide `is_mocked`.
- Ask for confirmation once before sending (`returnConfirm`).

### Success, 200

```json
{ "data": {
    "message": "The trip is complete and the return distance to the office is recorded.",
    "trip": {
      "id": 1, "status": "completed", "phase": "completed", "phase_label": "Completed",
      "completion": "return_locked", "completed_at": "2026-12-29T21:55:48+00:00",
      "current_destination": null,
      "return_lock": { "status": "locked", "distance_m": 4012, "duration_s": 412, "source": "osrm",
        "locked_at": "2026-12-29T21:55:48+00:00",
        "origin": { "lat": 33.502, "lng": 36.3, "source": "device", "recorded_at": "2026-12-29T21:55:48+00:00" },
        "destination": { "lat": 33.5, "lng": 36.3 }, "straight_line_reference_m": 222 },
      "unfinished_orders": 0,
      "distances": { "delivery_m": 222, "return_m": 4012, "total_m": 4234, "return_pending": false },
      "earnings": { "amount": "4934.00", "total": "4934.00", "settlement_status": "pending_review" },
      "allowed_actions": [] } },
  "status": true, "error": null, "statusCode": 200 }
```

Then: show `data.message`, show the summary (section 5), clear the active trip, and reload `GET trip` (it answers `"trip": null`) and the first page of `GET trips`. `earnings` is `null` when trip pay is switched off or not calculated yet; show nothing in that case.

### How the distance works

The server asks the road router (OSRM, the same as for deliveries) for the distance from this position to the office and stores it **once**. Detours, driving home or never reaching the office change nothing. The app **never** calculates, estimates or corrects this distance and never shows `straight_line_reference_m`. Whether the return is paid is the administration's setting; do not promise money for it.

### Road service unavailable: also 200

Same shape, with `return_lock.status: "pending_routing"`, `distances.return_m: null` and `distances.return_pending: true`. The trip **is completed**. Show `data.message` and, in place of the distance, `returnPending`. Do not repeat the request: the server retries by itself from the stored position. The value appears later in `GET trips`.

## 4. Refusals

| HTTP | `error_code` | What the app does |
|---|---|---|
| 409 | `orders_open` | Show `error` and the number `data.unfinished_orders`, with a button to the active orders. Reload `GET trip` and `GET orders/active` |
| 422 | `return_location_required` | Show `error` (it names the reason: no position, old, inaccurate, simulated). Offer "Try again" with a new fix and, for a missing permission, the location settings |
| 409 | `office_not_configured` | Show `error`. The driver can end without returning when that action is allowed |
| 404 | none | No open trip: reload `GET trip` |
| 401 | `driver_session_replaced` and others | Existing session handling |
| 429 | | Wait `retry_after` seconds |
| 5xx, no connection | | See section 6 |

```json
{ "data": { "unfinished_orders": 1 }, "status": false,
  "error": "You still have unfinished orders. Please complete all your orders before returning to the office.",
  "statusCode": 409, "error_code": "orders_open" }
```

```json
{ "data": null, "status": false,
  "error": "Your current location is needed to start the return to the office: a simulated location cannot be used.",
  "statusCode": 422, "error_code": "return_location_required" }
```

## 5. Delivery, return and total distance

- Current trip, trip summary and history use `distances.delivery_m`, `return_m`, `total_m`. Show kilometres with two decimals (`4012` → `4.01 km` / `4.01 كم`).
- `return_m: null` with `return_pending: true` → `returnPending`. `return_m: null` with `return_pending: false` → `—` (no return, or an old trip without a record). Never show 0 for an unknown value.
- Ignore the older keys in `distances` (`actual_m`, `estimated_m`, `payable_m`, …) in these places; they remain for old versions.

`GET /api/v1/driver/trips?from=2026-12-01&until=2026-12-31&page=1&per_page=20` (both dates optional, `YYYY-MM-DD`, Syrian business days, `until` not before `from`, else 422):

```json
{ "data": { "trips": [ { "id": 1, "distances": { "delivery_m": 222, "return_m": 4012, "total_m": 4234, "return_pending": false } } ],
    "totals": { "trips": 1, "delivery_m": 222, "return_m": 4012, "total_m": 4234, "incomplete_trips": 0 },
    "pagination": { "current_page": 1, "per_page": 20, "total": 1, "last_page": 1 } },
  "status": true, "error": null, "statusCode": 200 }
```

`totals` covers the **whole period**, not the page: never add up the rows. When `incomplete_trips > 0`, show `incompleteTrips` under the totals.

## 6. Duplicates, lost answers, simultaneous orders

- One request at a time: disable the button from the tap until the answer.
- Timeout or no connection: do not assume anything. Reload `GET trip`. If it is `null`, the return was recorded: open the newest trip of `GET trips`. If the trip is still open, let the driver press again. Repeating is safe: the server answers with the same trip and records nothing twice.
- Do not queue the return offline and send it later. It must use the position at that moment.
- **A new order arrives at the same moment.** If it was assigned first, the return answers 409 `orders_open`: reload and show the order. If the return came first, the order belongs to a **new trip** with another `id`. Replace the whole trip state by `id`; never merge the new order into the finished trip and never reopen it.
- After every `driver.*` notification or live event about orders or trips, on app resume and after a reconnect, reload `GET trip` and `GET orders/active`.
- `driver.trip_return_requested` (the administrator asks for the return) stays: `return.required` becomes true, the action is still "Return to office", with the same rules.

## 7. Settlement request

A button "Request settlement" / «طلب تسوية» on the cash screen: `POST /api/v1/driver/cash/settlements`, no body. The server calculates the balance; the app never decides that it is zero.

```json
{ "data": {
    "message": "Settlement completed automatically. No outstanding amounts are due.",
    "outcome": "completed_automatically",
    "settlements": [ {
      "id": 2, "business_date": "2026-12-30", "currency": "SYP",
      "expected_amount": "0.00", "received_amount": "0.00", "written_off_amount": "0.00", "remaining_amount": "0.00",
      "status": "settled", "status_label": "Settled",
      "restaurant_paid_amount": "0.00", "reimbursement_due_amount": "0.00",
      "completed_automatically": true, "completion_label": "Automatic settlement — zero balance",
      "requested_at": "2026-12-29T21:55:48+00:00", "settled_at": "2026-12-29T21:55:48+00:00", "note": null } ],
    "unresolved": [] },
  "status": true, "error": null, "statusCode": 200 }
```

| `outcome` | What the app does |
|---|---|
| `completed_automatically` | Show `message` as a **success** at once. No "waiting for approval", no payment confirmation, no further step |
| `already_settled` | Show `message`. Nothing new was created |
| `pending_review` | Show `message` and the list `unresolved[].label` (with `count`). The administration settles as today |

After every 200, reload `GET cash/summary` and `GET cash/settlements`.

```json
{ "data": {
    "message": "Your settlement request was sent to the administration for review.",
    "outcome": "pending_review",
    "settlements": [ { "id": 1, "business_date": "2026-12-30", "currency": "SYP", "expected_amount": "18.00",
      "remaining_amount": "18.00", "status": "open", "status_label": "Open", "reimbursement_due_amount": "0.00",
      "completed_automatically": false, "completion_label": null, "settled_at": null } ],
    "unresolved": [ { "code": "trip_earnings_unsettled", "label": "Trip earnings not paid yet", "count": 1 } ] },
  "status": true, "error": null, "statusCode": 200 }
```

- `unresolved[].code`: `cash_to_collect` (an active order still has cash to collect), `restaurant_payment_pending`, `restaurant_payment_hold`, `trip_earnings_unsettled`. Unknown codes: show the label.
- `unresolved` can be empty with `pending_review`: there is an amount due. `remaining_amount` is what the driver hands over; `reimbursement_due_amount` is what WAFFRLI owes the driver. Show each only when it is not zero, using the string as received.
- The balance can be zero and the outcome still `pending_review`, because something is unresolved. Always follow `outcome`.
- **History:** the same fields are in `GET cash/settlements`. When `completed_automatically` is true, show `completion_label` as a small badge. `status`: `open`, `settled`, `disputed`.
- One request at a time. After a timeout, reload the two GETs; repeating is safe and creates no second settlement.

## 8. Texts (ARB)

| Key | Arabic | English |
|---|---|---|
| `returnToOffice` | العودة إلى المكتب | Return to office |
| `returnConfirm` | سيتم إنهاء الرحلة وتسجيل مسافة العودة من موقعك الحالي. متابعة؟ | The trip will end and the return distance from your current position will be recorded. Continue? |
| `returnBlockedHint` | أكمل جميع طلباتك أولاً. المتبقي: {count} | Complete all your orders first. Remaining: {count} |
| `deliveryDistance` | مسافة التوصيل | Delivery distance |
| `returnDistance` | مسافة العودة | Return distance |
| `totalDistance` | إجمالي المسافة | Total distance |
| `returnPending` | تُسجَّل تلقائياً لاحقاً | Will be recorded automatically |
| `incompleteTrips` | مسافة العودة غير مسجلة في {count} من الرحلات | The return distance is not recorded for {count} trips |
| `requestSettlement` | طلب تسوية | Request settlement |
| `remainingToHandOver` | المبلغ المطلوب تسليمه | Amount to hand over |
| `reimbursementDue` | مبلغ مستحق لك | Amount due to you |

Use ICU plurals for `{count}`. The server's own texts, for tests: `orders_open` «لديك طلبات لم يتم إكمالها بعد. يرجى إكمال جميع طلباتك قبل العودة إلى المكتب.»; automatic settlement «تمت التسوية تلقائياً، لا توجد مبالغ مالية مستحقة.»; pending distance «انتهت الرحلة. سيتم تسجيل مسافة العودة إلى المكتب تلقائياً عند توفر خدمة الطرق.»

## 9. Compatibility

- **New app, old backend** (`unfinished_orders` missing): keep the previous return flow for a trip with `phase: "returning"`, use `distances.delivery_actual_m` and `return_locked_m`, and hide "Request settlement" when the POST answers 404 or 405.
- **New backend, trip that was returning at the update:** it may appear once with `phase: "returning"`. Show "Return to office" as "End trip" (`finish_trip` in `allowed_actions` → `POST trip/finish`). It completes with its recorded distance.
- **Old app, new backend:** `trip/arrived-office` and `trip/finish` after a return answer 200 with the same completed trip. Do not call them in the new flow.
- Self-pickup orders (the customer collects from the restaurant) never reach this app. Nothing to build.

## 10. Tests

1. Button: hidden, enabled and disabled in every row of section 2; not enabled when one visible order is done but `unfinished_orders` is 1.
2. 409 `orders_open` for one and several orders: message, number, reload.
3. All orders done → 200: message, three distances, active trip cleared, history reloaded; no "arrived at office" step.
4. GPS: good fix, no permission, timeout → `{}`, simulated, inaccurate → 422 with "Try again".
5. `pending_routing`: trip completed, no zero shown, no repeated request; later the history shows the distance.
6. Double tap sends one request. Timeout with the return recorded, and with it not recorded.
7. New order before the return (409) and after it (a new trip id; the finished trip unchanged).
8. History: `from`/`until`, totals from the server with several pages, `incomplete_trips`, `null` values.
9. Settlement: `completed_automatically` (success at once, no approval text), `already_settled`, `pending_review` with an amount to hand over, with a reimbursement, and with a zero balance but unresolved items; badge in history; double tap; timeout.
10. Money strings are shown unchanged; no `double`.
11. Arabic RTL and English LTR, large text, narrow screens.
12. Full regression: sign-in, device takeover, `session/bind`, live channel, offers, several orders in one trip, store arrival and readiness, restaurant payment and holds, late restaurant payments, cash collection, photo, cancellation, GPS reporting, notifications, version check, logout.

Finish with: changed files, test results as they really are, and screenshots of the return summary, the refusal and the automatic settlement in both languages.
