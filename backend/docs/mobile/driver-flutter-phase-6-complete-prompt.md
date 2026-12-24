# PROMPT — WAFFRLI Driver Flutter app: store preparation (Phase 6)

You are working on the existing WAFFRLI **driver** Flutter app (Arabic RTL first, English LTR). Stores now confirm each order with a preparation time and mark it ready. Show this to the driver, add one action ("I'm at the store"), handle a pickup that is refused because the food is not ready, and show whether an arrival at the office was confirmed by GPS (section 10). **Everything else stays exactly as it is.** Use only the endpoints, fields, events and codes below; when something is missing, ask.

- API: `{API_BASE}/api/v1/driver/…`, for example `https://api.179-67-230-240.sslip.io/api/v1/driver/orders/active`. Same token, headers (`Accept`, `Accept-Language: ar|en`, `Authorization: Bearer`), envelope `{"data", "status", "error", "statusCode"}` and limits as today. Refusals may carry `"error_code"`; show `error`, branch on the status and `error_code` only.
- Before release: an order from `GET orders/active` must contain the key `preparation`. If the key is missing, the backend release is not deployed yet; the app must work in that case too (section 9).
- Contract: `backend/docs/waffrli/openapi/waffrli-api.yaml`, Bruno collection `backend/api-tests/bruno/WAFFRLI-Driver`.

## 1. What changes and what does not

| Changes | Stays exactly the same |
|---|---|
| New nullable object `preparation` in orders and offers | Order statuses `assigned → picked_up → driver_arrived → delivered`, and `cancelled` |
| New action `arrived_at_store` and its endpoint | `arrived` ("I'm at the **customer**"), after pickup |
| `pickup` may answer 409 `order_not_ready` | Restaurant payment, cash collection, photo, settlements, earnings: no field, amount or rule changed |
| Two new fields in `return` of a trip; codes `not_at_office` and `account_inactive` | All other trip fields and rules |
| Four new notifications, one new live event | Trips, several orders in one trip, return to the office, locked return distance |
| | GPS recording and sending, distances, offers and their countdown, navigation, availability, version check |

- The driver **never marks an order ready** and never changes the preparation time. There is no such endpoint; do not add such a button.
- Preparation belongs to **one order**, not to the trip. In a trip with several orders each has its own state.
- Nothing new is recorded about the driver's position. "I'm at the store" is a button press without coordinates.

## 2. The object `preparation`

In every order of `GET orders/active`, `GET orders/{id}`, `GET orders/history`, and in the answers of the order actions:

```json
"preparation": {
  "state": "preparing", "state_label": "Preparing", "revision": 2,
  "preparation_started_at": "2026-12-24T20:01:11+00:00",
  "expected_ready_at": "2026-12-24T20:21:11+00:00",
  "is_overdue": false, "ready_at": null,
  "pickup_progress": "assigned", "pickup_progress_label": "Driver assigned",
  "arrived_at_store_at": null,
  "can_pick_up": false, "pickup_blocked_reason": "order_not_ready",
  "server_time": "2026-12-24T20:01:18+00:00"
}
```

| Field | Type | Meaning |
|---|---|---|
| `preparation` | object or **null** | null for orders approved before this release, and when nothing is tracked: behave as today |
| `state` | `preparing\|ready\|collected` (others possible) | `state_label` is the translated text |
| `revision` | int | grows with every change; ignore older data |
| `preparation_started_at`, `expected_ready_at`, `ready_at`, `arrived_at_store_at` | ISO-8601 or null | |
| `is_overdue` | bool | the time has passed and the order is not ready |
| `pickup_progress` | `assigned\|en_route\|arrived_at_store\|collected` | |
| `can_pick_up` | bool | false: pickup would be refused now |
| `pickup_blocked_reason` | `order_not_ready` or null | |
| `server_time` | ISO-8601 | section 6 |

`ready_at` may stay null on a collected order (an administrator allowed the pickup, or the store works without the app). Never fill it in yourself.

An **offer** (`GET offers/current`, `GET offers/{id}`) has a short form or null:

```json
"preparation": { "state": "preparing", "state_label": "Preparing", "expected_ready_at": "2026-12-24T20:21:11+00:00", "ready_at": null, "server_time": "2026-12-24T20:01:18+00:00" }
```

Show it on the offer card: "Ready" or "Ready at 23:21 (in about 20 min)". The offer's own countdown (`expires_at`, `server_now`) and accept/reject are unchanged.

## 3. New: arrived at the store

`POST orders/{order}/arrived-at-store`, no body, bearer token.

- Offered when `allowed_actions` contains `arrived_at_store` (assigned to you, not collected, not yet pressed). Only then show the button.
- Answer 200: `{"data": {"message": "…", "order": { …the full order… }}}` with `preparation.pickup_progress = "arrived_at_store"`, `arrived_at_store_at` set, the action gone, and **`status` still `assigned`**.
- Repeating it is safe: same answer, the first time stays, the store is told once.
- 404: not your order any more (reassigned). 409 `already_collected`, `order_cancelled`: reload the order.
- 409 `not_tracked`: the order has no preparation data; hide the button.

