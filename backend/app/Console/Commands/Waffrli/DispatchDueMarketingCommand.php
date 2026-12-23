<?php

namespace App\Console\Commands\Waffrli;

use App\Services\Notifications\MarketingBroadcastService;
use Illuminate\Console\Command;

/**
 * WAFFRLI (2026-12-23) — safety net for scheduled marketing messages: a
 * message whose time has passed but whose delayed job never ran is
 * dispatched again. The broadcast is claimed atomically, so it is never
 * sent twice.
 */
class DispatchDueMarketingCommand extends Command
{
    protected $signature = 'waffrli:marketing-dispatch-due';

    protected $description = 'Dispatch scheduled marketing messages that are due';

    public function handle(MarketingBroadcastService $service): int
    {
        $this->info($service->dispatchDue().' due marketing message(s) dispatched.');

        return self::SUCCESS;
    }
}
