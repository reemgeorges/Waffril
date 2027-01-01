# Store Application and order preparation (phase 6, 2026-12-26)

The store application lets a store confirm approved orders, set the preparation time and mark orders ready. It adds to the existing order system; it does not replace any part of it. This page is the reference for developers and operators. The administrator guide and the full report are in Arabic: `WAFFRLI_PHASE_6_STORE_APPLICATION_REPORT_AR.md` in the repository root. Mobile contracts: `docs/mobile/phase-6-mobile-api-handoff.md`.

## 1. Architecture

```mermaid
flowchart LR
  C[Customer app and website] -->|customer API, unchanged| O[(orders)]
  A[Admin dashboard] --> OAS[OrderAdminService]
  A --> FS
  S[Store app] -->|/api/v1/store| FS[FulfilmentService]
  D[Driver app] -->|/api/v1/driver| DDS[DriverDeliveryService]
  OAS --> SM[OrderStateMachine]
  DDS --> SM
  SM --> O
  SM -->|same transaction| FS
  FS --> F[(order_fulfilments and events)]
  FS --> M[FulfilmentMonitor]
  SW[waffrli:fulfilment-sweep, every 15 s] --> M
  M --> AL[(operational_alerts)]
  M -.queued.-> DA[DispatchAdvisor] --> R[RoutePlanner, OSRM]
  FS --> N[Store, driver and admin notifications]
  N --> DB[(notifications)] & RV[Reverb] & FCM[FCM]
```

| Part | Where |
|---|---|
| All preparation transitions | `app/Services/Fulfilment/FulfilmentService.php` |
| Deadlines, alerts | `FulfilmentMonitor.php`, command `waffrli:fulfilment-sweep` |
| What each app may see | `FulfilmentPresenter.php` |
| Dispatch advice | `DispatchAdvisor.php` |
| Operations center, reports | `OperationsBoard.php`, `FulfilmentReport.php`; pages `/admin/order-operations`, `/admin/preparation-reports` |
| Accounts, PDF, sign-in, pauses, availability | `app/Services/StoreApp/*` |
| Store API | `routes/api/v1/store.php`, `app/Http/Controllers/Store/*` (guard `store`) |

`orders.status` stays the public lifecycle, written only by `OrderStateMachine`. Preparation has its own record (`order_fulfilments`, one per order). The driver's progress is derived from both. These three are never merged into one status:

| Dimension | Values | Seen by |
|---|---|---|
| Public order status | `pending accepted assigned picked_up driver_arrived delivered cancelled` | everyone |
| Preparation | `awaiting_store issue preparing ready collected cancelled` | administrators, store, assigned driver (part) |
| Pickup progress | `unassigned offered assigned en_route arrived_at_store collected` | administrators, store, assigned driver |

Lateness and an expired deadline are conditions calculated from times. They are not states, so nothing has to "enter" or "leave" them.

## 2. Flow

```mermaid
sequenceDiagram
  participant C as Customer
  participant A as Administrator
  participant B as Backend
  participant S as Store app
  participant D as Driver
  C->>B: order (pending)
  A->>B: approve
  alt store uses the application
    B->>S: new order, deadline 3 min
    Note over C: still pending
    S->>B: confirm, 20 min
    B->>C: accepted
  else manual store
    A->>B: approve with the agreed minutes
    B->>C: accepted
  end
  Note over B: preparation starts now, ready = now + minutes
  B-->>A: advice: when to send which driver
  A->>B: assign a driver (or delivery offers)
  D->>B: arrived at the store
  S->>B: ready
  B->>D: ready for pickup
  D->>B: pickup (picked_up)
  D->>B: arrived, delivered (unchanged)
```

```mermaid
stateDiagram-v2
  [*] --> awaiting_store: approved, application store
  [*] --> preparing: approved with minutes, manual store
  awaiting_store --> preparing: store confirms (also late), or administrator on its behalf
  awaiting_store --> issue: store rejects
  issue --> awaiting_store: administrator asks again
  issue --> preparing: administrator confirms after agreement
  preparing --> preparing: time changed, problem reported or solved
  preparing --> ready: store, or administrator with a reason
  preparing --> collected: pickup of a manual or authorized order
  ready --> collected: driver collects
  awaiting_store --> cancelled
  issue --> cancelled
  preparing --> cancelled
  ready --> cancelled
  collected --> [*]
  cancelled --> [*]
```

Rules worth knowing:

- **Approval:** for an application store the order stays `pending` and the store's deadline starts. The change `pending → accepted` happens exactly once, at the final confirmation, whoever makes it. For a manual store the administrator enters the minutes at approval (422 `preparation_required` without them), so there is no waiting.
- **Manual or application** is decided at approval and stored on the order (`processing_mode`, `mode_reason`). The application is used only when the platform switch, the store and the branch are on **and** an active account covers the branch. Switching something off later never rewrites an order in progress: an urgent `app_unavailable` alert asks an administrator to take it over.
- **Deadline passed:** nothing is confirmed or cancelled automatically. Administrators get an urgent alert; the store may still confirm until somebody else does.
- **Rejection** does not cancel. An administrator asks again, confirms after an agreement, or cancels. Products are never substituted.
- **Ready** is recorded only when someone says so. An authorized pickup without it leaves `ready_at` empty and sets `collected_without_ready`.
- **Time changes:** `add` counts from the current expected time (or from now when that has passed), `remaining` from now. The first estimate is kept for the reports.
- **A driver's removal or replacement** clears the arrival and the advice; preparation continues.
- **A store's own pause** stops new orders. Orders that were placed before it can still be approved. A closure by an administrator blocks approval as before, and ends an open store pause.
- **Orders approved before this release** have no preparation record. They finish the way they started, and get no invented times.

## 3. Permissions

Administrators (new permissions belong to nobody but the super administrator until they are granted):

| Permission | Allows |
|---|---|
| `store_app.manage` | switch the application on or off per store and branch; accounts, passwords, PDF, sessions |
| `fulfilment.manage` | confirm for the store after its deadline or a rejection, change times, mark ready, solve problems |
| `fulfilment.override` | confirm **before** the deadline (reason), take an order over, authorize a pickup without "ready" |
| `fulfilment.reports` | preparation reports and export |
| `orders.accept` (existing) | approve, including the minutes for a manual store |
| `orders.view` (existing) | operations center |
| `orders.assign` (existing) | receives driver alerts |

Store accounts: roles `manager` and `employee`; permissions `orders.confirm`, `orders.estimate`, `orders.ready`, `catalog.availability`, `branch.pause`. `null` on the account means all five. The settings `extension_policy` and `pause_policy` limit two of them; by default only managers may pause.

A store account sees only application orders of its own enabled branches. Everything else answers 404, also when the order exists. It never receives the customer's name, phone, address or position, an amount, or the driver's phone or position.

`account.store` (sign-in, `GET store/me`, `PATCH store/profile`, password change) is `{id, name, logo_url, logo_thumb_url}`; both links are built as in the Customer API and are `null` without a picture (2026-12-31).

## 4. Settings

Platform settings, sections "Store Application and preparation" and "Driver and pickup alerts".

| Setting `fulfilment.*` | Default | Applies |
|---|---|---|
| `store_app_enabled` | on | at once, for orders approved from now on (kill switch) |
| `confirmation_deadline_minutes` | 3 | **fixed per order** at approval |
| `confirmation_reminder_minutes` | 2 | fixed per order; 0 = no reminder |
| `default_preparation_minutes` | 20 | suggestion only; store and branch may have their own |
| `min_…`, `max_preparation_minutes` | 1, 180 | at once, for new entries |
| `extension_policy` | all | at once |
| `extension_reason_minutes`, `extension_reason_from` | 15, 3rd change | at once |
| `pickup_requires_ready` | on | at once |
| `pause_policy` | managers | at once |
| `unassigned_alert_minutes` | 10 before ready | fixed per order |
| `smart_dispatch` | on | at once |
| `arrival_buffer_minutes` | 3 | fixed per order |
| `driver_late_minutes`, `driver_waiting_minutes`, `ready_waiting_minutes` | 10, 10, 15 | fixed per order |

Changing a setting never moves a deadline that is already running.

## 5. Scheduler

`waffrli:fulfilment-sweep` runs every 15 seconds in the existing `scheduler` container (`withoutOverlapping`, batches of 200, at most 5 per run). Each order stores its next moment of interest in the indexed column `next_due_at`, so a run with nothing to do is one index lookup.

- **Tolerance:** reminders, deadlines and alerts appear up to about 15 seconds late, plus the run time. The deadline itself is exact: `deadline_passed` is calculated when it is read, not written by the scheduler.
- A missed run loses nothing; the next one catches up. Each alert is opened once (unique `open_key`), also with two schedulers.
- An error in one order is logged and does not stop the others.
- Read-only check: `php artisan waffrli:fulfilment-reconcile` (exit code 1 = something contradicts).

## 6. Alerts and notifications

