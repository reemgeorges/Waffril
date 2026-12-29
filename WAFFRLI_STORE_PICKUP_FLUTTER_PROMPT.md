# PROMPT C — WAFFRLI Store Flutter app: orders collected by the customer

You are working on the existing WAFFRLI **store** Flutter app (Arabic RTL first, English LTR). Some orders are now collected by the **customer**, without a driver. The employee confirms and prepares them as today, marks them ready, checks the customer's code, takes the cash if there is any, and confirms the handover. Implement exactly what is described here, with tests. The whole workflow for delivery orders stays as it is. Use only the endpoints, fields and codes below. If something is missing, ask; do not invent it.

## 0. General

- API: `{API_BASE}/api/v1/store/…`. Same token, headers and envelope `{"data", "status", "error", "statusCode"}` as today, with `"error_code"` on refusals. Show `error`; decide on the status and `error_code`.
- Money values are **strings** in the displayed denomination. Show them as received; never calculate.
- `allowed_actions` stays the authority for buttons. Contract: `backend/docs/waffrli/openapi/waffrli-api.yaml`. Bruno: `backend/api-tests/bruno/WAFFRLI-Store/05 Order Actions`.
- Pickup is off for every branch until an administrator switches it on. The store cannot switch it on in the app; there is no endpoint for it.

- Two rules of the first store prompt get an exception, **for pickup orders only**: there is now a handover button, and the app shows one amount, the cash to collect for this order. Delivery orders keep both rules.

## 1. Delivery or pickup

Every order of `GET dashboard`, `GET orders`, `GET orders/{order}` and of every action answer has:

| Field | Values |
|---|---|
| `fulfillment_method` | `delivery` or `pickup`. Missing (old backend) = delivery |
| `fulfillment_method_label` | text for the badge |
| `customer_pickup` | `null` for delivery, otherwise the object below |
| `pickup.progress` | for pickup orders only `customer` or `collected_by_customer`; `pickup.driver` is always `null` |

- Badge on every card, in details and in history: «استلام من المطعم» / "Pickup from the restaurant" and «توصيل» / "Delivery". Use text and icon, not only a colour.
- For pickup orders hide everything about a driver: name, vehicle, "waiting for a driver", "driver at the store".

An order that is ready (`items`, `customer_notes`, `preparation_options` as today):

```json
{ "id": 37, "order_number": "WF3AKPJE",
  "fulfillment_method": "pickup", "fulfillment_method_label": "Pickup from the restaurant",
  "branch": { "id": 1, "name": "Mazzeh branch" }, "items_count": 1,
  "fulfilment": { "state": "ready", "state_label": "Ready for pickup", "revision": 3,
    "expected_ready_at": "2026-12-23T09:20:00+00:00", "is_overdue": false,
    "ready_at": "2026-12-23T09:00:00+00:00", "collected_at": null },
  "pickup": { "progress": "customer", "progress_label": "The customer collects it", "driver": null,
    "assigned_at": null, "arrived_at_store_at": null },
  "customer_pickup": {
    "payment": { "method": "cash", "method_label": "Cash at the restaurant", "currency": "SYP",
      "amount_due": "100.00", "collect_cash": true },
    "code_required": true, "collected_at": null, "confirmed_by": null },
  "issue": null,
  "allowed_actions": ["hand_over", "report_issue"],
  "server_time": "2026-12-23T09:00:00+00:00" }
```

## 2. Steps

| Step | Endpoint | Change |
|---|---|---|
| New order, 3-minute deadline | | none |
| Confirm with the preparation time | `POST orders/{order}/confirm` `{preparation_minutes, operation_id}` | none |
| Reject | `POST orders/{order}/reject` | none. The administration decides, as today |
| Countdown, change the time | `POST orders/{order}/preparation` | none. The customer of a pickup order **sees** the expected time and is told when it changes |
| Problem | `POST orders/{order}/issue` | none |
| Ready | `POST orders/{order}/ready` `{operation_id}` | For a pickup order the **customer is notified at once**. Before sending, ask: `readyConfirmPickup` |
| **Hand over to the customer** | `POST orders/{order}/handover` | **new**, section 3 |

- Mark an order ready only when it really is. The countdown reaching zero marks nothing ready and completes nothing.
- Order states are unchanged: `awaiting_store`, `preparing`, `ready`, `collected`, `issue`, `cancelled`.
- A customer who arrives early: the order must be marked ready first.

## 3. Hand over to the customer

Show "Hand over to the customer" / «تسليم للزبون» only when `allowed_actions` contains `hand_over`. Screen, in this order:

1. Order number and items, to compare with the customer's order.
2. **Payment** from `customer_pickup.payment`:
   - `collect_cash: true` → large: "Collect `amount_due` `currency` in cash", with a checkbox "I received the amount", **not** ticked in advance.
   - `collect_cash: false` → "Paid through WAFFRLI. **Do not collect anything.**" No amount field.
   - `method: "mixed"` → part is paid from the wallet; collect only `amount_due`.
3. **Code:** six digits, numeric keyboard, Latin or Arabic digits accepted, always shown left-to-right. The customer reads it from their app. The store app never receives the correct code and cannot compare it.
4. Button "Confirm handover", enabled with six digits and, when cash is due, the ticked box.

`POST /api/v1/store/orders/{order}/handover`

```json
{ "code": "482913", "cash_received": true, "operation_id": "0b9b2a52-6f0c-4c1e-9f5e-0f6f3f1d2a77" }
```

| Field | Rule |
|---|---|
| `code` | required, at most 12 characters |
| `cash_received` | `true` only when the employee ticked the box; required to be true while `collect_cash` is true |
| `operation_id` | uuid. One per attempt with a code; keep it for a retry after a lost answer, make a new one after the code or the box changes |

Success, 200: `data.message` and the full order. The state is `collected`, `allowed_actions` is empty:

```json
{ "data": { "message": "The order was handed over to the customer.",
    "order": { "id": 37, "order_number": "WF9RP8HF", "fulfillment_method": "pickup",
      "fulfilment": { "state": "collected", "state_label": "Collected", "revision": 4, "collected_at": "2026-12-23T09:00:00+00:00" },
      "pickup": { "progress": "collected_by_customer", "progress_label": "Collected by the customer", "driver": null },
      "customer_pickup": {
        "payment": { "method": "cash", "method_label": "Cash at the restaurant", "currency": "SYP", "amount_due": "0.00", "collect_cash": false },
        "code_required": false, "collected_at": "2026-12-23T09:00:00+00:00", "confirmed_by": "store" },
      "allowed_actions": [] } },
  "status": true, "error": null, "statusCode": 200 }
```

### Refusals

| HTTP | `error_code` | What the app does |
|---|---|---|
| 422 | `pickup_code_invalid` | Show `error`; `data.attempts_left` tries remain. Clear the code, keep the ticked box |
| 429 | `pickup_code_locked` | Five wrong codes: blocked for ten minutes. Disable the form and count down `retry_after` seconds. Offer "Contact WAFFRLI" |
| 422 | `cash_confirmation_required` | Show `error` and refresh the amount from `data.payment`. It does not use up a try |
| 409 | `pickup_not_ready` | Show `error` and offer "Mark ready" when that action is allowed |
| 409 | `not_confirmed`, `order_cancelled`, `already_collected`, `taken_over` | Show `error`, reload the order, close the form. **Do not hand over a cancelled order** |
| 409 | `not_a_pickup_order` | Reload: a driver collects this order |
| 409 | `operation_id_reused` | Reload the order; make a new id before another attempt |
| 403 | | No permission for this action or branch |
| 404 | `order_not_found` | Another branch's order |
| 400 | | Missing or invalid field: show `error` |

```json
{ "data": { "attempts_left": 4 }, "status": false, "error": "The pickup code is wrong. Tries left: 4.", "statusCode": 422, "error_code": "pickup_code_invalid" }
```

```json
{ "data": null, "status": false, "error": "Too many wrong tries. Try again in 10 minutes or contact WAFFRLI.",
  "statusCode": 429, "retry_after": 600, "retry_after_source": null, "error_code": "pickup_code_locked" }
```

```json
{ "data": { "payment": { "method": "cash", "method_label": "Cash at the restaurant", "currency": "SYP", "amount_due": "100.00", "collect_cash": true } },
  "status": false, "error": "The customer still pays 100.00 SYP in cash. Confirm that you received it first.",
  "statusCode": 422, "error_code": "cash_confirmation_required" }
```

409 answers carry the current state in `data` (`order_status`, `fulfilment`, `server_time`), as for the other actions.

### Rules

- One request at a time. Double tap, two phones, repeated request: the server completes the order once. The same employee repeating a completed handover gets 200 with the same order; another account gets 409 `already_collected`. Neither is an error to alarm about: show the collected order.
- **No connection:** never treat the order as handed over. Keep the form, repeat with the same `operation_id`, or reload the order: `state: "collected"` means it was recorded. Do not queue the handover for later.
- Customer without a code: the app has no way around it. Show `noCodeHelp`; WAFFRLI can confirm with a written reason.
- Never save, log or show the code after sending.
- The customer does not come: do nothing in the app; WAFFRLI is alerted and decides. The store does not cancel.

## 4. Lists, history, counters

