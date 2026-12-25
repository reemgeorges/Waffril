<?php

namespace App\Console\Commands\Waffrli;

use App\Services\Auth\StaleSessionCleaner;
use App\Support\Auth\SessionPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * WAFFRLI (stale sessions) — see StaleSessionCleaner. Off by default
 * (waffrli.sessions.cleanup_enabled); --dry-run always works and never
 * writes. Output and logs hold counts only.
 */
class CleanupStaleSessionsCommand extends Command
{
    protected $signature = 'waffrli:cleanup-stale-sessions
        {--dry-run : Show what would end; writes nothing}
        {--limit= : Sessions to end per kind of account in this run (default: configured batch)}';

    protected $description = 'End app sessions unused for the configured time and their push tokens (off until enabled)';

    public function handle(StaleSessionCleaner $cleaner): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! SessionPolicy::cleanupEnabled()) {
            $this->info('The cleanup is off (WAFFRLI_SESSION_CLEANUP_ENABLED). Nothing changed; use --dry-run to preview.');

            return self::SUCCESS;
        }
        $limit = max(1, (int) ($this->option('limit') ?: config('waffrli.sessions.batch', 1000)));

        $results = [];
        foreach (array_keys(SessionPolicy::ACCOUNTS) as $account) {
            $results[$account] = $cleaner->run($account, $dryRun, $limit);
        }
        if (! $dryRun) {
            // Production keeps warnings only: a run that ended something must leave a trace there.
            Log::log(array_sum(array_map('array_sum', $results)) > 0 ? 'warning' : 'info', 'stale_sessions.finished', $results);
        }
        $this->info($dryRun ? 'Preview, nothing changed:' : 'Done:');
        $this->table(['Account', 'Unused since', 'Sessions ended', 'Their push tokens off', 'Push tokens without a session off', 'Old push tokens deleted'],
            collect($results)->map(fn ($counts, $account) => [$account, SessionPolicy::sessionCutoff($account)->toDateString(), ...array_values($counts)])->values()->all());

        return self::SUCCESS;
    }
}
