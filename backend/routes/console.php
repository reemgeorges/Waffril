<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// WAFFRLI (2026-10-31): operational schedule (requires `php artisan schedule:work`
// or a cron running `schedule:run`). Neither task cancels orders or moves money.
Schedule::command('waffrli:flag-urgent-orders')->everyMinute()->withoutOverlapping();
Schedule::command('waffrli:sync-plus-cycles')->everyFiveMinutes()->withoutOverlapping();

// WAFFRLI dispatch B3 (2026-11-10): delivery-offer safety net (lost expiry
// jobs, stalled dispatches, no-driver recovery). A no-op while delivery
// offers are disabled. Sub-minute: `schedule:work` runs it every 15 s.
Schedule::command('waffrli:dispatch-sweep')->everyFifteenSeconds()->withoutOverlapping();

// WAFFRLI (2026-12-26, phase 6): store confirmation deadlines, preparation and pickup alerts, and
// store pauses that ended. Reads only due rows (indexed), never confirms, assigns or cancels.
Schedule::command('waffrli:fulfilment-sweep')->everyFifteenSeconds()->withoutOverlapping(5);

// WAFFRLI (2026-12-20): driver trips left open with no order (older driver apps never end
// a trip) are closed after office.trip_auto_close_minutes. driver_trips only.
Schedule::command('waffrli:trips-close-idle')->everyFiveMinutes()->withoutOverlapping();

// WAFFRLI (2026-12-23): scheduled marketing messages whose delayed job was lost.
Schedule::command('waffrli:marketing-dispatch-due')->everyMinute()->withoutOverlapping();

// WAFFRLI (2026-11-04): housekeeping that existed but was never scheduled.
// Deletes only OTP rows expired for more than a day and Sanctum tokens past
// their own expires_at (off-peak, 03:15 / 03:25 Asia/Damascus).
Schedule::command('otp:cleanup-expired')->dailyAt('00:15')->withoutOverlapping();
Schedule::command('tokens:cleanup-expired')->dailyAt('00:25')->withoutOverlapping();

// WAFFRLI (2026-11-16): error-monitor retention (error_events only).
Schedule::command('waffrli:prune-errors')->dailyAt('00:35')->withoutOverlapping();

// WAFFRLI (2026-12-24, phase 6): personal data of closed accounts after their recovery window.
// The command itself does nothing until WAFFRLI_PERSONAL_DATA_CLEANUP_ENABLED is true.
Schedule::command('waffrli:anonymize-closed-accounts')->dailyAt('00:45')->withoutOverlapping(60);

// WAFFRLI (stale sessions): app sessions unused for months and their push tokens.
// The command itself does nothing until WAFFRLI_SESSION_CLEANUP_ENABLED is true.
Schedule::command('waffrli:cleanup-stale-sessions')->dailyAt('00:55')->withoutOverlapping(60);
