# WAFFRLI: Phase 7.1 driver mobile handoff (2026-12-26)

For the Flutter driver app. It answers `WAFFRLI_PHASE_7_1_BACKEND_REPLY.md`. The customer app needs one small change that does not depend on the backend (section 6).

- **State:** merged into `main` on 2026-12-26 (`55f19c6`). Two later additions: `WAFFRLI_PHASE_7_1_FINAL_BACKEND_REPLY.md`.
- **Examples:** real responses from an isolated test with synthetic data.
- **Compatibility:** no field was removed or renamed. One behaviour changed: confirming can now be refused with a new code (section 2).
- **Older backend:** if `on_hold` is missing, behave as today.

## 1. Restaurant payment on hold

You were right: the second driver was told to pay while the first one's claim was waiting. Now the server stops the payment.

New fields in `payment.restaurant_payment` (`orders/active`, `orders/{id}`, `orders/history`, and every answer with an order):

| Field | Meaning |
|---|---|
| `on_hold` (bool) | the driver must **not** pay the restaurant now |
| `hold` (object or `null`) | `reason`, `message` (translated), `since`, `claimed_by_me` |
| `confirmed_by_me` (bool or `null`) | whether the recorded payment is this driver's; `null` while none is recorded |

`status` stays `pending` and `can_confirm` becomes `false`, so older apps do not offer the button.

| `hold.reason` | Situation | Ends when |
|---|---|---|
| `claim_under_review` | a claim for this order waits for an administrator | it is approved (`status: confirmed`) or rejected |
| `previous_driver_check` | the order came from another driver, and nobody knows yet whether that driver paid. Their phone may still be offline | the operations team answers, or that driver's claim arrives |

Treat an unknown `reason` like the others: `on_hold` decides.

```json
{
  "required": true,
  "status": "pending",
  "amount": null,
  "confirmed_at": null,
  "confirmed_by_me": null,
  "can_confirm": false,
  "on_hold": true,
  "hold": {
    "reason": "claim_under_review",
    "message": "Another driver may already have paid the restaurant. Do not pay. The operations team is checking it.",
    "since": "2026-12-29T10:05:00+00:00",
    "claimed_by_me": false
  }
}
```

Before any claim arrived:

```json
{
  "required": true,
  "status": "pending",
  "amount": null,
  "confirmed_at": null,
  "confirmed_by_me": null,
  "can_confirm": false,
  "on_hold": true,
  "hold": {
    "reason": "previous_driver_check",
    "message": "The previous driver may already have paid the restaurant. Do not pay. Contact operations.",
    "since": "2026-12-29T10:00:00+00:00",
    "claimed_by_me": false
  }
}
```

After the approval of the first driver's claim, seen by the second driver:

```json
{
  "required": true,
  "status": "confirmed",
  "amount": "6.00",
  "confirmed_at": "2026-12-29T10:05:00+00:00",
  "confirmed_by_me": false,
  "can_confirm": false,
  "on_hold": false,
  "hold": null
}
```

**What the app has to do**

1. While `on_hold` is true: hide "Pay the restaurant" and its amount as an instruction, and show `hold.message` with a button to operations (`GET support`).
2. Offer **"I already paid"**. It sends the claim (section 3).
3. With `claimed_by_me: true`, show "Your payment is under review" and no button.
4. Do not block pickup or delivery. The hold concerns only the payment.
5. Reload the order on the two new messages (section 4), when the app returns to the foreground, and before showing the payment screen. Offline, say that the state may be old.

The server cannot stop cash from changing hands. A driver who is offline does not see a new hold, so the text on the payment screen should ask them to check with the restaurant first when the order came from another driver.

## 2. New refusal: `restaurant_payment_on_hold`

`POST orders/{id}/restaurant-payment` answers 409 while the payment is on hold. Nothing is recorded. `data` holds the current state.

```json
{
  "data": {
    "restaurant_payment": {
      "required": true,
      "status": "pending",
      "amount": null,
      "confirmed_at": null,
      "confirmed_by_me": null,
      "can_confirm": false,
      "on_hold": true,
      "hold": {
        "reason": "previous_driver_check",
        "message": "The previous driver may already have paid the restaurant. Do not pay. Contact operations.",
        "since": "2026-12-29T10:00:00+00:00",
        "claimed_by_me": false
      }
    }
  },
  "status": false,
  "error": "Do not pay the restaurant now: it may already have been paid. If you already paid, send your payment for review and contact operations.",
  "statusCode": 409,
  "error_code": "restaurant_payment_on_hold"
}
```

- **From the offline queue:** the driver pressed "paid" before knowing about the hold, so the money is probably out. **Do not drop the request.** Send the claim with the same `operation_id`, as you already do for `restaurant_payment_not_allowed`.
- **From a live tap:** show the message and offer "I already paid".

Also changed: a confirmation that arrives while the order is being moved to another driver now answers 404, as it does after the move. Send the claim, as today.

