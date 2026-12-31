# WAFFRLI Driver API (implemented 2026-11-02, branch `feature/driver-api`)

Base path `/api/v1/driver`. Responses use the standard envelope `{data, status, error, statusCode}`. Messages are localized: send `Accept-Language: ar` or `en`.

## Authentication model

- **Guard:**
  - Drivers log in with phone and password. They get a Sanctum token with abilities `["driver", "*"]` on the dedicated `driver` guard (provider `drivers` → `App\Models\Driver`).
  - Every protected route uses `auth:driver` + `guard.identity:driver` + `driver.active` + `throttle:driver-api`.
  - Customer and admin tokens are rejected (401).
  - A deactivated or soft-deleted driver is refused (403), even with an old token. Deactivation in Filament also revokes tokens.
- **Accounts:** drivers are created and managed by admins in Filament. There is no self-registration and no OTP. Customer and admin authentication is unchanged.
- **Throttling:**
  - `driver-login`: 5 per minute per IP + phone.
  - `driver-api`: 120 per minute per driver.
  - `driver-location`: 12 per minute per driver.
- **Credential safety:**
  - Login failures use one generic message, so you cannot tell whether a phone is registered.
  - Responses never contain the password hash or tokens (other than the token issued at login).

## Endpoints

All routes except `login` and `login/takeover` require `Authorization: Bearer <driver token>`.

| Method | Path | Purpose |
|---|---|---|
| POST | `/login` | `{phone, password, device_name?, installation_id?}` → `{token, token_type, driver, session}`; 409 when another device is signed in (2026-12-29, see "One device per driver") |
| POST | `/login/takeover` | `{takeover_token, installation_id, device_name?}`: the driver confirmed; public, single use |
| POST | `/session/bind` | `{installation_id, device_name?}`: an updated app links the session it already has |
| POST | `/logout` | revokes the current token and stops push to the device: send `device_id` (the one used for `device-tokens`) to stop only this device; without it, all of this driver's push tokens are deactivated (2026-11-13) |
| GET | `/me` | profile, city, vehicle, account state, availability, active orders, last location |
| PATCH | `/profile` | `{language: ar\|en}`: the only self-editable field |
| POST | `/password` | `{current_password, password, password_confirmation}`; revokes the driver's other tokens |
| GET | `/availability` | `{availability, is_active, has_active_delivery, can_go_offline, active_orders}` |
| PATCH | `/availability` | `{availability: available\|offline}`; offline → 409 while a delivery is active |
| GET | `/orders/active` | own assigned and picked-up orders |
| GET | `/orders/history?status=&per_page=` | own delivered and cancelled orders, no customer personal data |
| GET | `/orders/{id}` | own order only (others → 404) |
| POST | `/orders/{id}/pickup` | assigned → picked_up |
| POST | `/orders/{id}/arrived-at-store` | the driver is at the restaurant, before pickup (phase 6, 2026-12-26); idempotent; the order status does not change |
| POST | `/orders/{id}/arrived` | picked_up → driver_arrived («وصل السائق», 2026-12-20); idempotent; notifies the customer once |
| POST | `/orders/{id}/deliver` | picked_up or driver_arrived → delivered; JSON or multipart `{cash_collected?, currency?, photo?}` |
| POST | `/orders/{id}/problems` | `{type, note?}`; notifies operations admins and writes an audit entry |
| POST | `/location` | `{lat, lng}`; last position, only during an active delivery |
| GET | `/cash/summary` | per currency: to collect on active deliveries, collected and unsettled, collected inside open or disputed settlements |
| GET | `/cash/collections` | own collected cash payments with their settlement state |
| GET | `/cash/settlements` | own daily settlements (read-only) |
| GET | `/notifications?unread=1` | own stored notifications plus `unread_count` |
| POST | `/notifications/{uuid}/read` | mark one of your own notifications as read (others → 404) |
| POST | `/notifications/read` | `{ids?: uuid[]}`: mark several, or all unread, as read |
| GET | `/app-version?platform=&version=&build=` | public, advisory version check (2026-12-20) |
| GET | `/trip` | current open trip or `null` (2026-12-20, see below) |
| GET | `/trips?per_page=` | completed trips with distances and earnings |
| POST | `/trip/return` | «العودة إلى المكتب»: record the road distance and complete the trip (no unfinished order) |
| POST | `/trip/finish` | «إنهاء الرحلة دون العودة» (refused when the return is required) |
| POST | `/trip/arrived-office` | older apps only: not needed since 2026-12-30 |
| GET | `/trip/route` | route to the current destination (office while returning) |
| GET | `/offers/current` | the pending delivery offer or `null` (B2, 2026-11-10; see below) |
| GET | `/offers/{id}` | one of your own offers in any state (others → 404) |
| POST | `/offers/{id}/accept` | accept: the order becomes `assigned` to you; idempotent |
| POST | `/offers/{id}/reject` | `{reason: too_far\|busy\|vehicle_issue\|other, note?}` (note required for `other`) |

