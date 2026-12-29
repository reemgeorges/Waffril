# Driver trips, office return and driver pay (2026-12-20)

## Settings (Platform Settings → "Office & driver pay")

| Key | Meaning | Default |
|---|---|---|
| `office.name`, `office.address` | the office shown to drivers and admins | empty |
| `office.lat`, `office.lng` | picked on the map (click or drag) | empty |
| `office.arrival_radius_m` | a fix within this distance (+ its accuracy) counts as "at the office" | 300 |
| `office.return_policy` | `optional` (the driver chooses) or `required` | optional |
| `office.driver_rate_per_km` | pay per payable km | empty |
| `driver_pay.enabled` | compute trip earnings at all | **off** |
| `driver_pay.base_per_trip`, `driver_pay.per_delivery`, `driver_pay.minimum_per_trip` | pay components | empty |
| `driver_pay.pay_return_distance` | the return-to-office distance is payable | off |
| `driver_pay.allow_estimated_distance` | use the road estimate when a trip has no GPS distance | off |

Amounts are typed in the displayed denomination of the pay currency (the
operational currency, else the default one) and stored in stored units, with
the same conversion as every other admin money field. Nothing is paid and no
rate exists until an admin sets them; customer fees, checkout, coupons, order
totals and history are never read or written by this feature.

## Trip lifecycle

```
                assign first order
 (no trip) ───────────────────────────▶ ACTIVE ──(assign more orders: same trip)
                                          │
                 pickups / arrivals / deliveries in any sequence
                 (each order keeps its own status and timestamps)
                                          │ no order left open
                                          ▼
                              awaiting_return_decision
                    ┌─────────────────────┴──────────────────────┐
   POST trip/return │                                            │ POST trip/finish
                    ▼                                            ▼ (refused if return required)
        COMPLETED (return_locked)                    COMPLETED (ended_without_return)

  Admin: request return (driver notified; the trip can then only end with «Return to office»),
         close trip (override with a recorded reason → closed_by_admin).
  A trip whose only order was reassigned before pickup is CANCELLED (no_orders).
```

Start point: the office when the driver's last fix (≤ 5 min) is within the
arrival radius of the office or there is no fix; otherwise the recorded
location is stored as the start (`start_source = recorded_location`).

## Order status flow

```
pending → accepted → assigned → picked_up → driver_arrived → delivered
                         │           │             │
                         └───────────┴─────────────┴──→ cancelled
picked_up → delivered stays valid (older driver apps).
assigned → accepted when an admin unassigns the driver; assigned → assigned on reassignment.
```

## Distances

| Field | Source | Notes |
|---|---|---|
| `actual_distance_m` | validated GPS segments (`DriverMovementService`, `MovementTracker`; rules and measured accuracy in [driver-gps-accuracy.md](driver-gps-accuracy.md)) | added **once per segment** to the open trip, however many orders share it |
| `return_actual_distance_m` | the part driven while `returning` | **informational only since 2026-12-23** (never paid); 0 for trips returned since 2026-12-30, which end at the button |
| `return_locked_distance_m` | **2026-12-23**: OSRM road distance from the driver's position at `POST trip/return` to the office, snapshotted once (`return_lock_status = locked`) | the paid return distance; later movement, detours and not arriving change nothing; `pending_routing` while OSRM is unavailable (retried by the 5-minute sweep for 7 days, finalization and admin recalculation, always from the stored origin, never a straight line). Never voided by a later order |
| `estimated_distance_m` | road estimate (OSRM via `RoutePlanner`) of the visited stops in order: start/office → stores / customers in the real sequence → office or end | consecutive identical stops add nothing; computed when the trip is finalized; `estimate_source = straight_line` when OSRM is off (labelled approximate) |
| `return_estimated_distance_m` | the last leg back to the office | only when the driver returned |
| `payable_distance_m` | pay policy | see below |

The driver app's `distances` object labels each one (`actual_kind:
gps_validated`, `estimated_kind: road_estimate | approximate_estimate`); an
estimate is never presented as actual.

## Earnings (only when `driver_pay.enabled`)

```
basis      = actual    if the trip has validated GPS segments
           = estimated if no GPS distance and allow_estimated_distance
           = none      otherwise (payable distance 0, admin review)
delivery_m = basis distance − GPS distance driven while returning   (actual basis)
           = road estimate up to the return start                 (estimated basis)
return_m   = return_locked_distance_m when the return was started and locked, else 0
payable_m  = delivery_m + (pay_return_distance ? return_m : 0)

