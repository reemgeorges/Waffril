# Driver GPS distance accuracy (2026-12-24, phase 6)

How the server turns the driver app's readings (one about every 12 s) into metres, what was wrong,
and what was measured. **Every figure below is a synthetic simulation with a known true distance.
None comes from a real phone**; see "Not proven yet".

## The defect

Until phase 5 the server kept one baseline and replaced it with **every** reading. A step not longer
than `max(5 m, accuracy)` counted 0 m, and the baseline moved anyway, so the step was lost for good.
On foot a 12 s step is ~15.6 m: above an 8 m accuracy, below a 25 m one. Three more losses had the
same origin: one reading worse than 50 m erased both segments around it, one GPS jump did the same,
and any interruption over 90 s counted nothing.

Reproduced through the real `DriverMovementService` and database, 4,680 m walked straight, 300 steps:

| reported accuracy | no noise | drifting noise |
|---|---|---|
| 8 m | 4,800 m | 4,754 m |
| 15 m | 4,800 m | 3,565 m |
| 16 m | 0 m | 3,229 m |
| 25 m | 0 m | 1,568 m |
| 50 m | 0 m | 566 m |

The opposite error existed too: a **parked** driver with independent noise at 25 m was credited about
6.5 km per hour, because every noisy step longer than the accuracy was added.

## The rule now (`App\Services\Driver\MovementTracker`)

Two references instead of one: the **last usable reading** (for gaps and speed) and the **anchor**,
the last position up to which movement was accepted.

1. A reading worse than 50 m is not measured, but it no longer erases the references.
2. Over 35 m/s from the last reading: ignored once; a second one in a row starts a new baseline.
3. Distance from the anchor ≤ `max(5 m, k × √(a₁² + a₂²))` is noise: 0 m, and **the anchor stays**.
   `k` = 2 when parked, 1.25 when already moving.
4. The first step after a standstill is held until the next reading. Back at the anchor = a spike,
   dropped; otherwise counted. Totals only ever grow.
5. A gap up to 300 s inside one trip is bridged by its straight line (never longer than the road).
   Across a trip change the limit stays 90 s.
6. A new trip, or the start of the return, moves the anchor to the last reading: nothing driven
   before it is added to it. A held step is credited to the trip and part in which it was driven,
   and never to a completed trip. A new work session or another device starts from nothing.

Unchanged: the 12 s interval and the request/response contract, the 45 s limit for old readings,
duplicates and out-of-order handling, pay rates, the locked OSRM return distance, and everything already
recorded. `tracking.distance_m` in the reply may now arrive one reading later (rule 4).

## Method

`tests/Support/GpsSimulation.php` drives the production class and the previous rule on **identical**
readings. 100 seeded runs per cell; 22 drives × 12 accuracies × 3 noise models = 792 cells. The
reported accuracy is a 68% radius. Noise: `white` = independent per reading, `correlated` = drift over
90 s, `mixed` = 20% / 80%. `varying` = a phone wandering between 5 and 65 m. Metres; "error" is absolute.
All cells, with accepted / ignored / refused readings: [`data/driver-gps-accuracy.csv`](data/driver-gps-accuracy.csv).

```bash
WAFFRLI_GPS_REPORT=/tmp/gps WAFFRLI_GPS_SEEDS=100 vendor/bin/phpunit tests/Unit/DriverGpsAccuracyTest.php --filter 'full_report.*white'
```

## Walking 4,680 m, mixed noise

| drive | accuracy | true | before: median (error) | P95 / worst error | now: median (error) | P95 / worst error |
|---|---|---|---|---|---|---|
| walk 4.68 km | 3 m | 4,680 | 4,642 (-1%) | 60 / 70 | **4,642** (-1%) | 60 / 70 |
| walk 4.68 km | 5 m | 4,680 | 4,684 (+0%) | 37 / 47 | **4,680** (+0%) | 37 / 46 |
| walk 4.68 km | 8 m | 4,680 | 4,709 (+1%) | 106 / 138 | **4,675** (-0%) | 83 / 141 |
| walk 4.68 km | 10 m | 4,680 | 4,581 (-2%) | 213 / 288 | **4,625** (-1%) | 142 / 183 |
| walk 4.68 km | 15 m | 4,680 | 3,898 (-17%) | 930 / 989 | **4,529** (-3%) | 251 / 303 |
| walk 4.68 km | 20 m | 4,680 | 3,441 (-26%) | 1,530 / 1,849 | **4,466** (-5%) | 373 / 435 |
| walk 4.68 km | 25 m | 4,680 | 3,170 (-32%) | 1,901 / 1,979 | **4,395** (-6%) | 463 / 617 |
| walk 4.68 km | 30 m | 4,680 | 3,090 (-34%) | 2,097 / 2,325 | **4,339** (-7%) | 538 / 695 |
| walk 4.68 km | 50 m | 4,680 | 835 (-82%) | 4,198 / 4,382 | **4,066** (-13%) | 996 / 1,199 |
| walk 4.68 km | 75 m | 4,680 | 0 (-100%) | 4,680 / 4,680 | **0** (-100%) | 4,680 / 4,680 |
| walk 4.68 km | 100 m | 4,680 | 0 (-100%) | 4,680 / 4,680 | **0** (-100%) | 4,680 / 4,680 |
| walk 4.68 km | varying | 4,680 | 3,035 (-35%) | 2,288 / 2,758 | **4,443** (-5%) | 464 / 673 |