## Rules enforced

- **Ownership:** every order lookup is scoped to `driver_id = me`. Another driver's order is 404, and it is never exposed.
- **Transitions:** these go through `OrderAdminService::markPickedUp` and `markDelivered`, which use the state machine with row locks and append-only status history.
  - Invalid transitions are 422 (deliver before pickup, pick up twice, pick up a delivered order).
  - A duplicate completion is 409.
  - Verified with 6 concurrent requests on MySQL: one success; the rest got 422 or 409; one history row and one collection.
- **Drivers never cancel:** a driver reports a problem (`customer_unreachable`, `wrong_address`, `customer_refused`, `branch_delay`, `order_issue`, `vehicle_issue`, `safety_issue`, `other`). Admins decide in Filament, including cancellation after pickup through the existing admin services.
- **Cash:**
  - `payment.cash_to_collect` is the pending cash payment, in the order's currency frozen at checkout.
  - When completing, `cash_collected` must equal it exactly. `currency`, if sent, must match.
  - Wallet-paid parts (`prepaid_amount`) are never collected again: a wallet-only order with any cash → 422.
  - Amounts, totals and wallets are never changed by the driver. Settlement and reconciliation stay admin-only.
- **Photo:**
  - Optional proof of delivery (jpg, png or webp, at most 5 MB), stored on the private `local` disk under `delivery-proofs/{order}/`.
  - Its path is kept in the new nullable column `orders.delivery_photo_path` (the one additive migration in this phase).
  - Admins with `orders.view` download it from the Filament order page.
- **Delivery timestamp:** `delivered_at` is the server time of completion.
- **Location:**
  - The latitude and longitude ranges are validated, and (0, 0) is rejected.
  - Only the last position is stored (`drivers.last_lat`, `last_lng`, `last_location_at`); there is no history table.
  - Updates are accepted only while the driver has an assigned or picked-up order. After delivery, cancellation or unassignment the response is 409.
  - The Filament driver map reads the same columns, so it shows new positions on its next refresh.
  - Reverb is not installed. A future realtime push would use the single shared Reverb connection.
- **Privacy:**
  - Customer name and phone, the full address, delivery coordinates and instructions appear only while the delivery is active.
  - History keeps only the city or area, distance, items and amounts.
- **Notifications:**
  - Drivers receive notifications when an admin assigns, unassigns or cancels one of their deliveries (`driver.order_*`).
  - Admins receive `driver.problem_reported`.
  - Since 2026-11-03 these go through the database, Reverb (`private-driver.{id}`) and FCM push (`App\Notifications\AppNotification`). The earlier "database only" note is outdated.

## Delivery offers (B2, 2026-11-10)

**Status:** the endpoints exist, but offers are created only when dispatch is enabled (`WAFFRLI_DELIVERY_OFFERS_ENABLED`, **off** by default). Until then `offers/current` is always `null`, and orders are assigned directly by admins as before.

Not built yet:

- **B3:** automatic choice of the next driver and the expiry job.
- **B4:** the admin screens and enabling dispatch.

See `docs/waffrli/delivery-offers.md`.

### What an offer shows

`data.offer` (`DriverOfferResource`) contains:

| Field | Content |
|---|---|
| Identity | `id`, `status` (`pending \| accepted \| rejected \| expired \| cancelled`), `status_label` |
| `order` | `id`, `order_number`, `type`, `scheduled_for`, `items_count`, `lines_count` |
| `store` | `id`, `name`, `logo_url`, `logo_thumb_url` |
| `pickup` | branch `name`, `address`, `lat`, `lng` |
| `delivery` | `city`, `area`, `distance_km` |
| `payment` | `currency`, `order_total`, `delivery_fee`, `prepaid_amount`, `cash_to_collect` |
| Timing | `offered_at`, `expires_at`, `server_now`, `remaining_seconds` |
| Outcome | `responded_at`, `reject_reason`, `allowed_actions` (`accept`, `reject` while open) |

**Before acceptance** the offer never contains the customer's name, phone, address, delivery coordinates or instructions. After acceptance they come with the order (`data.order` of the accept response, or `GET /orders/{id}`), as for any active delivery.

**Timing:** clients count down with `expires_at - server_now`; the server decides. An offer past its deadline is refused (409) and is expired when read through `offers/current`.

### Accept and reject

| Request | Result |
|---|---|
| `POST /offers/{id}/accept` | **200** with `data.offer` (accepted) and `data.order` (the assigned delivery, `DriverOrderResource`). Retrying returns the same result without a second assignment. |
| `POST /offers/{id}/reject` | **200** with `data.offer` (rejected). Retrying is harmless. |

Errors:

| Status | When |
|---|---|
| 409 | Expired, rejected or withdrawn offers; an order that is no longer assignable; you are no longer eligible (offline, inactive, already delivering) |
| 404 | Another driver's offer |
| 400 | Invalid reject reason (validation) |

**Concurrency:** verified on MySQL with separate processes released at the same instant:

- 6 simultaneous accepts assign exactly once;
- accepts racing withdrawals leave one outcome;
- accepts racing the deadline never assign after expiry.

### Realtime and push

- Reverb on `private-driver.{id}` carries `offer.created`, `offer.accepted` and `offer.withdrawn`.
- FCM sends `data.event = driver.offer_created` to every device.

See `docs/waffrli/realtime-and-push.md`.

## Example

Request:

```http
POST /api/v1/driver/orders/31/deliver
Authorization: Bearer <token>
Content-Type: multipart/form-data

cash_collected=8.03
currency=USD
photo=@proof.png
```

Response:

```json
{
  "data": {
    "message": "Delivery completed.",
    "order": {
      "id": 31,
      "order_number": "DEMO-0031",
      "status": "delivered",
      "customer": null,
      "payment": {
        "currency": {"code": "USD", "symbol": "$", "decimals": 2},
        "order_total": "8.03",
        "delivery_fee": "1.83",
        "prepaid_amount": "0.00",
        "cash_to_collect": "0.00",
        "cash_collected": "8.03"
      },
      "timeline": {"picked_up_at": "2026-10-30T14:53:03+00:00", "delivered_at": "2026-10-30T14:53:04+00:00"},
      "has_delivery_photo": true,
      "allowed_actions": []
    }
  },
  "status": true,
  "error": null,
  "statusCode": 200
}
```

Errors use the same envelope:

```json
{
  "data": null,
  "status": false,
  "error": "The cash collected (0.01) must equal the amount due (8.03 USD). If the customer cannot pay, report a problem instead.",
  "statusCode": 422
}
```

Status codes:

| Code | Meaning |
|---|---|
| 400 | validation error (repository convention) |
| 401 | missing, invalid or foreign token, or wrong credentials |
| 403 | inactive driver |
| 404 | not your order or notification |
| 409 | conflict: duplicate completion, going offline while delivering, location without an active delivery |
| 422 | business rule (invalid transition, cash mismatch) |
| 429 | throttled |

## Development login

Set the driver's password in the admin panel (Drivers → edit → Password). Every driver logs in the same way; there is no separate demo login.

See `api-tests/bruno/WAFFRLI-Driver/README.md` for the full Bruno workflow.

## Navigation route (2026-12-17)

`GET /api/v1/driver/orders/{order}/route`. The driver must be authenticated, the order must be theirs (otherwise 404), and the endpoint is rate limited per driver (`WAFFRLI_ROUTING_DRIVER_PER_MINUTE`, default 20/min).

