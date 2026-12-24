# PROMPT — WAFFRLI Customer Flutter app: compatibility with Phase 6

You are working on the existing WAFFRLI **customer** Flutter app (Arabic RTL first, English LTR).

> **No customer app change is mandatory for this backend release.** No endpoint, request, response field, status, event or notification of the customer API was added, removed or changed. One optional error code is new (`delivery_address_required`, audit point 11); its HTTP status and text are as before. Your task is an **audit with regression tests**. Change code only where the audit proves that the app breaks one of the rules below, and report each such change. Do not add features, screens or fields.

- API: `{API_BASE}/api/v1/customer/…`, for example `https://api.179-67-230-240.sslip.io/api/v1/customer/orders`. Headers `Accept: application/json`, `Accept-Language: ar|en`, `Authorization: Bearer <customer token>`. Envelope `{"data", "status", "error", "statusCode"}`, optional `error_code`.
- Contract: `backend/docs/waffrli/openapi/waffrli-api.yaml`, Bruno collection `backend/api-tests/bruno/WAFFRLI-Customer`.

## 1. What happened on the server, and the one visible effect

Stores can now confirm orders in their own app. After WAFFRLI approves an order, the store confirms it and starts preparing. Only then does the public status become `accepted`.

**Visible effect:** for these stores an order can stay `pending` a few minutes longer, and `accepted` now means that WAFFRLI **and the store** have confirmed it. The order of the statuses is unchanged.

```
pending ─▶ accepted ─▶ assigned ─▶ picked_up ─▶ driver_arrived ─▶ delivered
   └──────────┴────────────┴────────────┴── cancelled
```

| `status` | Label en / ar (from the server: `status_label`) | Meaning for the customer |
|---|---|---|
| `pending` | Pending / معلق | sent, waiting for confirmation (WAFFRLI, then the store) |
| `accepted` | Accepted / مقبول | confirmed, being prepared |
| `assigned` | Driver assigned / تم إسناد سائق | a driver is heading to the store |
| `picked_up` | Picked up / تم الاستلام من الفرع | the driver **collected the order** and is on the way |
| `driver_arrived` | Driver Arrived / وصل السائق | at the customer's address |
| `delivered` | Delivered / تم التوصيل | |
| `cancelled` | Cancelled / ملغى | |

`picked_up` is the visible collection event. "Ready for pickup" and "driver at the store" are internal and do not exist for customers.

## 2. What the customer never receives

The store's confirmation deadline and its passing, the preparation time, extensions and their reasons, "ready", rejections and problems reported by the store, notes, the driver's arrival at the store, who confirmed, store account names, dispatch advice, driver coordinates. A server test checks this at every step of an order.

So the app must **not**:

- show or guess a preparation time or a countdown;
- say "the store is late", "the store rejected" or "waiting for the store";
- derive "ready" from `assigned`, or from the time passed;
- call any `/api/v1/store/…` or `/api/v1/driver/…` address.

## 3. Audit: check each point in the code and report the result

1. **Long `pending`:** no local time limit treats a pending order as failed, hides it, places it again or asks the customer to repeat it. 10 minutes pending is normal. The text is neutral, such as "We're confirming your order" / «نؤكد طلبك الآن». A text such as "Waiting for WAFFRLI" should become neutral (text only).
2. **Cancelling:** the button follows `can_cancel` (true while `pending`, also while the store is confirming). Afterwards `can_request_cancellation` offers the request (`POST orders/{order}/cancellation-request`), never a direct cancellation. If the store confirms at the same moment, `POST orders/{order}/cancel` is refused: show `error`, reload the order, then offer the request.
3. **Status mapping:** the known values above; an unknown value shows `status_label` and never crashes.
4. **Skipped steps:** after a reload several statuses may have changed at once (`pending` → `assigned`). Build the timeline from `status_history`, not from received events.
5. **Repeated `accepted`:** if a driver is removed, the order goes back from `assigned` to `accepted`. The app follows without an error message.
6. **Notifications:** `order.accepted`, `order.assigned`, `order.picked_up`, `order.driver_arrived`, `order.delivered`, `order.cancelled`, `order.cancellation_rejected`, `order.refunded` are unchanged. `order.accepted` arrives once, after the store's confirmation. Unknown events: show title and body, do not crash.
7. **Tracking privacy (Phase 5):** no map with a driver marker, no request for driver positions, no use of `driver.location`. The order shows only `driver {first_name, vehicle_type}` or null. `tracking` in the live event means "this order channel is active", not GPS.
8. **Paused stores:** a store may pause new orders itself. The app sees what it sees today: `is_accepting_orders: false` on the branch, and checkout refuses with a message. It shows the message and keeps the cart. No reason or end time is available; do not promise one.
9. **Unavailable products:** they can change more often now. A product or package that becomes unavailable while it is in the cart is handled as today (message, line marked, checkout blocked); an order already placed never changes.
10. **Offline and resume:** the order screen reloads after reconnection and resume, and does not rely on the socket.
11. **No delivery address:** browsing (409) and checkout (422) without an address now carry `error_code: "delivery_address_required"`. If the app recognizes this case by its text or by the status alone, switch to the code and open "Add address"; keep today's behaviour when the code is missing (older backend). Sign-in to a suspended account already carries `account_suspended` (403).