- `GET orders?status=ready` lists ready orders of both kinds. Group or filter them **in the app** by `fulfillment_method`; there is no server parameter for it.
- `GET orders?status=collected` is the history: show the badge and, for pickup, `customer_pickup.collected_at` and `confirmed_by` (`store` or `admin`).
- Counters of `GET dashboard` include both kinds.
- `GET orders/{order}/timeline` includes the handover; show the texts as received.

## 5. Notifications and live events

- `store.new_order`, reminders, `store.cancelled` and the others arrive as today for both kinds, without a change in their sounds.
- New: `store.collected_by_customer`: the order was handed over. Quiet, and it can be muted like the other optional ones (`collected_by_customer` in the muted list of the notification settings).
- Driver notifications never arrive for a pickup order. An unknown notification type: show its title and text and open the order.
- Live event `store.order_changed` on `private-store-account.{id}` now has `fulfillment_method`:

```json
{ "kind": "collected_by_customer", "order_id": 37, "order_number": "WF9RP8HF", "fulfillment_method": "pickup",
  "branch_id": 1, "state": "collected", "revision": 4,
  "confirmation_deadline_at": "2026-12-23T09:03:00+00:00", "expected_ready_at": "2026-12-23T09:20:00+00:00",
  "server_time": "2026-12-23T09:00:00+00:00" }
```

Reload the order; ignore a `revision` lower than the last one seen. If the handover form of this order is open and the state becomes `collected` or `cancelled`, close it with a message. After a reconnect and on resume, reload the dashboard and the open order.

## 6. Money

Cash of a pickup order is paid to the restaurant and stays there. WAFFRLI settles its share with the restaurant outside this app. The app shows only the amount to collect for this order: no commission, no balance, no settlement, no change calculator.

## 7. Texts (ARB)

| Key | Arabic | English |
|---|---|---|
| `methodPickup` | استلام من المطعم | Pickup from the restaurant |
| `methodDelivery` | توصيل | Delivery |
| `waitingForCustomer` | بانتظار الزبون | Waiting for the customer |
| `readyConfirmPickup` | سيصل إشعار إلى الزبون ليأتي ويستلم. هل الطلب جاهز فعلاً؟ | The customer will be told to come. Is the order really ready? |
| `handOver` | تسليم للزبون | Hand over to the customer |
| `enterCode` | أدخل رمز الاستلام من تطبيق الزبون | Enter the pickup code from the customer's app |
| `collectCash` | استلم {amount} نقداً من الزبون | Collect {amount} in cash from the customer |
| `cashReceived` | استلمت المبلغ | I received the amount |
| `doNotCollect` | الطلب مدفوع عبر وفرلي. لا تستلم أي مبلغ. | Paid through WAFFRLI. Do not collect anything. |
| `confirmHandover` | تأكيد التسليم | Confirm handover |
| `handoverUnknown` | لم نتأكد من تسجيل التسليم. تحقق من الاتصال ثم أعد المحاولة. | We could not confirm that the handover was recorded. Check the connection and try again. |
| `noCodeHelp` | إذا لم يستطع الزبون عرض الرمز، تواصل مع وفرلي قبل تسليم الطلب. | If the customer cannot show the code, contact WAFFRLI before handing over the order. |

## 8. Compatibility

- Missing `fulfillment_method` or `customer_pickup` → delivery, exactly as today.
- An **older store app** shows a pickup order as an ordinary order and can confirm and mark it ready, but has no handover. Until this version is installed, WAFFRLI confirms the handover in the dashboard. Tell the user that pickup should be switched on for a branch only after its phones have this version.

## 9. Tests

1. Badge and hidden driver elements in cards, details and history; missing fields = delivery.
2. Confirm, change the time, problem and reject for a pickup order; same requests as for delivery.
3. "Ready" asks first for pickup and sends once; not asked for delivery.
4. Handover with cash, wallet, mixed: text, checkbox, exact request body; "do not collect" for wallet.
5. Code: Arabic and Latin digits, RTL screen, fewer than six digits.
6. Every refusal in section 3; five wrong codes and the countdown from `retry_after`; `cash_confirmation_required`.
7. Double tap; timeout with the handover recorded and not recorded; same `operation_id` on retry; a second phone finishing first.
8. Order cancelled while the form is open; order taken over by the administration.
9. No button without `hand_over` in `allowed_actions`; an account without the permission.
10. `store.collected_by_customer`: opens the order, muted and not muted; event with an old `revision` ignored; reconnect.
11. The code is absent from logs, saved state and crash reports.
12. Arabic RTL and English LTR, large text.
13. Full regression for delivery orders: new order sound, deadline, confirm, extend, ready, driver arrival, issues, pause, notifications, password change, sessions, logout.

Finish with: changed files, test results as they really are, and screenshots of the handover with cash and without cash, and of a wrong code, in both languages.
