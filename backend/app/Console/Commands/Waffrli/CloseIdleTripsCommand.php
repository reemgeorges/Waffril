<?php

namespace App\Console\Commands\Waffrli;

use App\Services\Driver\DriverTripService;
use Illuminate\Console\Command;

/**
 * WAFFRLI (2026-12-20) — closes driver trips left open with no order for
 * longer than office.trip_auto_close_minutes (completion `auto_closed`; the
 * return is not counted). Touches driver_trips only; never orders or money
 * already settled.
 */
class CloseIdleTripsCommand extends Command
{
    protected $signature = 'waffrli:trips-close-idle';

    protected $description = 'Close driver trips idle with no open order past the auto-close time';

    public function handle(DriverTripService $trips): int
    {
        $this->info($trips->closeIdleTrips().' idle trip(s) closed.');

        return self::SUCCESS;
    }
}