## Other drives, mixed noise

| drive | accuracy | true | before: median (error) | P95 / worst error | now: median (error) | P95 / worst error |
|---|---|---|---|---|---|---|
| slow motorcycle | 8 m | 3,600 | 3,520 (-2%) | 125 / 163 | **3,520** (-2%) | 125 / 163 |
| slow motorcycle | 25 m | 3,600 | 3,425 (-5%) | 431 / 521 | **3,368** (-6%) | 394 / 447 |
| slow motorcycle | varying | 3,600 | 2,602 (-28%) | 1,970 / 2,412 | **3,317** (-8%) | 779 / 1,019 |
| normal motorcycle | 8 m | 8,100 | 7,597 (-6%) | 613 / 680 | **7,597** (-6%) | 613 / 680 |
| normal motorcycle | 25 m | 8,100 | 7,650 (-6%) | 594 / 646 | **7,650** (-6%) | 594 / 646 |
| normal motorcycle | varying | 8,100 | 6,252 (-23%) | 4,397 / 5,729 | **7,281** (-10%) | 1,774 / 2,497 |
| city with lights | 8 m | 7,200 | 6,850 (-5%) | 455 / 477 | **6,830** (-5%) | 468 / 493 |
| city with lights | 25 m | 7,200 | 6,920 (-4%) | 474 / 536 | **6,840** (-5%) | 499 / 626 |
| city with lights | varying | 7,200 | 5,351 (-26%) | 3,620 / 4,620 | **6,609** (-8%) | 1,198 / 1,648 |
| highway | 8 m | 22,500 | 22,063 (-2%) | 644 / 739 | **22,063** (-2%) | 644 / 739 |
| highway | 25 m | 22,500 | 22,056 (-2%) | 604 / 681 | **22,056** (-2%) | 604 / 681 |
| highway | varying | 22,500 | 17,493 (-22%) | 12,804 / 17,152 | **21,757** (-3%) | 2,449 / 4,249 |
| congestion | 8 m | 1,500 | 1,509 (+1%) | 73 / 94 | **1,493** (-0%) | 40 / 51 |
| congestion | 25 m | 1,500 | 1,369 (-9%) | 342 / 447 | **1,462** (-3%) | 163 / 234 |
| congestion | varying | 1,500 | 1,111 (-26%) | 820 / 1,096 | **1,441** (-4%) | 233 / 307 |
| frequent stops | 8 m | 5,600 | 5,451 (-3%) | 230 / 314 | **5,343** (-5%) | 326 / 344 |
| frequent stops | 25 m | 5,600 | 5,690 (+2%) | 380 / 581 | **5,304** (-5%) | 499 / 533 |
| frequent stops | varying | 5,600 | 4,391 (-22%) | 2,432 / 2,958 | **5,167** (-8%) | 799 / 1,016 |
| short delivery 600 m | 8 m | 600 | 588 (-2%) | 45 / 67 | **568** (-5%) | 57 / 92 |
| short delivery 600 m | 25 m | 600 | 634 (+6%) | 145 / 196 | **566** (-6%) | 103 / 116 |
| short delivery 600 m | varying | 600 | 581 (-3%) | 468 / 600 | **566** (-6%) | 169 / 466 |
| long delivery 20 km | 8 m | 20,000 | 19,334 (-3%) | 794 / 865 | **19,327** (-3%) | 802 / 865 |
| long delivery 20 km | 25 m | 20,000 | 19,408 (-3%) | 792 / 936 | **19,394** (-3%) | 812 / 931 |
| long delivery 20 km | varying | 20,000 | 14,949 (-25%) | 7,785 / 9,783 | **18,795** (-6%) | 2,121 / 3,277 |
| narrow streets | 8 m | 5,400 | 4,587 (-15%) | 920 / 1,040 | **4,587** (-15%) | 920 / 1,040 |
| narrow streets | 25 m | 5,400 | 4,750 (-12%) | 977 / 1,078 | **4,463** (-17%) | 1,420 / 1,657 |
| narrow streets | varying | 5,400 | 3,548 (-34%) | 3,230 / 4,033 | **3,907** (-28%) | 2,709 / 3,626 |
| GPS loss 3 x 60 s | 8 m | 8,100 | 7,084 (-13%) | 1,259 / 1,358 | **7,084** (-13%) | 1,259 / 1,358 |
| GPS loss 3 x 60 s | 25 m | 8,100 | 7,116 (-12%) | 1,251 / 1,322 | **7,115** (-12%) | 1,251 / 1,322 |
| GPS loss 3 x 60 s | varying | 8,100 | 5,551 (-31%) | 4,853 / 6,299 | **6,744** (-17%) | 2,389 / 2,937 |
| tunnel 150 s | 8 m | 8,100 | 6,224 (-23%) | 2,004 / 2,127 | **6,864** (-15%) | 1,649 / 1,881 |
| tunnel 150 s | 25 m | 8,100 | 6,280 (-22%) | 1,965 / 2,077 | **7,002** (-14%) | 1,699 / 1,896 |
| tunnel 150 s | varying | 8,100 | 4,993 (-38%) | 5,030 / 6,421 | **6,436** (-21%) | 2,790 / 3,665 |
| network out 4 min | 8 m | 8,100 | 5,843 (-28%) | 2,364 / 2,417 | **6,510** (-20%) | 2,021 / 2,241 |
| network out 4 min | 25 m | 8,100 | 5,865 (-28%) | 2,403 / 2,540 | **6,507** (-20%) | 2,061 / 2,148 |
| network out 4 min | varying | 8,100 | 4,700 (-42%) | 5,019 / 5,452 | **6,240** (-23%) | 2,876 / 3,455 |
| uploads 30 s late | 8 m | 8,100 | 7,597 (-6%) | 624 / 644 | **7,597** (-6%) | 624 / 644 |
| uploads 30 s late | 25 m | 8,100 | 7,645 (-6%) | 631 / 689 | **7,645** (-6%) | 631 / 700 |
| uploads 30 s late | varying | 8,100 | 6,269 (-23%) | 4,065 / 5,417 | **7,306** (-10%) | 1,568 / 2,173 |
| out of order 10% | 8 m | 8,100 | 7,504 (-7%) | 723 / 799 | **7,504** (-7%) | 723 / 799 |
| out of order 10% | 25 m | 8,100 | 7,564 (-7%) | 702 / 901 | **7,562** (-7%) | 702 / 901 |
| out of order 10% | varying | 8,100 | 6,209 (-23%) | 3,882 / 5,502 | **7,204** (-11%) | 2,053 / 2,792 |
| duplicates 10% | 8 m | 8,100 | 7,596 (-6%) | 588 / 681 | **7,596** (-6%) | 588 / 681 |
| duplicates 10% | 25 m | 8,100 | 7,668 (-5%) | 559 / 704 | **7,663** (-5%) | 559 / 704 |
| duplicates 10% | varying | 8,100 | 6,163 (-24%) | 4,060 / 5,523 | **7,383** (-9%) | 2,061 / 2,468 |
| repeated locations | 8 m | 8,100 | 7,354 (-9%) | 1,024 / 1,740 | **7,320** (-10%) | 1,023 / 1,254 |
| repeated locations | 25 m | 8,100 | 7,388 (-9%) | 1,174 / 1,478 | **7,374** (-9%) | 1,067 / 1,238 |
| repeated locations | varying | 8,100 | 5,905 (-27%) | 4,390 / 6,803 | **6,998** (-14%) | 1,888 / 2,957 |
| jumps 2%, driving | 8 m | 8,100 | 7,845 (-3%) | 535 / 900 | **7,845** (-3%) | 535 / 900 |
| jumps 2%, driving | 25 m | 8,100 | 7,784 (-4%) | 551 / 767 | **7,777** (-4%) | 551 / 767 |
| jumps 2%, driving | varying | 8,100 | 6,293 (-22%) | 4,473 / 5,751 | **7,468** (-8%) | 1,851 / 2,777 |