- **Leg** follows the real order status:
  - `assigned` → `to_store` (the store branch);
  - `picked_up` → `to_customer`;
  - delivered, cancelled or reassigned → **409** (navigation ended).
- **Origin.** The optional query fix: `lat`, `lng`, `accuracy_m`, `recorded_at` (ISO-8601) and `is_mocked`. A fix is used only if it is ≤ 30 s old, accurate to ≤ 50 m, not mocked and not 0,0. Without a fix, the driver's last reported position is used if it is ≤ 30 s old.
- **Router.** The same self-hosted OSRM as the admin operations map, server-side only, cached, with a timeout. The same origin and destination give the same route on both.
- **Available route** (`available: true`):
  - `distance_m` and `duration_s` (road);
  - `eta_at`, with `eta_kind: estimated_without_traffic`: a free-flow estimate, never live traffic;
  - `geometry`: `[lat, lng]` points;
  - `annotations.distance` and `annotations.duration`: one value per geometry segment, so the app can compute remaining distance and time from its progress along the route;
  - `steps`: `type`, `modifier`, `name`, `exit`, `bearing_after`, `location`, `distance_m`, `duration_s`. These are OSRM maneuvers, and the app localises the text.
- **No route** (`available: false`) comes with a `reason`: `no_recent_fix`, `stale_fix`, `inaccurate_fix`, `mocked_location`, `invalid_coordinates`, `destination_unavailable` or `routing_unavailable`.
  - Distance, duration and geometry are then `null`. When the router is unavailable, only a separately named `straight_line_distance_m` is given: a straight line is never presented as a road.
  - The app keeps its external-navigation (Google Maps) fallback.

## Distance labels (2026-12-17, additive)

- `delivery.distance_km` keeps its meaning: store branch → customer, the figure used for the delivery fee.
- `delivery.distance_kind` is `store_to_customer`.
- `delivery.distance_basis` is `straight_line` (from `orders.distance_method` = haversine).
- `branch.driver_distance` (order, while `assigned`) and `pickup.driver_distance` (offers) give `{straight_line_m, basis: "straight_line", as_of}`: from the driver's last position to the branch, or `null` when that position is not recent.
- Road distances come only from the navigation route.
- Pricing, earnings and settlements are unchanged.

## Driver arrived (2026-12-20)

`POST /orders/{id}/arrived` moves the driver's own order from `picked_up` to
`driver_arrived` and stamps `driver_arrived_at`. Another driver's order → 404;
before pickup → 422 (invalid transition). A retry returns 200 with the same
order and sends nothing again. The customer receives one notification (push,
realtime `order.{id}` status event and the stored notification): title
«وصل السائق» / "Driver Arrived", body «وصل السائق إلى موقعك، يرجى الاستعداد
لاستلام طلبك.». No money moves on arrival. `allowed_actions` lists `arrived`
and `deliver` while picked up, `deliver` after the arrival, so an older app
that never calls `/arrived` still delivers from `picked_up`.

## Multiple orders and trips (2026-12-20)

Admins may assign several simultaneous orders to one driver (the former
"busy driver" exclusion is gone; every other eligibility rule stays: active,
available, same city). See `docs/waffrli/driver-trips.md` for the trip
lifecycle, distances and earnings.

## Phone numbers (2026-12-20)

`login` accepts Syrian mobile numbers only, in any of these spellings:
`09XXXXXXXX`, `9XXXXXXXX`, `+9639XXXXXXXX`, `009639XXXXXXXX`,
`9639XXXXXXXX` (spaces, dashes and Arabic-Indic digits allowed). They are
normalized to `+9639XXXXXXXX` before the lookup. A landline or a foreign
number → 400 with `messages.customer.syrian_mobile_only`. Existing accounts
with another number are not deleted: list them with
`php artisan waffrli:phone-compliance-report`.

## December 2026 additions (2026-12-23)

* **Locked return distance** — `POST /api/v1/driver/trip/return` takes an optional current fix
  `{lat, lng, accuracy_m, recorded_at, is_mocked}`; the trip gains `return_lock {status: locked |
  pending_routing, distance_m, duration_s, source, locked_at, origin {lat, lng, source, recorded_at},
  destination {lat, lng}, straight_line_reference_m}` and `distances.return_locked_m`. 422
  `return_location_required` when no valid position exists. (Since 2026-12-30 the return completes the trip; see below.) See `driver-trips.md`.
