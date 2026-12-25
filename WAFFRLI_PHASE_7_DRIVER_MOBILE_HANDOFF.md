# WAFFRLI: Phase 7 driver mobile handoff (2026-12-25)

For the Flutter driver app. It answers `WAFFRLI_DRIVER_BACKEND_REPLY.md` of 2026-12-25.

- **State:** on branch `claude/driver-phase-7-followup`. Not merged and not deployed when written.
- **Examples:** real responses from an isolated test with synthetic data. The dates are the test's clock.
- **Compatibility:** all fields are additive, with one change of meaning: `preparation.expected_ready_at` can now be `null` while the state is `preparing` (section 1). The field was already nullable.
- **Older backend:** a missing field means "not known". Behave as today.

## 1. Stores without the Store application

You were right: the backend called every order late once the expected time passed, whoever was responsible for "ready". Now only a store that uses the application can be late.

| Field in `preparation` | Store with the application | Store without it, or order taken over by an administrator |
|---|---|---|
| `readiness_tracked` (new, bool) | `true` | `false` |
| `expected_ready_at` | time | **`null`**: show no countdown |
| `estimated_ready_at` (new) | same time | the administrator's estimate |
| `is_overdue` | as before | always `false` |
| `can_pick_up` | as before | `true` while assigned |
| `driver.order_preparation_overdue` | once per estimate | never |

- When `readiness_tracked` is `false`, show for example "About 20:21 (estimate)". Never show a countdown, "late", or red.
- An administrator can still mark such an order ready or change its time. The app then gets `ready_at`, or `driver.order_estimate_changed`, as before.
- `can_pick_up` still decides the pickup button.

Store with the application, late:

```json
{
  "state": "preparing",
  "state_label": "Preparing",
  "revision": 2,
  "preparation_started_at": "2026-12-27T10:00:00+00:00",
  "readiness_tracked": true,
  "expected_ready_at": "2026-12-27T10:10:00+00:00",
  "estimated_ready_at": "2026-12-27T10:10:00+00:00",
  "is_overdue": true,
  "ready_at": null,
  "pickup_progress": "assigned",
  "pickup_progress_label": "Driver assigned",
  "arrived_at_store_at": null,
  "can_pick_up": false,
  "pickup_blocked_reason": "order_not_ready",
  "pickup_authorized_by_admin": false,
  "pickup_authorized_at": null,
  "server_time": "2026-12-27T10:11:00+00:00"
}
```

Store without the application, one minute after the estimate:

```json
{
  "state": "preparing",
  "state_label": "Preparing",
  "revision": 2,
  "preparation_started_at": "2026-12-27T10:00:00+00:00",
  "readiness_tracked": false,
  "expected_ready_at": null,
  "estimated_ready_at": "2026-12-27T10:10:00+00:00",
  "is_overdue": false,
  "ready_at": null,
  "pickup_progress": "assigned",
  "pickup_progress_label": "Driver assigned",
  "arrived_at_store_at": null,
  "can_pick_up": true,
  "pickup_blocked_reason": null,
  "pickup_authorized_by_admin": false,
  "pickup_authorized_at": null,
  "server_time": "2026-12-27T10:11:00+00:00"
}
```

An offer carries the same two times (store without the application):

```json
{
  "state": "preparing",
  "state_label": "Preparing",
  "readiness_tracked": false,
  "expected_ready_at": null,
  "estimated_ready_at": "2026-12-27T10:10:00+00:00",
  "ready_at": null,
  "server_time": "2026-12-27T10:00:00+00:00"
}
```

The live event `order.preparation_changed` adds `readiness_tracked`, `estimated_ready_at` and `pickup_authorized_at`:

```json
{
  "kind": "preparation_overdue",
  "order_id": 1,
  "order_number": "WFDEMO01",
  "state": "preparing",
  "revision": 2,
  "readiness_tracked": true,
  "expected_ready_at": "2026-12-27T10:10:00+00:00",
  "estimated_ready_at": "2026-12-27T10:10:00+00:00",
  "pickup_authorized_at": null,
  "ready_at": null,
  "server_time": "2026-12-27T10:11:00+00:00"
}
```

