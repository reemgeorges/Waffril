# Driver GPS reporting — recommendations (2026-12-24, updated in phase 6)

**Status: decided — keep the ~12 s interval. No adaptive or stationary reporting for now.** The Flutter
team's simulation showed that slower reporting while stationary can create about 50–76 m of false
movement per hour. How distance is measured, and its accuracy: [driver-gps-accuracy.md](driver-gps-accuracy.md).

The reporting contract is unchanged (the driver app keeps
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

## What an adaptive interval would need first

Not planned. If it is reconsidered, the backend requirements are:

1. Repeat the simulation in `tests/Support/GpsSimulation.php` with the proposed intervals and show that
   parked metres do not rise and that a departure is not shortened.
2. Never leave more than 90 s between readings: longer counts as an interruption, and a trip change
   inside it is not bridged. Over 300 s nothing is bridged at all.
3. Send a reading immediately when movement resumes and on every order or trip action: a departure is
   confirmed by the following reading, so a slow second reading delays it.
4. Keep `sample_id`, `recorded_at` and `accuracy_m` on every reading, in order, at most 45 s old.
5. Keep the admin map inside its 10-minute stale limit.

Also possible without the app: skip the daily-row write for 0 m readings (~3 writes per stationary
report); `observed_seconds` would stop growing while parked, so it needs a product decision.
Admin-map broadcasts are already throttled on the map (2 s).
