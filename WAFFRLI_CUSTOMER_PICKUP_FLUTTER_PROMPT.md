# PROMPT B — WAFFRLI Customer Flutter app: collect the order from the restaurant

You are working on the existing WAFFRLI **customer** Flutter app (Arabic RTL first, English LTR). Customers can now order through WAFFRLI and collect the order themselves from the restaurant, without a driver. Implement exactly what is described here, with tests. Delivery, packages with their original price and savings, offers, WAFFRLI PLUS, wallet, addresses, cancellation and ratings stay as they are. Use only the endpoints, fields and codes below. If something is missing, ask; do not invent it.

## 0. General

- API: `{API_BASE}/api/v1/customer/…`. Same token, headers and envelope `{"data", "status", "error", "statusCode"}` as today, with `"error_code"` on many refusals. Show `error`; decide on the status and `error_code`.
- Money values are **strings** in the displayed denomination. Show the server's numbers; never calculate a total, a discount or a fee.
- There is one cart per branch and one order per cart, as today. Self-pickup uses the same cart and the same checkout.
- Contract: `backend/docs/waffrli/openapi/waffrli-api.yaml`. Bruno: `backend/api-tests/bruno/WAFFRLI-Customer/10 Checkout/Checkout - pickup from the restaurant.bru`.
- Every branch starts with self-pickup **off**. Until an administrator switches it on, the app must look exactly as it does today.

## 1. Which branches offer it

Branch objects of `GET branches` and `GET branches/{branch}` carry:

```json
"fulfillment": { "delivery": true, "pickup": true, "estimated_preparation_minutes": 20 }
```

- `pickup: true` → badge `pickupAvailable`. `delivery: false` → badge `pickupOnly`.
- `estimated_preparation_minutes` is the branch's usual time, only an estimate.
- `is_open_now` and `is_accepting_orders` apply to both methods, unchanged.
- Key missing (old backend) → treat as delivery only.
- Search results and package lists do not carry this object. Read the branch or the cart.
- Browsing the catalog needs a default address as today (409 `delivery_address_required`): the city comes from it. Only the **checkout** of a pickup order needs no address.

## 2. Cart

`GET carts`, `GET carts/{cart}` and every cart change return:

```json
"preview": { "currency": "SYP", "subtotal": "100.00", "delivery_fee": "150.16", "total": "250.16",
  "delivery_covered": true, "delivery_unavailable_reason": null, "meets_min_order": true },
"fulfillment": {
  "methods": ["delivery", "pickup"],
  "pickup": {
    "branch_id": 1, "branch_name": "Mazzeh branch", "store_name": "Shami Grill",
    "address": "Mazzeh branch, Damascus", "lat": 33.505, "lng": 36.245, "phone": "+963900550111",
    "estimated_preparation_minutes": 20,
    "quote": { "currency": "SYP", "subtotal": "100.00", "offer_discount": "0.00", "plus_discount": "0.00",
      "delivery_fee": "0.00", "total": "100.00", "meets_min_order": true } } }
```

- `preview` stays the **delivery** calculation. For pickup use `fulfillment.pickup.quote`, and nothing from `preview`.
- `fulfillment.pickup` is `null` when the branch does not offer pickup. Missing `fulfillment` → delivery only.
- `methods` is empty when the branch currently offers neither: show `noMethod` and disable checkout.
- **Several carts:** each cart is one branch and becomes one order. Show each cart with its own method and its own pickup place. Never merge two branches into one pickup.

## 3. Checkout

Title «طريقة استلام الطلب» / "How would you like to get your order?" with two choices: «توصيل إلى عنواني» / "Deliver to my address" and «استلام من المطعم» / "Pick up from the restaurant".

- Show the choice only when `methods` has both. With only `delivery`, show the screen as today. With only `pickup`, show pickup selected, with an explanation.
- First choice: `delivery` when available and possible. When the address is missing or outside the delivery area and pickup is offered, suggest pickup and let the customer decide; do not switch silently.

