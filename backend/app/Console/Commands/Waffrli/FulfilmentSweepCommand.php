<?php

namespace App\Console\Commands\Waffrli;

use App\Services\Fulfilment\FulfilmentMonitor;
use App\Services\StoreApp\BranchPauseService;
use Illuminate\Console\Command;

/**
 * WAFFRLI (2026-12-26, phase 6) — scheduled every 15 seconds: reminders,
 * expired confirmation deadlines, late preparation, missing or waiting
 * drivers, uncollected orders (FulfilmentMonitor), and store pauses whose
 * time is over. Everything is read from persisted timestamps, so a run after
 * an outage catches up, and running it twice changes nothing.
 */
class FulfilmentSweepCommand extends Command
{
    protected $signature = 'waffrli:fulfilment-sweep {--limit=200 : Orders handled in one batch} {--batches=5 : Batches in one run}';

    protected $description = 'Process store confirmation deadlines, preparation and pickup alerts, and end expired store pauses';

    public function handle(FulfilmentMonitor $monitor, BranchPauseService $pauses): int
    {
        $limit = min(1000, max(1, (int) $this->option('limit')));
        $total = ['processed' => 0, 'failed' => 0];
        for ($i = 0; $i < max(1, (int) $this->option('batches')); $i++) {
            $run = $monitor->sweep($limit);
            $total['processed'] += $run['processed'];
            $total['failed'] += $run['failed'];
            if ($limit > $run['processed'] + $run['failed']) {
                break;
            }
        }
        $resumed = $pauses->resumeDue();
        $this->info(sprintf('Processed %d order(s), %d failed, %d branch pause(s) ended.', $total['processed'], $total['failed'], $resumed));

        return $total['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