**Do not mix it up with the existing `POST orders/{order}/arrived`:**

| | `arrived-at-store` (new) | `arrived` (existing) |
|---|---|---|
| Where | restaurant, before pickup | customer, after pickup |
| Action name | `arrived_at_store` | `arrived` |
| Order status | does not change | becomes `driver_arrived` |
| Who is told | store and WAFFRLI | customer |
| Label | «وصلت إلى المتجر» / "I'm at the store" | as today |

Opening the navigation to the store (`GET orders/{order}/route`, unchanged) also tells the store that the driver is on the way. The app does nothing extra for this.

## 4. Pickup

`POST orders/{order}/pickup` is unchanged. New is one refusal, when the store works with its app and has not marked the order ready:

```json
{ "data": { "order_id": 42, "order_number": "WF2V89F7", "order_status": "assigned",
    "fulfilment": { "state": "preparing", "state_label": "Preparing", "revision": 2, "expected_ready_at": "2026-12-24T20:21:11+00:00", "is_overdue": false, "ready_at": null, "…": "…" },
    "server_time": "2026-12-24T20:01:18+00:00" },
  "status": false, "error": "The store has not marked this order ready yet. Wait at the store or contact operations.",
  "statusCode": 409, "error_code": "order_not_ready" }
```

- `can_pick_up: false`: keep the pickup button visible but quiet, with the reason and the countdown under it. **Let the driver press it anyway**: the server decides, the press tells WAFFRLI that a driver is waiting, and your data may be old.
- After `order_not_ready`: a sheet with the message, the countdown, "Call the store" (`branch.phone`, if present), "Report a problem" (existing `POST orders/{order}/problems` with `branch_delay`), and "Try again". Reload the order. Never retry automatically.
- An administrator can allow the pickup without readiness: the notification `driver.order_pickup_authorized` arrives, `can_pick_up` becomes true while `state` is still `preparing`. So decide by `can_pick_up`, not by `state`.
- Confirming the payment to the restaurant (`POST orders/{order}/restaurant-payment`) keeps its own rules and place in the flow. Do not connect it to readiness.

## 5. Notifications and live events

New notifications, in the existing list (`GET notifications`), over the socket and as push. FCM `data` (strings, null values missing):

```json
{ "event": "driver.order_ready_for_pickup", "event_id": "…", "order_id": "42", "order_number": "WF2V89F7",
  "preparation_state": "ready", "revision": "3", "expected_ready_at": "2026-12-24T20:21:11+00:00" }
```

| `event` | Title (en) | Show |
|---|---|---|
| `driver.order_estimate_changed` | Preparation time changed for {number} | new time on the order card |
| `driver.order_ready_for_pickup` | Order {number} is ready | sound, highlight the order |
| `driver.order_preparation_overdue` | Order {number} is late | quiet |
| `driver.order_pickup_authorized` | You can collect order {number} | sound, enable pickup |

They are sent only to the driver assigned now and only until pickup; a push older than 30 minutes is dropped. A tap opens the order; if it answers 404, open the active orders with the message. **Drop duplicates by `event_id`** (push and socket carry the same one). Existing events and their handling do not change.

Live event on the existing channel `private-driver.{driverId}`: **`order.preparation_changed`**

```json
{ "kind": "ready", "order_id": 42, "order_number": "WF2V89F7", "state": "ready", "revision": 3,
  "expected_ready_at": "2026-12-24T20:21:11+00:00", "ready_at": "2026-12-24T20:18:40+00:00", "server_time": "2026-12-24T20:18:40+00:00" }
```

If `revision` is newer than yours, reload the order (`GET orders/{id}`), collecting events for 300 ms. `kind` is information only; new values may appear. The socket connection, authorization (`POST broadcasting/auth`) and all existing events stay as they are.

**Reassignment:** as today, `order.status_changed` or a 404 means the order is no longer yours: remove it, cancel its countdown and its shown notifications. The new driver starts again with `pickup_progress: "assigned"`; an earlier driver's arrival never counts for them.

## 6. Time

Keep `offset = server_time − device time at receipt` and count with it; the phone's clock may be wrong. Recalculate after resume and reconnection. At zero show "Late by m:ss" and reload once; never change the state yourself. Show clock times as the app shows them today.

## 7. Screens

- **Order card** (active list, trip): one line below the store name: "Preparing · ready in 12:40", "Preparing · late by 03:10" (red), "Ready since 20:18" (green), nothing when `preparation` is null.
- **Order before pickup**, in this order: store and navigation; preparation block (state, countdown, clock time); "I'm at the store"; restaurant payment block (unchanged); pickup.
- After pressing "I'm at the store": "The store knows you're here (20:15)".
- After pickup the preparation block disappears. The customer part of the screen is unchanged.
- Trips with several orders: each card has its own line. Do not reorder the stops by readiness.
- New texts in both languages, for example «قيد التحضير · جاهز خلال», «متأخر», «جاهز للاستلام», «وصلت إلى المتجر», «الطلب غير جاهز بعد», «اتصل بالمتجر». Colour never alone: icon and text too. Touch targets at least 48 dp.