| | Delivery | Pickup |
|---|---|---|
| Address, coverage, delivery notes | as today | **hidden and not required**; ignore `delivery_covered` and `delivery_unavailable_reason` |
| Place | | store, branch, address, "Open in maps" (`lat`, `lng`), phone, estimated minutes |
| Amounts | `preview` | `quote`; no delivery fee line, or "0" |
| Minimum order | `preview.meets_min_order` | `quote.meets_min_order` |
| PLUS free delivery | as today | hide the switch; send no `use_free_delivery`. Nothing is used up. The PLUS merchandise discount still applies |
| Cash | "Cash on delivery" | "Cash at the restaurant" |
| Wallet and the rest in cash | as today | the same fields; the cash part is paid at the restaurant |

`POST /api/v1/customer/carts/{cart}/checkout` with the header `Idempotency-Key: <uuid>`:

```json
{ "fulfillment_method": "pickup", "pickup_branch_id": 1, "expected_total": "100.00" }
```

- `fulfillment_method`: `delivery` or `pickup`. Absent means delivery.
- `pickup_branch_id`: always send `fulfillment.pickup.branch_id` that the customer saw.
- `expected_total`: `quote.total` for pickup, `preview.total` for delivery. When the server's total differs: 409; reload the cart and ask again.
- Payment, notes, scheduled time and every other field: unchanged.
- One key per attempt. Keep the key for a retry after a timeout: the answer is then the same order with `replayed: true`. Use a **new** key when the customer changes the method or the cart.

Answer, 200 (shortened):

```json
{ "data": { "message": "Order placed.", "replayed": false, "order": {
    "id": 37, "order_number": "WF9RP8HF", "status": "pending", "status_label": "Order sent",
    "fulfillment_method": "pickup", "fulfillment_method_label": "Pickup from the restaurant",
    "pickup": {
      "stage": "submitted", "stage_label": "Order sent",
      "location": { "branch_id": 1, "branch_name": "Mazzeh branch", "store_name": "Shami Grill",
        "address": "Mazzeh branch, Damascus", "lat": 33.505, "lng": 36.245, "phone": "+963900550111",
        "estimated_preparation_minutes": 20 },
      "preparation_minutes": null, "expected_ready_at": null, "is_delayed": false, "ready_at": null, "collected_at": null,
      "payment": { "method": "cash", "method_label": "Cash at the restaurant", "currency": "SYP", "amount_due": "100.00", "collect_cash": true },
      "timeline": [
        { "key": "submitted", "label": "Order sent", "done": true, "at": "2026-12-23T09:00:00+00:00" },
        { "key": "confirmed", "label": "Order confirmed", "done": false, "at": null },
        { "key": "preparing", "label": "Preparing", "done": false, "at": null },
        { "key": "ready_for_pickup", "label": "Ready for pickup at the restaurant", "done": false, "at": null },
        { "key": "collected", "label": "Order collected", "done": false, "at": null } ],
      "server_time": "2026-12-23T09:00:00+00:00", "code": null },
    "total": "100.00", "can_cancel": true, "can_request_cancellation": false,
    "amounts": { "subtotal": "100.00", "delivery_fee": "0.00", "total": "100.00" },
    "payments": [ { "method": "cash", "method_label": "Cash at the restaurant", "amount": "100.00", "status": "pending" } ],
    "driver": null, "realtime_channel": "order.37" } },
  "status": true, "error": null, "statusCode": 200 }
```

### Refusals

| HTTP | `error_code` | What the app does |
|---|---|---|
| 422 | `pickup_not_offered` | Reload the cart; pickup was switched off. Offer delivery if available |
| 422 | `delivery_not_offered` | Reload the cart; only pickup is available |
| 422 | `pickup_branch_mismatch` | Reload the cart and show the place again |
| 422 | `below_min_order` | As today |
| 409 | `price_changed` | Reload the cart, show the new total, ask again |
| other | | store closed, product unavailable, stock, blocked customer, `checkout_conflict`: as today |

```json
{ "data": null, "status": false, "error": "This branch does not offer pickup now.", "statusCode": 422, "error_code": "pickup_not_offered" }
```

`delivery_address_required` and `delivery_not_covered` are never the reason for a refused pickup checkout.