* **Restaurant payable** — `payment.restaurant_payable` (string, displayed denomination, order
  currency; `null` for orders placed before 2026-12-23) on order and offer payloads, and
  `payment.restaurant_payment {required, status: pending | confirmed | not_applicable, amount,
  confirmed_at, confirmed_by_me, reassigned, can_confirm, on_hold, hold}` on orders (hold: see "Restaurant payment on hold"). `cash_to_collect` and `prepaid_amount` are unchanged and
  `allowed_actions` is unchanged.
* **`POST /api/v1/driver/orders/{order}/restaurant-payment`** `{amount, currency?, operation_id?}` —
  idempotent confirmation at pickup; amount must equal `restaurant_payable` (422 otherwise); 409 when not
  applicable, after delivery/cancellation, or when already confirmed with another amount; replay → 200
  `replayed: true`.
* **Package lines** — order `items[].package_contents` lists what a package contains (name, total
  quantity, options) so the driver can check it at pickup; `null` for product lines.
* **Cash settlement** — restaurant payments confirmed by the driver are offset against the customer
  cash of the same day (`restaurant_paid_amount`); when they exceed it the platform owes the driver a
  reimbursement (recorded by an admin, never a trip earning).

## Return, distances and zero-balance settlement (2026-12-30)

Details in [driver-trips.md](driver-trips.md); app instructions in `WAFFRLI_DRIVER_RETURN_SETTLEMENT_FLUTTER_PROMPT.md`
(repository root).

* `POST trip/return` completes the trip at once. 409 `orders_open` with `data.unfinished_orders` while any
  assigned order is unfinished. `trip/arrived-office` and `trip/finish` afterwards answer 200 with the same trip.
* Trips add `unfinished_orders` and `distances.{delivery_m, return_m, total_m, return_pending}`; `GET trips` adds `from`,
  `until` and `totals`.
* `POST cash/settlements` asks for a settlement: `outcome` is `completed_automatically`, `already_settled` or
  `pending_review`, with `settlements[]` and `unresolved[]`. Settlement rows add `restaurant_paid_amount`,
  `reimbursement_due_amount`, `completed_automatically`, `completion_label` and `requested_at`.
* Self-pickup orders (2027-01) never reach a driver: no offer, assignment, trip or notification.

## Phase 5 additions (2026-12-24)

* **Notifications** — `GET notifications` items add `trip_id` (int|null) for
  `driver.trip_return_requested` / `driver.trip_closed`; older notifications return null.
* **Trip history** — `GET trips?include_cancelled=1` also lists cancelled trips; default unchanged.
* **Finish / office arrival fixes** — a sent fix is validated consistently: mocked
  (`is_mocked: true`), invalid, accuracy > 100 m or `recorded_at` outside the freshness window.
  Arrival refuses such a fix (422, `error_code: location_mocked_location | location_invalid_coordinates
  | location_inaccurate_fix | location_stale_fix`); finishing ignores it and uses the last validated
  position. No fix at all stays allowed (recorded for review). The locked return is unchanged.
* **Error codes** — `already_returning`, `orders_open`, `return_required`, `already_delivered`,
  `return_location_required`, `restaurant_payment_*` beside the unchanged envelope.
* **Assignments** — an assignment whose trip cannot be created is refused (the order keeps its
  previous state, `trip_assignment_failed` for admins); drivers never get an order without a trip.
* **GPS** — `driver.location` is broadcast to the admin map only. The reporting contract (about every
  12 s) is unchanged; see `driver-gps-reporting-recommendations.md`.

## Phase 6 additions (2026-12-26): store preparation

Everything is additive; trips, payments, cash, GPS and earnings are unchanged.
Work order for the app: `docs/mobile/driver-flutter-phase-6-complete-prompt.md`.

* **`preparation`** on orders (nullable): `state, state_label, revision, preparation_started_at,
  expected_ready_at, is_overdue, ready_at, pickup_progress, pickup_progress_label,
  arrived_at_store_at, can_pick_up, pickup_blocked_reason, server_time`; a short form on offers.