The −5% to −15% that remains even at 8 m is geometry: straight lines between readings 12 s apart
cut the corners. Both rules have it.

## Parked

| parked | accuracy | noise | before: median / P95 / worst | now: median / P95 / worst |
|---|---|---|---|---|
| parked 15 min | 8 m | mixed | 92 / 143 / 191 | **0** / 0 / 44 |
| parked 15 min | 25 m | mixed | 284 / 470 / 536 | **0** / 73 / 168 |
| parked 15 min | 25 m | white | 1,679 / 2,028 / 2,212 | **0** / 100 / 171 |
| parked 15 min | 25 m | correlated | 0 / 86 / 123 | **0** / 73 / 171 |
| parked 15 min | 50 m | mixed | 151 / 299 / 449 | **0** / 0 / 272 |
| parked 1 h | 8 m | mixed | 377 / 479 / 515 | **0** / 75 / 103 |
| parked 1 h | 25 m | mixed | 1,241 / 1,534 / 1,799 | **0** / 232 / 320 |
| parked 1 h | 25 m | white | 6,486 / 7,260 / 7,513 | **0** / 151 / 230 |
| parked 1 h | 25 m | correlated | 59 / 150 / 206 | **0** / 159 / 319 |
| parked 1 h | 50 m | mixed | 569 / 952 / 1,045 | **0** / 155 / 328 |
| parked 4 h | 8 m | mixed | 1,539 / 1,766 / 1,994 | **0** / 113 / 221 |
| parked 4 h | 8 m | white | 8,309 / 8,680 / 8,901 | **0** / 64 / 114 |
| parked 4 h | 8 m | correlated | 92 / 134 / 202 | **0** / 173 / 215 |
| parked 4 h | 25 m | mixed | 4,817 / 5,444 / 5,941 | **0** / 522 / 683 |
| parked 4 h | 25 m | white | 26,063 / 27,167 / 28,097 | **0** / 211 / 532 |
| parked 4 h | 25 m | correlated | 277 / 446 / 484 | **0** / 483 / 1,014 |
| parked 4 h | 50 m | mixed | 2,365 / 3,112 / 3,380 | **0** / 436 / 1,209 |
| parked 4 h | 50 m | white | 12,153 / 14,248 / 15,306 | **0** / 283 / 754 |
| parked 4 h | 50 m | correlated | 144 / 315 / 381 | **0** / 849 / 1,202 |
| jumps 2%, parked 1 h | 8 m | mixed | 2,512 / 4,146 / 5,010 | **0** / 689 / 1,204 |
| jumps 2%, parked 1 h | 25 m | mixed | 3,082 / 4,902 / 5,862 | **0** / 667 / 837 |
| jumps 2%, parked 1 h | 25 m | white | 8,117 / 9,940 / 10,577 | **0** / 659 / 1,276 |
| jumps 2%, parked 1 h | 25 m | correlated | 2,262 / 4,239 / 4,710 | **0** / 586 / 869 |
| jumps 2%, parked 1 h | 50 m | mixed | 1,039 / 1,903 / 2,100 | **0** / 467 / 821 |