## 4. The order

`GET orders` and `GET orders/{order}` carry `fulfillment_method`, `fulfillment_method_label` and `pickup` (`null` for delivery; missing on an old backend = delivery). `pickup.code` is **only** in `GET orders/{order}`, checkout and cancel answers, not in the list.

| `pickup.stage` | Arabic | English | Show |
|---|---|---|---|
| `submitted` | تم إرسال الطلب | Order sent | waiting for confirmation, cancel |
| `confirmed` | تم تأكيد الطلب | Order confirmed | place, code |
| `preparing` | قيد التحضير | Preparing | countdown, place, code |
| `ready_for_pickup` | جاهز للاستلام من المطعم | Ready for pickup at the restaurant | **code large**, map, amount to pay |
| `collected` | تم استلام الطلب | Order collected | time, rating |
| `cancelled` | ملغى | Cancelled | reason and refunds as today |

- Steps come from `pickup.timeline` in the order received. `confirmed` and `preparing` usually have the same time.
- Decide on `pickup.stage`, not on `status` (`accepted` covers three stages, `delivered` means collected). Show `status_label` as received.
- For pickup orders **never** show: a driver, "on the way", "arrived", a tracking map, a delivery address, a delivery fee or a driver rating (`ratings.can_rate_driver` is false). `delivery.address` holds the branch address only for old app versions.
- An unknown stage: show `stage_label`, no action.

### Countdown

While `preparing` and `expected_ready_at` is set: remaining = `expected_ready_at` − (now + clock difference), with clock difference = `server_time` − device time when the answer arrived. At zero, or when `is_delayed` is true, show `pickupDelayed` without a negative number. **The countdown never makes the order ready.** Only `ready_for_pickup` does.

### Code

- Six digits. Show it large, with Latin digits, left-to-right also in Arabic, with a screen reader label that reads digit by digit.
- Present while the order is accepted (`confirmed`, `preparing`, `ready_for_pickup`), otherwise `null`. Before `ready_for_pickup` add `codeLater`.
- Do not put it in notifications, logs, analytics, crash reports, lists or shared texts. Keep it with the order in the app's secure storage, so it can be shown without a connection, and remove it when the order ends and on logout.
- If the customer cannot open it, the restaurant or WAFFRLI support can help. The app has no other way and offers none.

### Payment

Use `pickup.payment`: `method` is `cash`, `wallet`, `mixed` or `none`. `collect_cash: true` → "Pay `amount_due` `currency` at the restaurant". `collect_cash: false` → "Already paid, nothing to pay at the restaurant".

### Cancellation

Unchanged: `can_cancel` (only while `submitted`) → `POST orders/{order}/cancel`; `can_request_cancellation` → the existing request, decided by the administration. A prepared order is never cancelled automatically because the customer is late.

## 5. Notifications and live events

Stored notifications (`GET notifications`), push and live, all with `references.order_id`, `references.order_number` and `references.fulfillment_method: "pickup"`:

| `type` | When |
|---|---|
| `order.accepted` | confirmed, preparation started |
| `order.pickup_time_changed` | the expected time changed |
| `order.ready_for_pickup` | **ready** |
| `order.pickup_reminder` | still waiting for the customer (only if the administration switched it on) |
| `order.collected` | handed over |
| `order.cancelled`, `order.refunded`, `order.cancellation_rejected` | as today |

A tap opens the order. Show the received title and text. Delivery orders keep exactly today's notifications: a restaurant's readiness is **not** announced for them.

Live event `order.pickup_changed` on `private-order.{id}` and `private-user.{id}`:

```json
{ "order_id": 37, "order_number": "WF9RP8HF", "fulfillment_method": "pickup",
  "stage": "ready_for_pickup", "stage_labels": { "ar": "جاهز للاستلام من المطعم", "en": "Ready for pickup at the restaurant" },
  "revision": 3, "expected_ready_at": "2026-12-23T09:20:00+00:00", "ready_at": "2026-12-23T09:00:00+00:00",
  "server_time": "2026-12-23T09:00:00+00:00" }
```