| Alert | Severity | Opens when | Ends when |
|---|---|---|---|
| `confirmation_timeout` | urgent | deadline passed | confirmed, rejected, taken over or cancelled |
| `store_rejected`, `store_issue` | urgent | the store reports it | an administrator solves it |
| `app_unavailable` | urgent | application or accounts switched off during an order | taken over, or available again |
| `pickup_blocked` | urgent | a pickup was refused because it is not ready | ready or authorized |
| `ready_without_driver` | urgent | ready, no driver | a driver is assigned |
| `driver_required` | warning | 10 minutes before ready, or earlier when the road needs it | assigned |
| `preparation_overdue` | warning | expected time passed, application orders only: a store without the application never reports readiness | ready or new time |
| `driver_late`, `driver_waiting`, `ready_waiting` | warning | thresholds in section 4 | arrival, pickup |

Reading an alert or a notification does not solve it. It ends when its cause ends.

| Event | Store | Driver | Administrators | Customer |
|---|---|---|---|---|
| Approved (application) | new order, sound | | | |
| Reminder; deadline passed | sound | | alert | |
| Confirmed | when an administrator did it | | live refresh | `order.accepted` |
| Rejected, problem | when solved | | alert | |
| Time changed | when an administrator did it | yes | notification | |
| Overdue (application orders only) | yes | yes, unless the pickup is already allowed | alert | |
| Driver assigned, changed, removed | yes, can be muted | existing | existing | existing |
| Driver at the store | sound | | live refresh | |
| Ready | when an administrator did it, can be muted | yes | notification | |
| Pickup authorized | | yes | | |
| Collected | yes, can be muted | | live refresh | `order.picked_up` |
| Cancelled | yes | existing | existing | existing |

Every channel (list, live, push) carries the same `event_id`, derived from the event, so retries never tell anyone twice. A push is dropped when it is older than 30 minutes or when the order has moved on.

## 7. Dispatch advice

`send at = expected ready time − road time to the store − arrival buffer`. Up to 10 nearest available drivers with a recent position are compared in **one** OSRM `table` request, in a queued job, never while an administrator waits. The administrator always decides.

When there is no driver, no recent position, no answer from the router (then 30 seconds of silence before the next attempt) or the setting is off, the screen names the reason and the fixed rule remains: an alert 10 minutes before ready. No road time is ever invented.

## 8. Credentials

- The temporary password exists only in memory and in the PDF; the database has its hash. The PDF is streamed once to the signed-in administrator (`no-store`), is not written to disk and has no download address. There is no function that shows a password.
- A lost sheet: "New password and sheet". The old password and all sessions end.
- The account, its branches and the PDF are made in one transaction, with a one-time key per form: a failed PDF leaves no account behind, a repeated click creates no second one.
- The first sign-in requires a new password (at least 10 characters). Until then only `GET me`, `POST password` and `POST logout` answer.
- Sign-in is limited per user name and per address, and gives the same answer for an unknown name and a wrong password.
- Suspending an account or resetting its password ends its sessions and push devices. Switching the store off refuses all its accounts at once (403 `store_app_disabled`).

## 9. Reports

`/admin/preparation-reports`, up to 366 days, by store, branch or driver, with CSV export of up to 10,000 orders. Only recorded times are used. An order without a needed time is left out of that line and the line says how many orders it used; a missing value is never counted as zero.

| Time | From → to | Belongs to |
|---|---|---|
| Approval | order placed → approved (immediate orders) | WAFFRLI |
| Handling after no answer | deadline → administrator's confirmation | WAFFRLI |
| Store's answer | first request → first confirmation or rejection | store |
| Actual preparation | confirmed → ready | store |
| Preparation delay | first expected time → ready, at least 0 | store |
| Assignment | confirmed → first driver | drivers |
| Ready without driver | ready → first driver, at least 0 | drivers |
| Way to the store | set off → arrived | drivers |
| Driver waiting | arrived → collected | store |
| Ready order waiting | ready → collected | drivers |
| Total | order placed → collected | all |

The percentages name their own base (for example "of orders sent to the application").

## 10. Money and stock

No financial formula, amount, column or service was changed. The points of contact are:

- the order becomes `accepted` later for application stores; nothing is calculated at that moment;
- a pickup that is not allowed yet (`order_not_ready`) is stopped before the status change, and its transaction is rolled back, so no payment or trip record can be half done;
- cancelling uses the existing cancellation and refund path.

`FinancialInvariantsTest` compares totals, payments, restaurant shares, driver cash, settlements, wallet and refunds with a baseline recorded on the previous release (`f49d9e3`): identical in manual and application mode, on SQLite and MySQL. Stock stays unlimited as decided. A store changes availability only, never quantities or prices, and never an existing order.