## 2. `GET trip`: store and preparation of each order

`trip.orders[]` now has `store` and the same `preparation` object as `orders/active`. `preparation` is `null` once the order left this driver.

```json
{
  "order_id": 2,
  "order_number": "WFDEMO02",
  "sequence": 2,
  "status": "assigned",
  "status_label": "Driver assigned",
  "outcome": null,
  "attached_at": "2026-12-27T10:00:00+00:00",
  "picked_up_at": null,
  "arrived_at": null,
  "delivered_at": null,
  "store": {
    "id": 2,
    "name": "Demo store without app"
  },
  "preparation": {
    "state": "preparing",
    "state_label": "Preparing",
    "revision": 2,
    "preparation_started_at": "2026-12-27T10:00:00+00:00",
    "readiness_tracked": false,
    "expected_ready_at": null,
    "estimated_ready_at": "2026-12-27T10:10:00+00:00",
    "is_overdue": false,
    "ready_at": null,
    "pickup_progress": "assigned",
    "pickup_progress_label": "Driver assigned",
    "arrived_at_store_at": null,
    "can_pick_up": true,
    "pickup_blocked_reason": null,
    "pickup_authorized_by_admin": false,
    "pickup_authorized_at": null,
    "server_time": "2026-12-27T10:11:00+00:00"
  }
}
```

## 3. Support contacts: `GET /api/v1/driver/support`

Public, no token, 60 requests per minute and IP address. It also answers for a disabled driver. Labels follow `Accept-Language` (`ar`, `en`).