Example: delivery 222 m (GPS), return locked at 2,346 m (OSRM) →
payable 2,568 m whatever the driver drives afterwards.
earnings   = max(minimum_per_trip, base_per_trip + per_km × payable_km + per_delivery × delivered orders)
total      = earnings + admin adjustment (never negative)
```

The policy is snapshotted on the trip when it is finalized (`pay_policy`);
later setting changes do not alter it (an admin may *recalculate* a trip
before approval, which takes a new snapshot and is audited).

Settlement: `not_applicable` (pay off) | `pending_review` → `approved` →
`settled` (with a payment reference). Each step locks the trip row and writes
an audit entry; an adjustment returns the trip to review; a settled trip can
never change or be settled twice.

## Admin panel

* **Operations → Driver trips**: tabs Open / Completed / Pending review / All. The table shows trip number,
  driver, start, end, status, orders, delivery distance, return distance, total distance, driver pay (when
  enabled) and View. The filters are collapsed.
* **Trip page**: trip and driver, orders, the three distances, pay, and warnings that need attention (road
  distance not recorded yet, review needed). GPS origin, routing attempts and the map of the stops are in the
  collapsed section for troubleshooting. Actions: request return, close trip (override), recalculate,
  adjust, approve, settle.
* **Drivers**: columns «مجموع مسافات التوصيل للزبائن», «مجموع مسافات العودة للمكتب» and «إجمالي المسافات» in km
  with two decimals, for the chosen period (business days). Trips whose return distance is unknown are
  counted separately, never guessed.
* **Operations map**: the office marker, drivers carrying several orders (each order listed, current
  destination shown). Stale positions are drawn as "last known" and never get a driver leg.

Permissions: `trips.view`, `trips.manage` (return request / override),
`trips.settle` (recalculate / adjust / approve / settle). They are created by
the migration `2026_12_20_190000_add_december_admin_permissions` (no role is
changed).

## Return to office (2026-12-23, completes the trip since 2026-12-30)

`POST /api/v1/driver/trip/return`, optional fix `{lat, lng, accuracy_m, recorded_at, is_mocked}`. In one
transaction, under the driver's row lock:

1. **No unfinished order.** Every order whose `driver_id` is this driver and whose status is `assigned`,
   `picked_up` or `driver_arrived` counts, whatever trip it is in. Otherwise 409 `orders_open` with
   `data.unfinished_orders`. Delivered, cancelled and reassigned orders and offers not accepted yet do not count.
2. **A valid position now:** the sent fix, else the last reported one when recent. Otherwise 422
   `return_location_required`.
3. The origin and the office are stored and the trip is **completed** (`completion = return_locked`).

Then the road distance is asked from OSRM (the same `RoutePlanner` as for deliveries) and locked once.

* The driver does not have to go to the office, nor confirm an arrival. Nothing driven afterwards counts.
* **OSRM unavailable:** 200, `return_lock.status = pending_routing`, `distances.return_pending = true`. The trip is
  completed; the sweep retries from the stored origin, and the pay is computed when the distance is known.
* **Repeated calls** answer with the same trip. No second distance, no second pay.
* **A new order at the same moment:** the driver's row lock decides. Assigned first: the return is refused.
  Returned first: the order starts the next trip and the finished trip keeps its return distance.
* **Older apps:** `trip/finish` and `trip/arrived-office` after a return answer 200 with the same completed trip. A
  trip that was `returning` at the deployment is completed with its locked distance by the next call, the
  next order or the scheduler (`office.return_auto_complete_minutes`).
* **Example:** delivery 12 km, OSRM return 4 km: delivery 12, return 4, total 16, wherever the driver goes next.
  Whether the return is paid stays the setting `driver_pay.pay_return_distance`.

### Distances in the API

`distances.delivery_m`, `return_m` (`null` while unknown), `total_m` and `return_pending` on every trip. `GET
/driver/trips` accepts `from` and `until` (business days) and returns `totals {trips, delivery_m, return_m, total_m,
incomplete_trips}` for the whole period. Older fields are unchanged.

## Automatic settlement at zero balance (2026-12-30)

`POST /api/v1/driver/cash/settlements` (`DriverSettlementRequestService`), under the driver's row lock:

* Balance exactly zero (compared as `Money`) in every open day and nothing unresolved: the day is `settled` at once,
  `completed_automatically`, audit `settlement.auto_completed` with reason `zero_balance`. No payment and no
  ledger entry is created.
* Anything else: `pending_review`, with the reasons in `unresolved[]`: `cash_to_collect`,
  `restaurant_payment_pending`, `restaurant_payment_hold`, `trip_earnings_unsettled`. The administrator
  settles as before.
* Repeating the request returns the same rows. In Filament these are in the completed tab with
  «تسوية تلقائية — الرصيد صفر».

## Finalization safety (2026-12-24, phase 6)

* Earnings are computed outside any lock (routing can take seconds) and written under the trip's row lock
  only if the trip is still open to it: once, or by "recalculate" before approval. A trip approved or
  settled meanwhile is left unchanged and "recalculate" answers 409.
* The five-minute scheduler also finishes trips completed in the last 24 hours whose earnings were never
  written (process stopped in between). Older trips are never touched automatically; use "recalculate".
* A return whose road distance could not be locked (routing down) pays no return until the retry or
  "recalculate" succeeds.