## Known costs of the change

* **Narrow streets at 20–30 m accuracy** record less than before (25 m, mixed: 4,463 against 4,750 of 5,400 m).
* **Drift that is only slow (`correlated`)** gives a parked driver a slightly worse P95 than before.
* **Short trips** lose up to one unconfirmed step: about 5–8% of a 600 m delivery at 25 m.
* Candidates rejected: the same rule with one factor of 2 (narrow streets −30%), a factor of 1 when
  moving (stop-and-go +20% with independent noise), subtracting a wrong step afterwards (would lower
  recorded totals), a Kalman filter (no better on walking or parking, more state), and accepting
  readings up to 75 m (better for `varying`, but more false metres when parked).

## Effect on pay

Pay formula and rates are unchanged; only `delivery_m` (GPS) differs. Per 1,000 currency units per km,
the walk above at 25 m accuracy pays for 4.39 km instead of 3.17 km (true: 4.68), and an hour parked during an
open trip adds 0.00 km instead of 1.24 km. **Drivers with long waits will therefore see lower distances than
before, and slow or poor-GPS drives higher ones.** Completed trips and settlements are not recalculated.

## Not proven yet

Real phones differ in how they filter, batch and report accuracy. Before relying on these figures, drive
a known route (odometer or map) with at least two phone models: on foot, by motorcycle in the old city,
on a highway, and parked for an hour during an open trip; compare with the trip's `actual_distance_m`.