## 8. Errors, offline, retry

| Answer | Do |
|---|---|
| 409 `order_not_ready` | section 4 |
| 409 `order_cancelled`, `already_collected` | message, reload the order and the trip |
| 409/422 without a new code | exactly as today |
| 404 | not yours any more: remove it, reload the list |
| timeout, no network | result unknown: reload the order first. `arrived-at-store` may be repeated safely; for `pickup` send again only if the action is still in `allowed_actions` |

"I'm at the store" is **not** queued offline: the store would hear about it too late. Show "No connection" and let the driver press again. The existing offline GPS queue is not touched. After every reconnection and resume: reload `GET orders/active`, `GET trip` and the open offer, as today.

## 9. Old and new backends, old and new apps

- New app, old backend: `preparation` and `arrived_at_store` are missing. Hide everything new; all flows work as today. The missing key must not cause a parsing error.
- Old app, new backend: keeps working. It shows the server's message when a pickup is refused as not ready.
- Parse defensively: unknown states, events, actions and `kind` values are ignored, all fields nullable.

## 10. Office arrival after a restart, and two codes

Every trip (`GET trip`, `GET trips`, answers of the trip actions) has two new fields in `return`:

```json
"return": { "required": false, "requested_by_admin_at": null, "started_at": "2026-12-24T18:02:11+00:00",
  "returned_at": "2026-12-24T18:20:40+00:00",
  "arrival_verification": "gps_verified", "arrival_verification_label": "Confirmed by GPS" }
```

| `arrival_verification` | Meaning | Show |
|---|---|---|
| `gps_verified` | a position inside the office radius confirmed the arrival | the label, positive |
| `admin_review` | accepted without a usable position; an administrator reviews it | the label, neutral, never as an error |
| `null` or missing | the driver never confirmed an arrival, or an older backend | nothing |

- Confirming the arrival completes the trip, so afterwards `GET trip` answers `null`. After a restart read the value from the first item of `GET trips`. Do not store your own copy as the truth.
- The value has no effect on distance or earnings. An unknown value is treated like `null`.

| Code | HTTP | When | Do |
|---|---|---|---|
| `not_at_office` | 422 | `POST trip/arrived-office` with a position too far from the office | show `error`, keep the trip open, offer "Try again" with a fresh position; "Finish trip" stays available |
| `account_inactive` | 403 | sign-in with the right password, account switched off | show `error` and how to reach WAFFRLI; no retry |

The existing `location_*` codes for an unusable position are unchanged. Never send a request without a position to get around `not_at_office`: leave the position out only when the phone has none.

## 11. Must not change (check by regression tests)

Login and tokens; offers with countdown, accept, reject; several orders in one trip; navigation; GPS start and stop, interval, accuracy filter, mock detection, offline queue and order of the points; `POST location` and trip points; return to the office with `return_lock`; the rules for arriving at the office; finishing a trip; restaurant payment and the package contents check; cash amounts, currency and denomination strings (never calculated in the app); proof photo; settlements and earnings; the "arrived at the customer" notification; version check; privacy: customer phone and address only for active orders.

## 12. Tests and acceptance

- Unit: parse `preparation` full, null, missing, with an unknown state; the offer short form; clock offset with a clock 1 hour wrong; duplicates by `event_id`; older `revision` ignored; button rules from `allowed_actions` and `can_pick_up`; `arrival_verification` with both values, null, missing and unknown.
- Widget: card and detail in all states, ar and en, light and dark, text at 200 %.
- Integration (mock server with the examples above): offer with a ready time → accept → navigate → arrived at the store → 409 `order_not_ready` → ready arrives → pickup → deliver; extended time; pickup authorized while still preparing; reassignment while the sheet is open; cancelled while waiting; two orders with different states in one trip; lost answer after `arrived-at-store`; reconnect after 10 minutes; `preparation` null; old backend; office arrival confirmed by GPS, without a position and too far away, each followed by an app restart; sign-in to an inactive account.
- On an Android 13+ phone and one iPhone, against a **test** server: push in foreground, background and after a cold start; the GPS recording of a complete trip gives the same distance with and without waiting at the store.
- All existing tests stay green and unchanged.

Accepted when: the driver sees readiness and changes within 5 seconds with the app open; the two arrival buttons can never be on the screen for the same order at the same time; a refused pickup leaves the order, the trip and the money untouched; no amount or distance is computed differently from before; analyzer without warnings.

**Deliver:** the source, a list of changed files, test results, screenshots in both languages, and a list of everything not finished.
