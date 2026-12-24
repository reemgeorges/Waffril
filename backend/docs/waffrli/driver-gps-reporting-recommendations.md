# Driver GPS reporting — recommendations (2026-12-24, phase 5)

**Status: recommendations only. The reporting contract is unchanged** (the driver app keeps
sending `POST /api/v1/driver/location` about every 12 s while it has an active delivery or trip;
the server rate limit stays 12 per minute).

## Measured cost of one report (isolated test, SQLite, synthetic data)

| report | queries | writes | response bytes |
|---|---|---|---|
| moving (111 m since the previous sample) | 13 | 7 | 213 |
| stationary (0 m) | 12 | 6 | 211 |

Writes per report: the movement state, the daily distance row (insert-or-ignore + update), the
per-order distance row(s), the driver's last position, and the broadcast to the admin map
(queued). A stationary driver therefore costs ~6 writes every 12 s (~1,800 writes per hour per
driver) without adding distance.

## Constraints any change must respect

* Distance and pay come from validated segments; the trip's distance must not change.
* The admin map marks a position stale after `WAFFRLI_DRIVER_LOCATION_STALE_MINUTES` (10 min).
* The return lock and the navigation origin accept a position no older than
  `WAFFRLI_ROUTING_MAX_FIX_AGE` (30 s) ×4 = 120 s for finish/arrival, 30 s for the return origin
  (the app sends a fresh fix with those requests, so this does not depend on the reporting rate).
* Idle trips are closed by the scheduler from trip activity, not from GPS frequency.

## Options (not implemented)

1. **Adaptive client interval (recommended, Flutter change):** after 3 consecutive samples with
   displacement < 15 m and speed < 1 m/s, report every 45–60 s; return to 12 s on the first
   sample with displacement ≥ 15 m or on any order/trip action. Expected saving for a waiting
   driver: ~75 % of reports and writes. Keeps the admin map well inside its 10-minute stale limit.
2. **Server short-circuit for 0 m samples (backend change):** when a validated sample adds no
   distance, update only the movement state and last position (skip the daily/order distance
   updates). Saves ~3 writes per stationary report, but `observed_seconds` statistics would no
   longer accumulate while stationary — needs a product decision before changing.
3. **Coalesce admin-map broadcasts:** already throttled on the map (2 s); no change needed.

Decide on option 1 with the Flutter team first; option 2 only if write volume is still a concern.