* **`POST /orders/{id}/arrived-at-store`** and the action `arrived_at_store`. Not the same as
  `/arrived`, which is the arrival at the customer.
* **`POST /orders/{id}/pickup`** answers 409 `order_not_ready` while a store that uses the
  application has not marked the order ready (setting `fulfilment.pickup_requires_ready`; an
  administrator can authorize the pickup). Manual stores and older orders are never blocked.
* Asking for the route to the store records "on the way" once per assignment.
* Notifications `driver.order_estimate_changed`, `driver.order_ready_for_pickup`,
  `driver.order_preparation_overdue`, `driver.order_pickup_authorized`; live event
  `order.preparation_changed` on the driver's own channel.

## Driver phase 7 additions (2026-12-27)

Additive, except that `preparation.expected_ready_at` is now null when nobody at the store reports
readiness. Examples: `WAFFRLI_PHASE_7_DRIVER_MOBILE_HANDOFF.md` in the repository root.

* **Stores without the application** (and orders an administrator took over): `readiness_tracked: false`,
  `expected_ready_at: null`, `is_overdue: false`, no `driver.order_preparation_overdue`.
  `estimated_ready_at` keeps the administrator's estimate: show it as an estimate, never as a countdown.
  With `readiness_tracked: true` both times are equal and everything works as before.
* **`pickup_authorized_by_admin`, `pickup_authorized_at`**: an administrator allowed the pickup before the
  store was ready. Stored with the order, so a restart, a new sign-in or a new driver changes nothing.
  `can_pick_up` stays the authority for the button. The driver hears of no delay after an authorization.
* **`trip.orders[]`** adds `store {id, name}` and `preparation` (null once the order left this driver).
* **`GET /support`** is public (60 per minute and IP): `support_phone`, `support_whatsapp`, `support_email`,
  `support_phones[] {phone, label, is_whatsapp, whatsapp_url}`; labels follow `Accept-Language`.
* **Late restaurant payments**: `POST /restaurant-payment-claims`
  `{order_id, amount, currency?, operation_id, paid_at?, note?}` and `GET /restaurant-payment-claims?status=`.
  For an order that was cancelled, delivered or given to another driver before the confirmation arrived.
  An administrator with `settlements.manage` decides under Finance > Late restaurant payments; nothing is
  recorded before. An approval writes the order's one restaurant payment for the driver who paid, on the
  settlement day of the approval, and tells the current driver not to pay again
  (`driver.restaurant_payment_covered`). When the order already has a payment, approval is refused.
* **Restaurant payment on hold** (phase 7.1, 2026-12-26; `RestaurantPaymentHoldService`): the driver of an order
  must not pay while somebody else may already have paid. `on_hold: true`, `can_confirm: false` and
  `hold {reason, message, since, claimed_by_me}`; `status` stays `pending`.
  * `claim_under_review`: a claim for the order waits. Ends with the decision under Finance > Late restaurant payments.
  * `previous_driver_check`: the order was taken from a driver and nobody knows whether they paid (their phone may
    be offline). The dashboard asks when the order is moved or unassigned: not paid / paid (states a claim) /
    unknown. No answer counts as unknown. It ends with "Restaurant not paid yet" on the order (`orders.assign`,
    note required) or with a claim of that driver.
  * Confirming answers 409 `restaurant_payment_on_hold` with `data.restaurant_payment`. A driver who already paid
    sends a claim; it is accepted although the order is still with them.
  * Pickup and delivery are not stopped. Messages: `driver.restaurant_payment_on_hold`, `driver.restaurant_payment_released`.
  * "Driver paid the restaurant" on the order states a claim for a driver who left the order without pressing "paid"
    (`submitted_by_operations: true`). It still needs the decision.
  * `reassigned: true`: another driver had the order before (never who). Not a hold by itself.
* **A rejected claim** answers a repeat of any decided `operation_id` with the decision. A NEW `operation_id` is another payment:
  the same claim is opened again (`pending`, `replayed: false`) and stops the next driver; the rejected statement is kept in
  `earlier_statements` for the administrators. If the normal confirmation is possible, `restaurant_payment_still_possible` as usual.
