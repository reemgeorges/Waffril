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
                RETURNING ──(new order assigned)──▶ ACTIVE    COMPLETED (ended_without_return)
                    │
  POST trip/arrived-office
                    ▼
                COMPLETED (returned_to_office)

  Admin: request return (driver notified; the trip can only end at the office),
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
| `actual_distance_m` | validated GPS segments (`DriverMovementService`: accuracy, staleness, duplicates, ordering, jumps, gaps) | added **once per segment** to the open trip, however many orders share it |
| `return_actual_distance_m` | the part driven while `returning` | kept only when the driver actually returned; reset to 0 (still counted as delivery distance) when a new order interrupts the return |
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
delivery_m = basis distance − return part
return_m   = return part if the driver returned, else 0
payable_m  = delivery_m + (pay_return_distance ? return_m : 0)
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

* **Operations → Driver trips**: tabs Open / Completed / Pending review / All;
  filters by status, driver, office, settlement and start date; columns for
  orders, actual / estimated / payable distance, earnings and settlement.
* **Trip page**: driver, start point, office, return status (required,
  requested by, started, arrived, distance at arrival, override), orders in
  sequence with their own times and outcome, distances, earnings breakdown,
  settlement, and a map of the stops (dashed lines are estimates between
  stops, not a GPS path: no full GPS route is stored). Actions: request
  return, close trip (override), recalculate, adjust, approve, settle.
* **Operations map**: the office marker, drivers carrying several orders
  (each order listed, current destination shown), drivers returning to the
  office ("Returning to Office", route to the office). Stale positions are
  drawn as "last known" and never get a driver leg.

Permissions: `trips.view`, `trips.manage` (return request / override),
`trips.settle` (recalculate / adjust / approve / settle). They are created by
the migration `2026_12_20_190000_add_december_admin_permissions` (no role is
changed).