```json
{
  "data": {
    "support_phone": "+963900550190",
    "support_whatsapp": "+963900550190",
    "support_email": "support@example.com",
    "support_phones": [
      {
        "phone": "+963900550190",
        "label": "دعم السائقين",
        "is_whatsapp": true,
        "whatsapp_url": "https://wa.me/963900550190"
      },
      {
        "phone": "+963900550191",
        "label": "المكتب",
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

- Show `support_phones` in the given order. Dial `phone`; open `whatsapp_url` when `is_whatsapp` is true.
- `support_phone` and `support_whatsapp` are the single older fields. All fields can be `null`, and the list can be empty: then hide the button.
- These are the contacts WAFFRLI publishes under Platform settings > Support, the same as in the store app. Keep the last answer for offline use.

## 4. Pickup authorized by an administrator

`pickup_authorized_by_admin` (bool) and `pickup_authorized_at` (time or `null`) in `preparation`.

- They say that an administrator allowed the pickup **before** the store was ready. They stay set when the store becomes ready later.
- The server keeps them with the order. A restart, a new sign-in, a refresh, a reconnection or a new driver gives the same answer.
- Who authorized it is never sent.
- After an authorization the driver gets no delay notification. `is_overdue` still tells the truth about the kitchen.

```json
{
  "state": "preparing",
  "state_label": "Preparing",
  "revision": 3,
  "preparation_started_at": "2026-12-27T10:00:00+00:00",
  "readiness_tracked": true,
  "expected_ready_at": "2026-12-27T10:10:00+00:00",
  "estimated_ready_at": "2026-12-27T10:10:00+00:00",
  "is_overdue": true,
  "ready_at": null,
  "pickup_progress": "assigned",
  "pickup_progress_label": "Driver assigned",
  "arrived_at_store_at": null,
  "can_pick_up": true,
  "pickup_blocked_reason": null,
  "pickup_authorized_by_admin": true,
  "pickup_authorized_at": "2026-12-27T10:11:00+00:00",
  "server_time": "2026-12-27T10:11:00+00:00"
}
```

## 5. Android notifications

Every order message now has the tag `order-{order_id}`: assigned, reassigned, cancelled, time changed, late, ready, pickup authorized. FCM replaces the shown notification that has the same tag, also with the app closed.

```json
{
  "notification": {
    "title": "الطلب WFDEMO01 متأخر",
    "body": "لم ينتهِ المتجر من التحضير بعد."
  },
  "data": {
    "event": "driver.order_preparation_overdue",
    "notification_id": "64e950c0-2c3d-5187-9246-43ea4d06e7df",
    "event_id": "ccbdbe58-3d1d-5b5f-9afa-5c6893b4f350",
    "order_id": "1",
    "order_number": "WFDEMO01",
    "preparation_state": "preparing",
    "revision": "2",
    "expected_ready_at": "2026-12-27T10:10:00+00:00"
  },
  "android": {
    "priority": "HIGH",
    "ttl": "1800s",
    "notification": {
      "tag": "order-1",
      "channel_id": "driver_order_updates"
    }
  },
  "apns": {
    "headers": {
      "apns-priority": "10",
      "apns-expiration": "1798368060",
      "apns-collapse-id": "order-1"
    }
  }
}
```

| Message | `channel_id` | Sound |
|---|---|---|
| `driver.order_estimate_changed`, `driver.order_preparation_overdue` | `driver_order_updates` | from your channel: make it quiet |
| All others | not sent: your default channel, as today | as today |

**What the app has to do**

1. Create the channel `driver_order_updates` at start-up, low importance, no sound. Until the installed app has it, FCM uses the default channel from the manifest, so older apps behave as today.
2. After pickup, delivery, cancellation or reassignment, and when `orders/active` no longer contains the order, remove the notification with that tag. FCM shows it with id `0` as far as we know: check `cancel(0, tag: 'order-12')` on a phone.
3. Use the same tag for local notifications.

**What the backend prevents**

- A message still waiting in our queue is checked again before sending. After pickup, cancellation or reassignment, old preparation messages are dropped. So is an "assigned" message that is out of date.
- Cancellation and reassignment send a new message that replaces the old one.

**Limits**

- FCM has no field for an Android notification group. Group in the app if you want it.
- We send no silent "remove" message. A second phone of the same driver can keep an old notification until its app opens.
- While the app is connected to its live channel, push can be skipped (existing setting). The app then has to remove the notification itself.

## 6. Restaurant paid while offline

> Extended by `WAFFRLI_PHASE_7_1_DRIVER_MOBILE_HANDOFF.md` (payment on hold).

This did not exist. It does now.

**When to use it.** `POST orders/{id}/restaurant-payment` stays the normal way and is unchanged. When the saved request finally gets 404 (order with another driver) or 409 `restaurant_payment_not_allowed` (cancelled or delivered), send the claim instead, with the **same** `operation_id`.

`POST /api/v1/driver/restaurant-payment-claims`

```json
{
  "order_id": 2,
  "amount": "9.00",
  "currency": "USD",
  "operation_id": "3f0b6f0e-6a7e-4b55-9d0a-0e5a4a3c1f11",
  "paid_at": "2026-12-27T10:05:00+00:00",
  "note": "No signal in the shop"
}
```

| Field | Rule |
|---|---|
| `order_id` | required; an order that was assigned to this driver at some time |
| `amount` | required string, displayed currency, equal to `payment.restaurant_payable`. Save that value offline: after a reassignment you can no longer read the order |
| `operation_id` | required UUID, the same on every retry |
| `currency`, `paid_at`, `note` | optional; `note` up to 500 characters |

```json
{
  "data": {
    "message": "Your payment was sent for review.",
    "replayed": false,
    "claim": {
      "id": 1,
      "order_id": 2,
      "order_number": "WFDEMO02",
      "currency": {
        "code": "USD",
        "symbol": "$",
        "decimals": 2,
        "denomination": null
      },
      "amount": "9.00",
      "operation_id": "3f0b6f0e-6a7e-4b55-9d0a-0e5a4a3c1f11",
      "paid_at": "2026-12-27T10:05:00+00:00",
      "note": "No signal in the shop",
      "status": "pending",
      "status_label": "Pending",
      "submitted_at": "2026-12-27T10:11:00+00:00",
      "reviewed_at": null,
      "review_note": null
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

- A repeat returns the same claim with `replayed: true`.
- One claim per driver and order.
- Nothing is approved automatically and no money changes until an administrator decides. Show "under review".

| Status | `error_code` | What to do |
|---|---|---|
| 409 | `restaurant_payment_still_possible` | the order is still with the driver: use the normal request |
| 409 | `restaurant_payment_already_confirmed` | this driver's payment is recorded: done |
| 409 | `restaurant_payment_claim_exists` | a different amount was sent earlier: show the list |
| 409 | `restaurant_payment_not_applicable` | the order has no restaurant payment |
| 409 | `operation_id_reused` | the id belongs to another order: create a new one |
| 422 | `restaurant_payment_amount_mismatch`, `restaurant_payment_currency_mismatch` | wrong amount or currency |
| 400 | none | a field is missing or malformed |
| 404 | none | the order was never this driver's |

```json
{
  "data": null,
  "status": false,
  "error": "The order is still with you: confirm the restaurant payment in the order.",
  "statusCode": 409,
  "error_code": "restaurant_payment_still_possible"
}
```

`GET /api/v1/driver/restaurant-payment-claims?status=pending|approved|rejected&page=&per_page=` lists the driver's own claims, newest first:

```json
{
  "data": {
    "claims": [
      {
        "id": 1,
        "order_id": 2,
        "order_number": "WFDEMO02",
        "currency": {
          "code": "USD",
          "symbol": "$",
          "decimals": 2,
          "denomination": null
        },
        "amount": "9.00",
        "operation_id": "3f0b6f0e-6a7e-4b55-9d0a-0e5a4a3c1f11",
        "paid_at": "2026-12-27T10:05:00+00:00",
        "note": "No signal in the shop",
        "status": "approved",
        "status_label": "Approved",
        "submitted_at": "2026-12-27T10:11:00+00:00",
        "reviewed_at": "2026-12-27T10:11:00+00:00",
        "review_note": "The restaurant confirmed the payment"
      }
    ],
    "pagination": {
      "current_page": 1,
      "per_page": 20,
      "total": 1,
      "last_page": 1
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

`review_note` is written for the driver. The reviewer's name is never sent. A rejected claim can still become approved if a mistake is found.

New notifications, stored, live and as push. Data: `order_id`, `order_number`, `claim_id`.

| Event | To |
|---|---|
| `driver.restaurant_payment_claim_approved`, `driver.restaurant_payment_claim_rejected` | the driver who sent the claim |
| `driver.restaurant_payment_covered` (no `claim_id`) | the driver who has the order now: the restaurant was paid, do not pay again; reload the order |

## 7. Office arrival: no review result exists

- Administrators have no "accept or reject this arrival" step. So there is no result to send, and we did not invent one.
- `return.arrival_verification` stays the full answer: `gps_verified`, `admin_review` (accepted without a usable position) or `null`.
- What administrators do review is the trip's **earnings**. That result is already in `GET trips`: `earnings.settlement_status` is `pending_review`, `approved` or `settled` (`not_applicable` without earnings).
- Do not show it as a decision about the arrival. The locked return distance and the pay do not depend on the arrival.

## 8. Your questions

| Question | Answer |
|---|---|
| Which version is in production, and does it have `preparation`? | We cannot see production from here. The code with `preparation` is in `main` since phase 6. Sure sign: an active order that has the key `preparation` |
| Is `fulfilment.pickup_requires_ready` on? | On by default. The live value is in Platform settings > Store Application and preparation; the owner can check it |
| Second driver sees `confirmed` after the first one paid | **Yes, intended.** The restaurant is owed once per order, and the payment counts for the driver who made it. The second driver must not pay again |
| Support number | From `GET support`. The owner has to fill it in under Platform settings > Support |
| Test server with FCM | Not available yet. The owner decides |
| `revision` does not grow on arrival, reassignment or overdue | Correct, and unchanged. `revision` counts changes of the preparation. Keep comparing `server_time`, or simply reload |
| Arrival at a store without the application | It is recorded, and administrators see it. No message is sent to the store. Your text "arrival recorded" is right |

## 9. Still open on your side

- On a physical phone: full trip distance with and without waiting at the store, notifications with the app open, in the background and closed, replacement by tag, and battery use.
- Route requests: `lat` and `lng` are still in the address and so can appear in the server log. Your rule of sending them only when needed limits this. A final fix was not part of this round.