## 4. API used (unchanged)

| Request | Purpose |
|---|---|
| `GET orders?scope=current\|previous&status=&from=&to=&page=` | lists |
| `GET orders/{order}` | details |
| `POST orders/{order}/cancel` | only while `can_cancel` |
| `POST orders/{order}/cancellation-request` | only while `can_request_cancellation` |
| `POST broadcasting/auth` | channels `private-user.{customerId}` and `private-order.{orderId}` |

From `GET orders/{order}` (shortened; amounts are strings and are never calculated in the app):

```json
{ "data": { "order": { "id": 8, "order_number": "WF261115-JU96J2", "status": "pending", "status_label": "Pending",
    "type": "immediate", "type_label": "Immediate", "scheduled_for": null,
    "branch": { "id": 1, "name": "Mazzeh branch", "store": { "id": 1, "name": "Shami Grill" } },
    "currency": { "code": "SYP", "symbol": "ل.س", "decimals": 2, "denomination": "new" }, "total": "1207.19",
    "can_cancel": true, "can_request_cancellation": false, "driver": null, "driver_arrived_at": null, "realtime_channel": "order.8",
    "status_history": [ { "from": null, "from_label": null, "to": "pending", "to_label": "Pending", "at": "2026-11-15T15:29:40+00:00" } ],
    "cancellation": null, "cancellation_requests": [], "…": "…" } },
  "status": true, "error": null, "statusCode": 200 }
```

Nullable as before: `scheduled_for`, `driver`, `driver_arrived_at`, `realtime_channel`, `cancellation`, `status_history[].from` and `from_label`.

Live event `order.status_changed` on both channels (reload the order; do not build the screen from it):

```json
{ "order_id": 8, "order_number": "WF261115-JU96J2", "from": "pending", "status": "accepted",
  "status_labels": { "ar": "مقبول", "en": "Accepted" }, "driver_changed": false, "tracking": false, "at": "2026-12-24T20:00:53+00:00" }
```

Push `data` (strings): `{ "event": "order.accepted", "order_id": "8", "order_number": "WF261115-JU96J2" }`, with title "Order WF261115-JU96J2" and body "Your order WF261115-JU96J2 was accepted."

Errors as today: 400 validation, 401 session ended, 403 ordering blocked, 404 not found, 409/422 business refusal (show `error`, reload), 429 (respect `Retry-After`). The codes of the store and driver apps (`order_not_ready`, `taken_over` and so on) never reach a customer.

## 5. Compatibility

- App in the stores today with the new backend: works, no update needed. Do **not** raise the minimum version for this release.
- Audited app with the old backend: works, because nothing new is used.
- The WAFFRLI website uses the same API and also needed no change.

## 6. Tests to add (or to show that they exist)

1. `pending` for 15 minutes with app restarts: the order stays visible, no second order, no error, a neutral text.
2. `pending` → `accepted`: exactly one change on the screen and one notification.
3. `pending` → `cancelled` (the store could not make it): the standard cancelled screen, with refund information only if `refunds` contains it, and no invented reason.
4. Cancel while pending works; cancel refused because the order was confirmed meanwhile → message, reload, request offered.
5. `assigned` → `accepted` → `assigned` with another driver.
6. `accepted` → `picked_up` after a missed event.
7. Unknown status, unknown event, extra unknown fields such as `"preparation": {}`: no crash **and nothing displayed**.
8. A search of the code finds no `driver.location`, no driver marker and no `/store/` or `/driver/` requests.
9. Branch paused between cart and checkout; product unavailable between cart and checkout; the only address deleted before checkout, with and without the code.
10. Arabic and English, light and dark, for every status. All existing tests stay green without changes.

Run 1–6 on a real Android phone and an iPhone against a **test** server, never with real orders.

## 7. Deliver

A table with the 11 audit points (file and line, result, change or "no change needed"), the test results, screenshots of every status in both languages, and a clear final sentence: either "No code change was necessary" or the list of changes with the rule that required each one.