## 11. Races

Lock order is always order, then preparation. `FulfilmentConcurrencyTest` runs real parallel processes on MySQL: two confirmations, confirmation against an administrator, against cancellation, two scheduler runs. One wins; the others get 409 with the current state. `operation_id` (unique per order) makes a repeated press return the first result.

Error codes: `docs/mobile/phase-6-mobile-api-handoff.md`, section 5.

## 12. Migrations and rollback

Run in this order by `php artisan migrate --force`; the existing deployment does it.

| Migration | Does |
|---|---|
| `2026_12_26_100000_add_store_application` | two columns on `stores` and `branches` (off, null); `store_accounts`, `store_account_branches`, `branch_pauses`; disabled app version rows; the actor `store` in one check constraint |
| `2026_12_26_110000_create_order_fulfilment_tables` | `order_fulfilments`, `order_fulfilment_events`, `order_issues`, `operational_alerts` |
| `2026_12_26_120000_add_store_application_permissions` | four permissions |

All are additive. No existing row is changed, no order gets an invented time, every store starts as manual. The old release keeps working with the new tables, so app, queue and scheduler containers may be replaced one after another. Replacing the check constraint on `order_status_histories` reads that table once and holds it briefly.

**Going back, mildest first:**

1. Switch off `fulfilment.store_app_enabled`, or one store or branch. New approvals are manual at once; take over the orders that raise `app_unavailable`. No deployment.
2. Switch off `smart_dispatch` or `pickup_requires_ready` if only those cause trouble.
3. Deploy the previous release. It ignores the new tables; leave them in place. Orders still in `awaiting_store` are ordinary `pending` orders there and can be accepted.
4. `migrate:rollback` only when no store ever confirmed an order; otherwise the first migration refuses, because history rows would have to be rewritten. Then restore the backup, which loses everything since it was made.

## 13. Measurements

MySQL 8.0.46 on a development container with 4 cores; 40,000 finished and 300 open orders, 10 accounts (`WAFFRLI_BENCHMARK=1`, `FulfilmentPerformanceTest`). They show the order of magnitude, not the speed of the production server.

| Request | Queries | Time | Answer |
|---|---|---|---|
| Store dashboard | 16 | 28 ms | 1.2 KB |
| Store: orders in progress (20) | 12 | 26 ms | 20 KB |
| Store: all orders, first page | 12 | 111 ms | 20 KB |
| Store: search by number | 13 | 172 ms | 23 KB |
| Operations center | 13 | 156 ms | |
| Preparation report, 31 days | 13 | 1,161 ms | |
| Approve and notify 10 employees | 113 | 141 ms | |
| Sweep, nothing due | 1 | 0.5 ms | |
| Sweep, 200 orders due at once | 2,206 | 3.1 s | |
| Advice, 300 drivers, 10 compared (router faked) | 2 | 22 ms | |

The number of queries does not grow with the number of rows on a page; three tests in the normal suite check this. A real OSRM answer comes on top of the last line.

## 14. Limits

- Sound, background delivery and battery savers can only be tested with the finished app on real phones.
- The store application has no iOS critical alerts; a phone on silent stays silent.
- Alerts can be about 15 seconds late (section 5).
- "Driver on the way" is recorded only when the driver opens the navigation. "Driver at the store" is a button, not a measurement.
- Dispatch advice does not reserve a driver and does not combine several stores into one route.
- One rejection concerns the whole order. Changing the items of an order does not exist in WAFFRLI, so a missing product ends in an agreement, a new order or a cancellation.

## 15. Self-pickup: the customer collects the order (2027-01-02)

Code: `PickupService`, `StoreSettlementService`, `FulfilmentService::handOver*`. Tables `order_pickups`, `store_settlements`,
`store_settlement_entries`. App instructions: `WAFFRLI_STORE_PICKUP_FLUTTER_PROMPT.md` (repository root).

### Switching it on

1. Branch → edit → "Self-pickup" (off for every existing branch) and, if needed, delivery off. A branch keeps at least one.
2. The platform switch `orders.pickup_enabled` (on) stops new pickup orders everywhere when it is turned off. Orders in
   progress finish normally.
3. A store with the Store Application needs the app version with the handover first. Until then an administrator hands over.

### Flow

Approval, deadline, confirmation with minutes, preparation, problems and takeover are those of section 2. Then:

* **Ready** tells the customer. For delivery orders readiness stays internal.
* **Handover:** `POST /api/v1/store/orders/{order}/handover`, or "Hand over to customer" in the dashboard. It needs the state
  `ready`, the customer's 6-digit code, and a confirmation that the cash was received when some is due. It ends the order
  (`delivered`, preparation `collected`) and records who confirmed and when.
* **Code:** stored encrypted, shown only to the customer. Five wrong tries block it for 10 minutes.
* **Without the code:** an administrator with `fulfilment.override` writes a reason. Recorded as an exception; also the only way
  to hand over an order that was never marked ready.
* **No driver:** assignment, offers, advice and the driver alerts exclude these orders; the server answers 409 `pickup_order_no_driver`.
* **The customer does not come:** alert `pickup_uncollected` after `fulfilment.pickup_uncollected_minutes` (30), and a reminder to
  the customer after `fulfilment.pickup_reminder_minutes` (0 = off). Nothing is cancelled or refunded automatically. An
  administrator cancels with the reason "customer unreachable" if needed; money and stock follow the existing cancellation.

### Money

No delivery fee, trip, driver pay, driver cash or driver settlement. The customer's cash stays with the restaurant
(`order_payments.collected_by_branch_id`). At the handover one entry records what each side owes, from the order's own snapshot:

`entry = what the restaurant is owed (restaurant payable of the order) − cash it took`

Positive: WAFFRLI owes the restaurant. Negative: the restaurant owes WAFFRLI. With a restaurant discount of 10 %:

| Order | Customer pays | Cash at the restaurant | Restaurant is owed | Entry |
|---|---|---|---|---|
| Cash, 100 | 100 | 100 | 90 | −10 |
| Wallet, 50 | 50 | 0 | 45 | +45 |
| 100: wallet 40, cash 60 | 100 | 60 | 90 | +30 |
| PLUS 15 %, 100, cash | 85 | 85 | 90 | +5 |
| Package, 150, cash | 150 | 150 | 135 | −15 |

Finance → "Restaurant accounts" lists the entries. An administrator with `settlements.manage` settles them or adds an adjustment with
a reason; both are audited. A cancelled order has no entry. A refund after the handover is a wallet credit from WAFFRLI and does not
change the entry; if the restaurant has to bear it, add an adjustment.

### Migration and rollback

`2027_01_02_100000_add_customer_pickup` only adds columns and tables; existing orders become `delivery`. To stop: switch the platform
setting off. Do not roll the migration back once pickup orders exist.

## 16. Packing marks shared by the store's devices (2027-01-04)

Code: `OrderPacking` (called by `FulfilmentService::setPackedByStore`), event `StoreOrderPacked`, table `order_packed_lines`,
column `order_fulfilments.packing_version`. App instructions: `WAFFRLI_FINAL_BACKEND_FLUTTER_HANDOFF.md` (repository root).

* **Entries:** one per ordinary line, one per component of a package, from the order's own snapshot. Quantities add none, and a
  package line itself has no mark (`packed: null`).
* **`PUT /api/v1/store/orders/{order}/packed`** `{lines: [{item_id, index, packed}], expected_version?}`, 1 to 100 lines, all or
  nothing. Permission `orders.ready`. Each line names its final state: a repeated request answers 200 with the same version and
  announces nothing. Any authorized employee may remove a colleague's mark.
* **Refusals, in this order:** 400 malformed request, 403 `permission_denied`, 404 `order_not_found`, 409 `taken_over`,
  409 `packing_closed` (not in preparation), 422 `packing_line_invalid`, 409 `packing_version_conflict`.
* **`expected_version`** (optional) is for marks kept while offline. When it is not the current version and the request would
  change something, nothing is written; the 409 carries `data.packing` and the current state of the requested lines. Without it
  the last request for a line holds.
* **`packing {version, can_edit, packed_count, total_count}`** in every answer that carries the order details. Lists and the
  dashboard are unchanged. Version and marks are read in one statement.
* **Event `store.order_packed`** `{order_id, branch_id, version, lines, server_time}` to the accounts that `store.order_changed`
  reaches, after the commit, changed lines only. The connection in `X-Socket-ID` is left out; a malformed id is ignored.
* **Independent of the order:** no status, `revision`, time, amount, notification, push, alert or timeline entry changes, and
  "ready" never requires a mark. The warning about unmarked lines is the app's.
* **Races:** the order row is locked first, then the preparation, as for every store action. After "ready", cancellation or
  takeover a late mark is refused. Proven on MySQL in `FulfilmentConcurrencyTest`.

**Rollback:** the previous code runs with the migration in place. Rolling the migration back deletes the marks only.