## 3. Claims

`POST restaurant-payment-claims` is unchanged, with one addition: it is accepted for the driver's **own active order while the payment is on hold**. `restaurant_payment_still_possible` comes only when the normal confirmation is possible.

**New:** `GET /api/v1/driver/restaurant-payment-claims/{id}` reads one own claim. Another driver's claim is 404. You no longer need to search the list.

```json
{
  "data": {
    "claim": {
      "id": 1,
      "order_id": 1,
      "order_number": "WFDEMO02",
      "currency": {
        "code": "USD",
        "symbol": "$",
        "decimals": 2,
        "denomination": null
      },
      "amount": "6.00",
      "operation_id": "3f0b6f0e-6a7e-4b55-9d0a-0e5a4a3c1f11",
      "paid_at": "2026-12-29T09:55:00+00:00",
      "note": "No signal in the shop",
      "status": "pending",
      "status_label": "Pending",
      "submitted_at": "2026-12-29T10:05:00+00:00",
      "reviewed_at": null,
      "submitted_by_operations": false,
      "review_note": null
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

- `submitted_by_operations` (new, bool): the operations team entered the claim for the driver. `operation_id` is then the server's, so match by `order_id`.
- If the driver's own request arrives later, it returns that claim with `replayed: true`: done.

**`replayed: true` on a confirmation.** Read `order.payment.restaurant_payment.confirmed_by_me`:

| Value | Meaning | Action |
|---|---|---|
| `true` | this driver's payment is recorded | done |
| `false` | another driver's payment is recorded | if this driver really paid too, send the claim: the restaurant was paid twice and an administrator must know |

You no longer need a claim only to find out whose payment it is.

## 4. Notifications

| Event | To | Action |
|---|---|---|
| `driver.restaurant_payment_on_hold` (new) | the driver who has the order | do not pay; reload the order |
| `driver.restaurant_payment_released` (new) | the driver who has the order | the payment is possible again; reload the order |
| `driver.restaurant_payment_covered` | the driver who has the order | unchanged: already paid |
| `driver.restaurant_payment_claim_approved`, `…_rejected` | the driver who claimed | unchanged; open the claim by `claim_id` |

Stored notifications now have `claim_id` (`null` for all others):

```json
{
  "id": "08eaa83b-99f4-488f-965a-5e2bc6fc44af",
  "type": "driver.restaurant_payment_claim_approved",
  "event": "driver.restaurant_payment_claim_approved",
  "order_id": 1,
  "order_number": "WFDEMO02",
  "trip_id": null,
  "claim_id": 1,
  "message": "Your restaurant payment for WFDEMO02 was approved.",
  "read_at": null,
  "created_at": "2026-12-29T10:05:00+00:00"
}
```

Push of the new message:

```json
{
  "title": "دفعة المطعم",
  "body": "الطلب WFDEMO02: لا تدفع للمطعم الآن، ربما دُفع له مسبقاً. افتح الطلب.",
  "data": {
    "event": "driver.restaurant_payment_on_hold",
    "order_id": "1",
    "order_number": "WFDEMO02"
  }
}
```

`notification_id` is sent too, as with every push. The first driver's name is never sent.

## 5. Error codes

| Status | `error_code` | Endpoint | New |
|---|---|---|---|
| 409 | `restaurant_payment_on_hold` | confirm | yes |
| 409 | `restaurant_payment_already_confirmed` | confirm (other amount), claim | |
| 409 | `restaurant_payment_not_allowed`, `restaurant_payment_not_applicable` | confirm | |
| 409 | `restaurant_payment_still_possible`, `restaurant_payment_claim_exists`, `operation_id_reused` | claim | |
| 422 | `restaurant_payment_amount_mismatch`, `restaurant_payment_currency_mismatch` | both | |
| 404 | none | confirm: not this driver's order now. Claim: never this driver's order. Read: not this driver's claim | |

## 6. Your other points

| Point | Answer |
|---|---|
| 1.3: a driver paid, did not press "paid", and the order left the phone | An administrator enters it on the order ("Driver paid the restaurant"). It becomes a claim that still needs a decision. In the app, send the driver to operations |
| Order attempt kept after the server ended the session | Written into the policy draft as you described it. **The owner approved the limit of 7 days (2026-12-26).** Customer app: delete the attempt at the first opening after 7 days from the attempt, also when nobody is signed in and when the owner is unknown. Tell us the version that does it; the sentence is published with it |
| Late payment kept on the driver's phone; deletion time of claims on the server | Added to the draft. There is no deletion time; the owner decides |
| Is `d02c9c5` in production? | It is merged, and `main` is ahead of it. We have no proof of the deployment. Your sign (`readiness_tracked` in an active order) is right. For this version: `on_hold` in `restaurant_payment` |
| Support contacts, test server with FCM | Still with the owner |
