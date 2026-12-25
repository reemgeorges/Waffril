# WAFFRLI: Phase 7 driver backend report (2026-12-25)

- **Branch:** `claude/driver-phase-7-followup`, from `main` at `ddcaad4`. Not merged, not deployed.
- **Contracts and JSON examples for the app:** `WAFFRLI_PHASE_7_DRIVER_MOBILE_HANDOFF.md`.
- **Data used:** synthetic only. Production was not opened, and no real notification was sent.

## 1. Result

| # | Request | State |
|---|---|---|
| 1 | Stores without the application | Cause found and fixed |
| 2 | Driver support contact | New public endpoint; the owner has to fill in the numbers |
| 3 | Administrative pickup authorization | New fields |
| 4 | Android notifications | Replacement and quiet channel added; two limits, section 5 |
| 5 | Offline restaurant payment | Was **not** implemented; now there is a review workflow |
| 6 | Office arrival review | No such workflow exists; nothing invented, section 7 |
| 7 | Verified Flutter information | In the privacy documents, with its limits |
| 8 | Delivery | Tests, contracts, both documents, pull request |

## 2. Stores without the Store application

**Cause.** `OrderFulfilment::isOverdue()` looked only at the state and the expected time. A store without the application never reports "ready", so every such order became late at its estimate. That one rule fed the driver field, the alert, the notification, the dashboard group and the scheduler.

**Rule now**

| | Store with the application | Store without it | Taken over by an administrator |
|---|---|---|---|
| Can be late | yes | no | administrators only |
| Driver countdown (`expected_ready_at`) | yes | no, `null` | no, `null` |
| Estimate (`estimated_ready_at`) | yes | yes | yes |
| Driver delay notification | yes, unless pickup was authorized | never | never |

- One method decides, so these agree: offers, active orders, details, trip, live event, push, scheduled job, alerts, operations page and its filter.
- Pickup rules, the administrator's "mark ready" and "change time", and all payment code are unchanged.
- An alert that is wrongly open at the moment of deployment closes at the order's next change, at the latest at pickup or cancellation.

## 3. Driver support contact

`GET /api/v1/driver/support`: public, limited per IP address, also for disabled drivers. It uses the same settings as the store and customer apps (Platform settings > Support): several numbers, WhatsApp, Arabic and English labels. No administrator account data is in it.

## 4. Administrative pickup authorization

`pickup_authorized_by_admin` and `pickup_authorized_at` are read from the order's stored record. They survive a restart, a new sign-in, a refresh and a new driver. The administrator's name is not sent. `can_pick_up` is unchanged.

## 5. Android notifications

- Each order has one tag, `order-{id}`. A cancellation or reassignment replaces the older notification, also with the app closed.
- A changed time and a delay use the quiet channel `driver_order_updates`. Google's API description says that FCM uses the app's default channel when the app has not created the named one, so today's app keeps working.
- Before sending, a waiting message is checked against the order. Out-of-date preparation and assignment messages are dropped after pickup, cancellation and reassignment.
- **Limits:** FCM has no group field for Android. The app itself removes the notification after pickup and delivery, because we send no silent removal message. Replacement was tested as far as the message we send, not on a phone.

## 6. Offline restaurant payment

1. The driver's app sends a claim when the normal confirmation is refused because the order was cancelled, delivered or reassigned.
2. Administrators with `settlements.manage` get an alert. They decide on the new page **Finance > Late restaurant payments**.
3. **Approve** records the order's payment for the driver who paid. **Reject** needs a reason, which the driver sees. A rejection can be corrected later; an approval is final.

| Protection | How |
|---|---|
| No automatic approval | only the administrator's action writes the payment |
| No duplicates | one claim per driver and order, one payment per order, checked under the order's lock and by unique database keys |
| No false claims | only a driver who really had the order; the amount must equal the restaurant payable |
| Audit trail | claim, approval and rejection are logged with the person, time, amount and note |
| Settlement | existing formulas unchanged. The payment counts on the day of **approval**, so a closed day stays closed |
| No second payment by the new driver | after an approval the current driver is told that the restaurant was paid |

**Limit: the restaurant took the money twice.** If the second driver's payment is already recorded, the claim cannot be approved, because WAFFRLI owes the restaurant once. The administrator settles that with the restaurant and closes the claim with a note. The first driver's money is then not repaid through the system.

New table: `restaurant_payment_claims`. No existing table or record changes.

## 7. Office arrival

`admin_review` marks an arrival accepted without a usable position. No screen or action lets an administrator decide on it. Administrators review the trip's earnings, and that status is already in the API (`earnings.settlement_status`). Compensation and the locked return distance are untouched.

## 8. Privacy documents

Added to `docs/legal/` as reported by the Flutter developer, not checked by us:

- `TRACK_WHILE_AVAILABLE` is off in the current production configuration and the tested APKs. An available driver without work sends no position.
- About 12 seconds between positions during work.
- Crashlytics and Performance Monitoring are off, and Google Analytics is absent.
- Not verified: GPS on a physical phone, and builds distributed earlier.

The policy is still an unpublished draft.

## 9. Tests

| Run | Result |
|---|---|
| Whole backend suite, SQLite, final code | 1308 tests: 1269 passed, 39 skipped, 0 failed |
| Store, driver, push and schema tests on MySQL 8.0 | 356 tests: 345 passed, 9 skipped, 2 failed; both fixed and passed when run again |
| Simultaneous requests on MySQL: store orders and restaurant payments, driver offers | 10 tests passed |
| API inventory, OpenAPI and mobile contract; code style | Passed |

