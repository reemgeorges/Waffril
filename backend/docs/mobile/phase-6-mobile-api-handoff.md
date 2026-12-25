# WAFFRLI — Phase 6 mobile API handoff (Store Application)

The contract between the backend and the three apps. The work orders are three separate prompts:

| App | Prompt | Work |
|---|---|---|
| Store (new) | `store-flutter-phase-6-complete-prompt.md` | build a new application |
| Driver | `driver-flutter-phase-6-complete-prompt.md` | additions to the existing application |
| Customer | `customer-flutter-phase-6-complete-prompt.md` | **no mandatory change**; compatibility audit and tests |

**Implemented is not deployed.** Check production before releasing an app: `GET {API_BASE}/api/v1/store/app-version?platform=android&version=1.0.0` answers 200 when this backend is live. Implemented is also not switched on: every store stays manual until an administrator switches it on and creates an account.

Machine-readable: `docs/waffrli/openapi/waffrli-api.yaml` and `mobile-api.yaml` (tags Store, Driver, Customer), Bruno collections `api-tests/bruno/WAFFRLI-{Store,Driver,Customer}`, Hoppscotch files in `api-tests/hoppscotch`. Examples there are real answers of this code on demo data.

## 1. Common rules

- Base `{API_BASE}/api/v1/{store|driver|customer}/`; bearer token of the same app only (another app's token: 401).
- Envelope `{"data", "status", "error", "statusCode"}` and optional `error_code`. The realtime authorization answers the raw `{"auth"}`.
- `Accept-Language: ar|en`. `error` and every `*_label` are already translated. Never branch on text.
- Times: ISO-8601 in UTC. `server_time` in an answer or event corrects the phone's clock. Remaining time is always calculated in the app from a time, never sent as seconds.
- Additive evolution: ignore unknown fields, states, actions and events. Everything marked nullable can be null.
- `revision` grows with every change of the preparation. A smaller one is older data.
- Lists: `page`, `per_page` (up to 50), answer `pagination {current_page, per_page, total, last_page}`. Dates `YYYY-MM-DD`, both days included, in the platform's time zone.

## 2. Three separate states

| | Values | Store | Driver | Customer |
|---|---|---|---|---|
| Order `status` | `pending accepted assigned picked_up driver_arrived delivered cancelled` | no | yes, unchanged | yes, unchanged |
| Preparation `state` | `awaiting_store issue preparing ready collected cancelled` | yes | from `preparing` | **never** |
| `pickup progress` | `unassigned offered assigned en_route arrived_at_store collected` | yes | own | **never** |

| Moment | Status | Preparation |
|---|---|---|
| Ordered | `pending` | none |
| Approved, application store | `pending` | `awaiting_store` |
| Store rejects | `pending` | `issue` |
| Confirmed (store, or administrator) | `accepted` | `preparing` |
| Driver assigned; at the store | `assigned` | unchanged; progress `assigned`, `arrived_at_store` |
| Ready (before or after the assignment) | unchanged | `ready` |
| Collected | `picked_up` | `collected` |
| At the customer; delivered | `driver_arrived`; `delivered` | `collected` |

## 3. Endpoints

**Store** (`/api/v1/store`, all new):

| | |
|---|---|
| Public | `POST login`, `GET app-version`, `GET support` |
| Account | `POST logout`, `GET me`, `POST password`, `PATCH profile`, `GET sessions`, `DELETE sessions/{session}`, `POST sessions/revoke-others` |
| Devices and live | `GET\|POST device-tokens`, `PATCH\|DELETE device-tokens/{deviceToken}`, `POST broadcasting/auth` |
| Notifications | `GET notifications`, `POST notifications/{notification}/read`, `POST notifications/read` |
| Orders | `GET dashboard`, `GET orders`, `GET orders/{order}`, `GET orders/{order}/timeline`, `POST orders/{order}/confirm\|preparation\|ready\|reject\|issue` |
| Branches | `GET branches`, `POST branches/{branch}/pause\|resume`, `GET branches/{branch}/products\|packages`, `PATCH branches/{branch}/products/{product}`, `PATCH branches/{branch}/packages/{package}` |

**Driver** (`/api/v1/driver`): new `POST orders/{order}/arrived-at-store`; new nullable `preparation` in orders and offers; new action `arrived_at_store`; new refusal of `POST orders/{order}/pickup` (409 `order_not_ready`). Nothing else changed.

**Customer** (`/api/v1/customer`): nothing changed. `accepted` arrives after the store's confirmation.

## 4. Repeated and competing requests

- Store actions accept `operation_id` (UUID): one per press, the same for its retries. A repeat returns the first result. The same id for something else: 409 `operation_id_reused`.
- `POST orders/{order}/preparation` accepts the `revision` seen on the screen; an older one: 409 `stale_revision`.
- 409 answers carry `data {order_id, order_number, order_status, fulfilment, server_time}` (it can be null). Show it, reload, let the person decide.
- `arrived-at-store` may be repeated; the first time stays.
- After a lost answer reload the order before trying again. No app confirms, rejects, marks ready or reports an arrival later from an offline queue.

## 5. Error codes

| Code | HTTP | App | Meaning |
|---|---|---|---|
| `login_failed` | 401 | store | user name or password wrong (not said which) |
| `account_inactive`, `account_suspended`, `store_app_disabled` | 403 | store | no access now; contact WAFFRLI |
| `password_change_required` | 403 | store | temporary password still in use |
| `permission_denied` | 403 | store | this account may not do it |
| `current_password_wrong` | 422 | store | |
| `order_not_found`, `branch_not_found`, `item_not_found`, `session_not_found`, `notification_not_found` | 404 | store | not there, or not yours |
| `already_confirmed`, `already_ready`, `already_collected`, `order_cancelled`, `order_not_pending`, `not_confirmed` | 409 | store, driver | the order has moved on |
| `taken_over` | 409 | store | WAFFRLI handles the order now |
| `issue_open`, `issue_already_open` | 409 | store | a reported problem is still open |
| `stale_revision`, `operation_id_reused` | 409 | store | section 4 |
| `not_approved`, `not_tracked` | 409 | store, driver | no preparation record |
| `order_not_ready` | 409 | driver | the store has not marked it ready |
| `preparation_out_of_range`, `reason_required`, `issue_item_required`, `issue_item_invalid` | 422 | store | correct the input |
| `already_paused`, `closed_by_admin` | 409 | store | pausing a branch |

Without a code: 400 invalid input, 401 session ended, 429 too many requests (`Retry-After`).

### Added after the store application: office arrival and three codes

Additive only: no status, text or existing field changed, and no app has to change.

| Code | HTTP | App | When | Suggested handling |
|---|---|---|---|---|
| `delivery_address_required` | 409 browsing, 422 checkout | customer | no default delivery address | open "Add address" |
| `account_inactive` | 403 | driver | right password, account switched off | show `error`, contact WAFFRLI |
| `not_at_office` | 422 | driver | `POST trip/arrived-office` with a position too far away | show `error`, keep the trip open, offer "Try again" |
| `cancel_not_allowed` | 409 | customer | `POST orders/{order}/cancel` after the order was confirmed or closed (2026-12-25) | show `error`, reload, offer the request when `can_request_cancellation` |

A suspended customer already gets `account_suspended` (403) at sign-in.

Also since 2026-12-25 (customer app): `preview.delivery_unavailable_reason` in carts and `user.recovery_days` in the profile, see `docs/waffrli/customer-api.md`, "Phase 7 additions".

Every driver trip has two new fields in `return`:

```json
"return": { "required": false, "requested_by_admin_at": null, "started_at": "2026-12-24T18:02:11+00:00",
  "returned_at": "2026-12-24T18:20:40+00:00",
  "arrival_verification": "gps_verified", "arrival_verification_label": "Confirmed by GPS" }
```

| `arrival_verification` | Meaning |
|---|---|
| `gps_verified` | a position inside the office radius confirmed the arrival |
| `admin_review` | accepted without a usable position; an administrator reviews it |
| `null` | the driver never confirmed an arrival (still under way, or the trip ended another way) |

After a restart read it from the first item of `GET trips`: confirming the arrival completes the trip, so `GET trip` is `null` by then. Older trips have the value too. Treat a missing field (older backend) or an unknown value like `null`.

## 6. Live events (Reverb, Pusher protocol 7)

| Channel | Event | Payload |
|---|---|---|
| `private-store-account.{id}` | `store.order_changed` | `kind, order_id, order_number, branch_id, state, revision, confirmation_deadline_at, expected_ready_at, server_time` |
| the same | `store.account_changed` | `kind: session_revoked\|account_changed, server_time` |
| `private-driver.{id}` | `order.preparation_changed` | `kind, order_id, order_number, state, revision, expected_ready_at, ready_at, server_time` |
| `private-driver.{id}`, `private-order.{id}`, `private-user.{id}` | `order.status_changed` | unchanged |
| own channel of each app | `Illuminate\Notifications\Events\BroadcastNotificationCreated` | `event, title, message` and the references of the notification |

Events say "reload"; they are not the data. Customers' channels carry nothing about the preparation, and no driver position.

## 7. Notifications

Store `store.*`: `new_order`, `confirmation_reminder`, `confirmation_deadline_exceeded`, `admin_confirmed`, `taken_over`, `cancelled`, `estimate_changed`, `driver_assigned`, `driver_reassigned`, `driver_unassigned`, `driver_arrived`, `preparation_overdue`, `ready_by_admin`, `collected`, `issue_resolved`. May be muted: `driver_assigned`, `driver_reassigned`, `driver_unassigned`, `collected`, `ready_by_admin`.

Driver, new: `driver.order_estimate_changed`, `driver.order_ready_for_pickup`, `driver.order_preparation_overdue`, `driver.order_pickup_authorized`.

Customer: unchanged (`order.accepted`, `order.assigned`, `order.picked_up`, `order.driver_arrived`, `order.delivered`, `order.cancelled`, `order.cancellation_rejected`, `order.refunded`).

FCM: `notification {title, body}` and `data` with strings only, null values left out, `event_id` the same in list, socket and push: use it to drop duplicates. New notifications are dropped after 30 minutes. Store messages name the Android channel `store_orders_urgent` or `store_updates` and a sound; the formats for driver and customer are unchanged.

## 8. Compatibility

| | Previous backend | This backend |
|---|---|---|
| Driver app in use today | as now | works; a pickup that is not ready is refused with a readable message |
| New driver app | works, new parts hidden | complete |
| Customer app in use today | as now | works, no update |
| Store app | cannot be used | complete |

Release order: backend, store app to the first test store, driver app, then more stores. While drivers still use the old app, `pickup_requires_ready` can stay on: they only see the message instead of a countdown.