- `order.status_changed` still arrives for accepted, collected and cancelled, now with `fulfillment_method`. For pickup orders do not show its `status_labels`; reload the order.
- On either event, reload `GET orders/{id}`. Ignore a `revision` lower than the last one seen. Both channels may deliver the same event: reload once.
- Leave the order channel when `realtime_channel` becomes `null`.

## 6. Offline and reconnect

- Show the last loaded order with "last updated", including the code. No checkout and no cancellation offline.
- After a reconnect, on resume and on opening the screen: reload the order. As a fallback while the order is open and the screen is visible, reload every 60 seconds.
- Checkout timeout: repeat with the same `Idempotency-Key`.

## 7. Texts (ARB)

| Key | Arabic | English |
|---|---|---|
| `fulfillmentTitle` | طريقة استلام الطلب | How would you like to get your order? |
| `methodDelivery` | توصيل إلى عنواني | Deliver to my address |
| `methodPickup` | استلام من المطعم | Pick up from the restaurant |
| `pickupAvailable` | الاستلام من المطعم متاح | Pickup available |
| `pickupOnly` | استلام من المطعم فقط | Pickup only |
| `pickupPlace` | مكان الاستلام | Pickup place |
| `openInMaps` | افتح على الخريطة | Open in maps |
| `estimatedPreparation` | مدة التحضير المتوقعة: {minutes} دقيقة | Estimated preparation: {minutes} minutes |
| `readyIn` | جاهز خلال {time} تقريباً | Ready in about {time} |
| `pickupDelayed` | التحضير يحتاج وقتاً أطول. سنخبرك عندما يجهز طلبك. | Preparation is taking longer. We will tell you when your order is ready. |
| `pickupCode` | رمز الاستلام | Pickup code |
| `codeHint` | أعطِ هذا الرمز لموظف المطعم عند استلام الطلب. | Give this code to the restaurant when you collect the order. |
| `codeLater` | لا تذهب قبل أن يجهز الطلب. | Please wait until the order is ready. |
| `payAtRestaurant` | ادفع {amount} في المطعم | Pay {amount} at the restaurant |
| `alreadyPaid` | الطلب مدفوع، لا شيء للدفع في المطعم. | Already paid. Nothing to pay at the restaurant. |
| `noMethod` | هذا الفرع لا يستقبل الطلبات حالياً. | This branch is not taking orders now. |

Use ICU plurals for minutes.

## 8. Compatibility

- Missing `fulfillment`, `fulfillment_method` or `pickup` → today's delivery behaviour, no error.
- An older app version keeps ordering by delivery, because the field is absent. In an older app a pickup order (made on the website) appears as a normal order with the branch address. No forced update is needed.
- A branch without delivery refuses an old app's checkout with `delivery_not_offered` and a readable text.

## 9. Tests

1. Branch with pickup off, on, and pickup only; old backend without the fields.
2. Checkout: choice hidden with one method; pickup without an address and outside coverage; amounts from `quote`; no PLUS free-delivery switch; the exact request body; delivery request unchanged.
3. Cash, wallet, wallet and cash together; regular and PLUS customer; public offer; package with original price and savings; minimum order.
4. Every error in section 3; timeout and retry with the same key; double tap gives one order.
5. Two carts from two branches: two orders, each with its own place.
6. Every stage from JSON, unknown stage, `is_delayed`, wrong device clock; the countdown reaching zero does not show "ready".
7. Code: shown in details only, absent from lists, notifications and logs, available offline, removed at the end and on logout.
8. No driver element anywhere for a pickup order; no driver rating.
9. Cancellation before confirmation; cancellation request afterwards; cancelled with refund.
10. Notifications and events: open the right order, old `revision` ignored, duplicate event, reconnect.
11. Arabic RTL and English LTR, large text, screen reader for the code.
12. Full regression of delivery: checkout, tracking stages, addresses, packages, offers, PLUS, wallet, ratings, notifications, account deletion, version check.

Finish with: changed files, test results as they really are, and screenshots of checkout, the order while preparing and the order ready, in both languages.