- The 39 skipped tests need MySQL or another service that this run did not have. The pull request's checks run on MySQL 8.4.
- The two MySQL failures were in tests, not in the application: the new table's constraints had no rejection case yet, and an older test sent an assignment to a driver who did not have the order. Such a message is now dropped on purpose, so the test uses the order's own driver.
- New tests: 9 for stores with and without the application, 5 for late payments, and one race in which a normal payment, a claim, an approval and a rejection arrive together. Only one payment is recorded.
- Not tested: a physical phone, real FCM delivery, and production.

## 10. Files

| Area | Files (`backend/`) |
|---|---|
| Lateness | `app/Models/OrderFulfilment.php`, `app/Services/Fulfilment/{FulfilmentMonitor,FulfilmentPresenter,OperationsBoard}.php`, `app/Filament/Pages/OrderOperationsPage.php`, `app/Events/Realtime/OrderPreparationChanged.php` |
| Trip | `app/Http/Resources/Model/Driver/DriverTripResource.php`, `app/Http/Controllers/Driver/DriverTripController.php` |
| Support | `app/Support/Settings/PlatformSettings.php`, `app/Http/Controllers/Driver/DriverAuthController.php`, `app/Http/Controllers/Store/StoreAuthController.php` |
| Notifications | `app/Notifications/{DriverPreparationUpdate,DriverOrderUpdate,DriverRestaurantPaymentClaimUpdate}.php`, `app/Jobs/Push/SendPushMessage.php`, `app/Services/Push/FcmHttpV1Transport.php`, `app/Services/Notifications/AdminAlerts.php` |
| Late payments | migration `2026_12_27_100000_create_restaurant_payment_claims_table.php`, `app/Models/RestaurantPaymentClaim.php`, `app/Services/Driver/RestaurantPaymentClaimService.php`, its driver controller, request, resource and policy, `app/Filament/Resources/RestaurantPaymentClaims/` |
| Routes, texts | `routes/api/v1/driver.php`, `lang/{ar,en}/{admin,messages,notifications}.php` |
| Tests | `tests/Feature/StoreApp/StoreWithoutAppTest.php`, `tests/Feature/Driver/RestaurantPaymentClaimTest.php`, `FulfilmentConcurrencyTest.php`, `MobileApiContractTest.php`, `WaffrliMySqlSchemaTest.php`, `NotificationLocalizationTest.php`, `tests/Support/` |
| Documents | `docs/waffrli/{driver-api,store-application,realtime-and-push,api-inventory}.md`, `docs/waffrli/openapi/`, `docs/waffrli/database/`, `api-tests/`, `docs/legal/` |

The total in the customer phase 7 report was also corrected, from 1280 to 1293 tests.

## 11. What the owner has to do

1. Fill in the driver support numbers: Platform settings > Support.
2. Give `settlements.manage` to whoever reviews late payments, if they do not have it.
3. Decide on the merge. It deploys automatically and runs one migration that adds a table. Take a backup first, as before.

## 12. Main code after the change

```php
// OrderFulfilment
public function driverReadyAt(): ?Carbon
{
    return $this->isStoreManaged() ? $this->current_ready_at : null;
}

public function isOverdue(?Carbon $now = null): bool
{
    return $this->isAppMode() && $this->state === FulfilmentState::Preparing
        && $this->current_ready_at !== null && ($now ?? now())->gte($this->current_ready_at);
}
```

```php
// FulfilmentPresenter
public static function forDriver(Order $order, bool $pickupRequiresReady): ?array
{
    $f = $order->fulfilment;
    if ($f === null || ! ($f->state->isConfirmed() || $f->state === FulfilmentState::Collected)) {
        return null;
    }
    $progress = self::pickupProgress($order, $f, false);
    $canPickUp = $order->status === OrderStatus::Assigned
        && ($f->state === FulfilmentState::Ready || ! $f->isStoreManaged() || $f->pickup_authorized_at !== null || ! $pickupRequiresReady);

    return [
        'state' => $f->state->value,
        'state_label' => $f->state->label(),
        'revision' => (int) $f->revision,
        'preparation_started_at' => self::iso($f->preparation_started_at),
        // false: nobody at the store marks the order ready (no application, or taken over): no countdown, never late.
        'readiness_tracked' => $f->isStoreManaged(),
        'expected_ready_at' => self::iso($f->driverReadyAt()),
        'estimated_ready_at' => self::iso($f->current_ready_at),
        'is_overdue' => $f->isStoreManaged() && $f->isOverdue(),
        'ready_at' => self::iso($f->ready_at),
        'pickup_progress' => $progress,
        'pickup_progress_label' => __('fulfilment.pickup.'.$progress),
        'arrived_at_store_at' => self::iso($f->store_arrived_at),
        'can_pick_up' => $canPickUp,
        'pickup_blocked_reason' => $order->status === OrderStatus::Assigned && ! $canPickUp ? 'order_not_ready' : null,
        // An administrator allowed the pickup before readiness. Belongs to the order: it survives a new driver. Never says who.
        'pickup_authorized_by_admin' => $f->pickup_authorized_at !== null,
        'pickup_authorized_at' => self::iso($f->pickup_authorized_at),
        'server_time' => now()->toIso8601String(),
    ];
}
```

```php
// SendPushMessage
protected function isRelevant(array $rule): bool
{
    $row = DB::table('orders')->leftJoin('order_fulfilments', 'orders.id', '=', 'order_fulfilments.order_id')
        ->where('orders.id', $rule['order_id'])->first(['order_fulfilments.state', 'orders.driver_id', 'orders.status']);

    return $row !== null
        && (($rule['states'] ?? null) === null || in_array($row->state, $rule['states'], true))
        && (! isset($rule['order_statuses']) || in_array($row->status, $rule['order_statuses'], true))
        && (! isset($rule['driver_id']) || (int) $row->driver_id === (int) $rule['driver_id']);
}
```

The other complete functions are in the pull request.
