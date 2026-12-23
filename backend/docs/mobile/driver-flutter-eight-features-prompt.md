# PROMPT B — WAFFRLI Driver Flutter app: December 2026 enhancements

## Status of this handoff (read first)

- **Backend: implemented and tested** in the WAFFRLI Laravel backend (`reemgeorges/Waffril`, feature branch `claude/eight-features`). The examples below are **real responses** captured from that code on the demo dataset (tokens removed, long objects trimmed with `…`).
- **Production: confirm before you release.** `POST {API_BASE}/api/v1/driver/orders/{order}/restaurant-payment` must exist (an authenticated request for someone else's order answers 404 with the standard envelope, not a router 404 page/405). Orders placed before this release return `payment.restaurant_payable: null`.
- **Routing:** the locked return distance uses the server's OSRM router (`WAFFRLI_ROUTING_DRIVER=osrm`). If the router does not answer at that moment, the return is still accepted with `return_lock.status: "pending_routing"` and the server locks it on a later retry. The app must show that state; it never computes or sends a distance itself.
- **Flutter app: nothing changed yet.** Everything in “What you must build” is still to do.

---

You are working on the WAFFRLI **driver** Flutter app (Arabic RTL first, English LTR). Implement the features below end to end: API client, models, state, UI, translations and tests. Keep every existing flow working (trips with several orders, OSRM navigation, delivery offers, cash collection, settlements, notifications, app versions). Every server change is **additive**.

## 0. Common API rules (unchanged)

- **Base URL:** `{API_BASE}/api/v1/driver/` — e.g. `https://api.179-67-230-240.sslip.io/api/v1/driver/`.
- **Envelope:** `{"data": …, "status": true|false, "error": string|null, "statusCode": int}`; show `error` as is.
- **Headers:** `Accept: application/json`, `Accept-Language: ar|en`, `Authorization: Bearer <driver token>`.
- **Money:** strings in the displayed denomination of `payment.currency` (SYP: new pound, 2 decimals). Never compute money in the app.
- **Codes:** 400/422 validation, 401 token, 404 not your order/trip, 409 business conflict, 429 throttled.

## 1. Return to office with a locked distance

**Backend (done):** `POST trip/return` now accepts the driver’s **current GPS fix** and locks the return distance immediately: the server asks its road router (OSRM) for the distance from that position to the office and stores it. Payable distance = actual delivery distance + this locked return (when return pay is enabled). After that, nothing the driver does changes it — detours, stops, driving elsewhere — and **arriving at the office is optional**. Repeating the request is safe (no second calculation).

Request body (all optional; send all four together whenever you have a fix):

| field | type | notes |
|---|---|---|
| `lat` | number | −90..90 (required with `lng`) |
| `lng` | number | −180..180 |
| `accuracy_m` | number | metres, 0..10000 |
| `recorded_at` | string | ISO-8601 time of the fix (required with `lat`) |
| `is_mocked` | bool | true when the OS reports a mock location (the server refuses mocked fixes) |

Without a body the server uses your last reported position if it is recent and accurate.

Real response — `POST /api/v1/driver/trip/return` `{"lat":33.502,"lng":36.3,"accuracy_m":8,"recorded_at":"2026-12-23T19:48:22Z"}` (trip trimmed):
```json
{ "data": { "message": "Return to the office started.", "trip": {
    "id": 1, "phase": "returning",
    "current_destination": { "kind": "office", "order_id": null, "lat": 33.5, "lng": 36.3 },
    "return_lock": {
      "status": "locked", "distance_m": 2346, "duration_s": 412, "source": "osrm",
      "locked_at": "2026-12-23T19:48:22+00:00",
      "origin": { "lat": 33.502, "lng": 36.3, "source": "device", "recorded_at": "2026-12-23T19:48:22+00:00" },
      "destination": { "lat": 33.5, "lng": 36.3 },
      "straight_line_reference_m": 222 },
    "distances": { "actual_m": 222, "actual_kind": "gps_validated", "delivery_actual_m": 222, "return_actual_m": 0,
                   "post_return_actual_m": 0, "return_locked_m": 2346, "estimated_m": null, "estimated_kind": null,
                   "return_estimated_m": null, "payable_m": null, "payable_basis": null },
    "allowed_actions": [ "arrived_at_office", "finish_trip" ], … } },
  "status": true, "error": null, "statusCode": 200 }
```

`return_lock` types: `status` `"locked" | "pending_routing"` (null when not returning); `distance_m` int|null; `duration_s` int|null; `source` string|null (`osrm`); `locked_at` ISO string|null; `origin {lat, lng, source: "device" | "last_reported", recorded_at}`; `destination {lat, lng}`; `straight_line_reference_m` int|null (**reference only, never paid**). New `distances` fields: `delivery_actual_m`, `post_return_actual_m` (driven after the return started, informational, never paid), `return_locked_m`.

No valid position (real, `accuracy_m: 5000`):
```json
{ "data": null, "status": false,
  "error": "Your current location is needed to start the return to the office: the GPS position is not accurate enough. Move to an open area and try again.",
  "statusCode": 422 }
```
Other 422 reasons: no position, position too old, mocked location. 409: orders still open / no office configured. 404: no trip.

`pending_routing` (router unavailable): the return is accepted (200); the server retries automatically (every few minutes and when the trip ends) and never pays a straight line. A new order assigned during the return cancels the lock; delivery continues in the same trip and a new return locks again (counted once).

**Flutter (to do):**
- “Return to office” button: get a fresh fix (high accuracy, timeout ~10 s), then call `POST trip/return` with it; if no fix, call without a body. On 422 show the error with “Try again” and keep “Finish without returning” available.
- Returning screen: office destination and navigation (`GET trip/route`, unchanged); a card «مسافة العودة المعتمدة» / “Locked return distance” with `distance_m` (km, 1 decimal) and `locked_at`; for `pending_routing` show «جارٍ حساب مسافة العودة» / “Calculating the return distance” and re-read `GET trip` every 60 s while visible.
- Actions while returning: `arrived_at_office` (optional, existing endpoint) and `finish_trip` → `POST trip/finish` (existing) — show both; explain that arrival is optional.
- Never send or display a client-side distance as payable; show `straight_line_reference_m` nowhere, or only as a debug value.
- Retries: `trip/return` is idempotent — on a timeout retry the same request.

## 2. Restaurant payable and payment confirmation at pickup

**Backend (done):** every order now tells the driver how much to pay the restaurant at pickup, and the driver confirms it once.

Real `payment` block from `GET /api/v1/driver/orders/{order}` (assigned order, cash):
```json
"payment": {
  "currency": { "code": "SYP", "symbol": "ل.س", "decimals": 2, "denomination": "new" },
  "order_total": "865.16",
  "prepaid_amount": "0.00",
  "cash_to_collect": "865.16",
  "restaurant_payable": "572.00",
  "restaurant_payment": { "required": true, "status": "pending", "amount": null, "confirmed_at": null, "can_confirm": true },
  "cash_collected": "0.00"
}
```
Types: `restaurant_payable` string|null (null for orders placed before this release → hide the restaurant section); `restaurant_payment.required` bool; `status` `"pending" | "confirmed" | "not_applicable"`; `amount` string|null; `confirmed_at` ISO|null; `can_confirm` bool. `cash_to_collect` and `prepaid_amount` keep their meaning (what the customer pays). `allowed_actions` is unchanged (`["pickup", "report_problem"]` here) — use `restaurant_payment.can_confirm` for the new button. Delivery offers (`GET offers/current`, `GET offers/{offer}`) also carry `payment.restaurant_payable`.

`POST orders/{order}/restaurant-payment` — body `{ "amount": "572.00", "currency": "SYP", "operation_id": "<uuid>" }` (`amount` required string; `currency` optional ISO code, must be the order currency; `operation_id` optional uuid).

Real success:
```json
{ "data": { "message": "Restaurant payment confirmed.", "replayed": false,
            "order": { …, "payment": { …, "restaurant_payment": { "required": true, "status": "confirmed", "amount": "572.00",
                                                                     "confirmed_at": "2026-12-23T19:47:54+00:00", "can_confirm": false } } } },
  "status": true, "error": null, "statusCode": 200 }
```
Repeating the same request → 200 with `"replayed": true` (nothing recorded twice). Wrong amount (real):
```json
{ "data": null, "status": false,
  "error": "The amount must equal the restaurant payable: 572.00 SYP. If the restaurant asked for a different amount, report a problem.",
  "statusCode": 422 }
```
409: not applicable (older order), after delivery/cancellation, or already confirmed with another amount. 404: not your order.

**Flutter (to do):**
- Order screen (assigned / picked up / arrived): a “Pay the restaurant” card showing `restaurant_payable` with the currency, and a button «تأكيد الدفع للمطعم» / “Confirm restaurant payment” when `can_confirm` is true. Confirmation dialog repeats the amount; send exactly `restaurant_payable` (never a typed amount). After success show «تم الدفع للمطعم» with `confirmed_at`.
- Do not block “Picked up” on it (older flows keep working), but remind the driver if they pick up without confirming.
- Keep the customer section exactly as today: “Collect from customer” = `cash_to_collect`, “Prepaid” = `prepaid_amount`. Never mix the restaurant amount into what the customer pays.
- If the restaurant asks for a different amount: use the existing “Report a problem” flow; do not send another amount.
- Offline: store the pending confirmation with its `operation_id` and send it when back online; the server de-duplicates.

## 3. Package lines in orders

**Backend (done):** an order item may be a store package (bundle). Items gain `package_contents` (null for normal products):
```json
{ "name": "Family box", "quantity": 1, "notes": null, "options": [],
  "package_contents": [
    { "name": "Chicken shawarma wrap", "quantity": 2, "options": [ "Saj bread", "Garlic sauce" ] },
    { "name": "Kebab plate", "quantity": 1, "options": [] } ] }
```
(`quantity` inside `package_contents` is already multiplied by the package quantity.) Real product item for comparison: `{"name": "Chicken shawarma wrap", "quantity": 2, "notes": null, "options": [{"group": "Bread", "option": "Saj bread", "quantity": 1}, …], "package_contents": null}`.

**Flutter (to do):** show the contents under a package line as a checklist at pickup (badge «باقة»). Model field `packageContents` nullable.

## 4. Cash settlement (information)

The daily cash settlement now subtracts the restaurant payments you confirmed from the customer cash you collected; if you paid restaurants more than you collected (e.g. prepaid orders), the office owes you a **reimbursement** (recorded by an admin; it is not a trip earning). No new driver endpoint. If you show a settlement summary, label restaurant payments separately from customer cash and from trip earnings.

## 5. Notifications and realtime (unchanged events)

- Push (FCM `data.event`), realtime `notification.created` / `order.status_changed` on `private-driver.{id}`, stored `GET notifications`; de-duplicate on `notification_id`.
- Trip: `driver.trip_return_requested` (an admin asks you to return — use the same return flow; the lock applies) and `driver.trip_closed`. Re-read `GET trip` on either.
- Orders: `driver.order_assigned` during a return means delivery resumes in the same trip (the lock is cancelled; re-read `GET trip` and `GET orders/active`).
- Marketing campaigns may target drivers: existing `marketing.message` notification, shown like other stored notifications.

## 6. Translations (add to ar/en)

| key | ar | en |
|---|---|---|
| lockedReturnTitle | مسافة العودة المعتمدة | Locked return distance |
| lockedReturnPending | جارٍ حساب مسافة العودة | Calculating the return distance |
| lockedReturnHint | المسافة ثابتة ولا تتغير بعد الآن، والوصول إلى المكتب اختياري | This distance is fixed now; arriving at the office is optional |
| finishTrip | إنهاء الرحلة | Finish trip |
| locationNeeded | نحتاج موقعك الحالي لبدء العودة | We need your current location to start the return |
| restaurantPayable | المبلغ المستحق للمطعم | Pay the restaurant |
| confirmRestaurantPayment | تأكيد الدفع للمطعم | Confirm restaurant payment |
| restaurantPaid | تم الدفع للمطعم | Restaurant paid |
| restaurantPaymentReminder | لم تؤكد الدفع للمطعم بعد | You have not confirmed the restaurant payment yet |
| packageBadge | باقة | Package |
| packageContents | محتويات الباقة | Package contents |

## 7. Acceptance scenarios

1. Deliver all orders, tap Return: a fresh fix is sent; the screen shows the locked distance; driving a detour and then finishing without reaching the office keeps the same distance on the trip.
2. Tap Return twice (or retry after a timeout): one lock, same distance.
3. Return with GPS off / inaccurate: the 422 message appears; “Try again” and “Finish without returning” work.
4. Server router down: the return shows “Calculating…”, then the locked distance appears after a later refresh.
5. A new order is assigned while returning: the app switches back to delivery in the same trip; returning again shows a new locked distance.
6. Admin requests a return: the notification opens the trip; the return flow is the same.
7. Assigned order with `restaurant_payable`: confirm once → status confirmed; a second tap does nothing new; `cash_to_collect` unchanged; an older order without `restaurant_payable` shows no restaurant card.
8. Offline confirmation is queued and sent once on reconnect.
9. A package line shows its contents checklist at pickup.
10. Arabic RTL and English LTR are correct; amounts and distances render LTR inside Arabic text.