* `GET /restaurant-payment-claims/{id}` reads one own claim; stored notifications carry `claim_id`.
* **Push**: `tag` `order-{id}` on every order message, so the newest replaces the one shown, and the quiet
  Android channel `driver_order_updates` for a changed time and a delay.

## Office arrival status and error codes

* **`return.arrival_verification`** on every trip (`GET /trip`, `GET /trips`, trip actions):
  `gps_verified` (a position inside the office radius confirmed the arrival), `admin_review` (accepted
  without a usable position), `null` (the driver never confirmed an arrival). With
  `arrival_verification_label` in the request language. Read from the stored arrival, so it survives an
  app restart; a completed trip is in `GET /trips`, not in `GET /trip`.
* **`not_at_office`** (422) when the sent position is too far from the office; **`account_inactive`**
  (403) when an inactive driver signs in with the right password. Statuses and texts are unchanged.

## One device per driver (2026-12-29)

Code: `DriverSessionService`, `DriverChannel`, tables `driver_sessions` and `driver_session_takeovers`. App instructions: `WAFFRLI_DRIVER_SINGLE_DEVICE_FLUTTER_PROMPT.md` (repository root).

* The app sends `installation_id`, a random id per installation. Only its SHA-256 is stored.
* **Same installation:** the session is renewed without a question. **Another live session:** the password is checked first, then 409 `driver_active_session_exists` with a takeover token. Nothing is revoked.
* **Takeover token:** random, stored hashed, valid 3 minutes, used once. It works only for the same driver, installation and password, and only while no session has started since the question. Otherwise 422 `driver_takeover_invalid`.
* **Confirming** deletes the old tokens, switches off their push tokens and starts the new session in one transaction with the driver row locked. A unique index allows one active session per driver. Orders, trips, GPS history, payments and settlements are not touched.
* **Old device:** every driver route answers 401 `driver_session_replaced`. Ended sessions are remembered for 90 days for this message.
* **Realtime:** deleting a token does not close an open socket. A linked session therefore has its own channel, `private-driver.{id}.{key}`, returned as `session.realtime_channel`. The channel is chosen when an event is sent, so the old device's subscription is silent after a takeover, apart from `driver.session_replaced`. A linked session cannot use `private-order.{id}`: the same events arrive on its own channel.
* **Remaining gap for old app versions:** an old app that had already opened `private-order.{id}` keeps hearing that order's status changes (number and state only) until its socket closes. This ends once drivers have the new version.

### Rollout

1. Deploy. `drivers.single_device_required` is off: apps without `installation_id` work as before. The one change: such an app gets 409 while a linked session is active.
2. Release the new app. It links existing sessions with `session/bind`.
3. When every driver has it, turn the setting on (Platform settings → dispatch). Unlinked sessions then get 403 `driver_app_update_required`; `session/bind` and `logout` still work.

A lost phone: sign in with the new app version on another phone and confirm. Deactivating the account also ends its session, but is refused during an active delivery.

## Pictures, free package items, delivery charge, vehicle label (2026-12-31)

Additive, no migration. App instructions: `WAFFRLI_FINAL_BACKEND_FLUTTER_HANDOFF.md` (repository root).

* **Orders and offers:** `store.logo_url`, `store.logo_thumb_url`; `null` without a picture. An order keeps the store's name
  and picture after the store was removed from the catalog (2027-01-04; also in the customer's orders).
* **Order items:** `image_url`, `image_thumb_url`: the current picture of the product, or of the package for a package
  line. Still sent when the product was removed from the menu. Offers carry no items.
* **`items[].package_contents[].is_free`:** a free item of the package, from the checkout snapshot.
* **`payment.delivery_fee`** (orders and offers): what the customer pays for delivery, in the order's currency, after PLUS
  (`0.00` when free). It is already part of `order_total`. It is **not** the driver's earnings: those are per trip
  (`earnings` in `GET /trip` and `GET /trips`) and are unchanged.
* **`vehicle.type_label`** (`GET /me`, sign-in, profile): `type` is free text typed by staff. car, bicycle, motorbike,
  motorcycle, scooter, truck and van are translated (`api_labels.drivers.vehicle_types`); anything else is returned as typed.
