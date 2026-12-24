<?php

namespace App\Console\Commands\Waffrli;

use App\Models\User;
use App\Services\Customer\CustomerAccountService;
use App\Services\Customer\CustomerDataEraser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WAFFRLI (2026-12-24, phase 6) — removes the personal data of closed
 * accounts once their recovery window is over. Off by default
 * (waffrli.customer.personal_data_cleanup.enabled); --dry-run always works
 * and never writes. One transaction per account: a failure or an
 * interruption affects at most the account in progress, which stays closed
 * and complete and is taken again by the next run. Output and logs hold
 * internal ids and counts only.
 */
class AnonymizeClosedAccountsCommand extends Command
{
    protected $signature = 'waffrli:anonymize-closed-accounts
        {--dry-run : Show what would be removed; writes nothing}
        {--limit= : Accounts to anonymize in this run (default: configured batch)}
        {--repair : Also remove leftovers of accounts that are already anonymized}';

    protected $description = 'Remove the personal data of closed accounts after the recovery window (off until enabled)';

    public function handle(CustomerAccountService $accounts, CustomerDataEraser $eraser): int
    {
        $config = (array) config('waffrli.customer.personal_data_cleanup');
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! ($config['enabled'] ?? false)) {
            $this->info('Automatic cleanup is off (WAFFRLI_PERSONAL_DATA_CLEANUP_ENABLED). Nothing changed; use --dry-run to preview.');

            return self::SUCCESS;
        }
        $delay = max(0, (int) ($config['delay_days'] ?? 0));
        $limit = max(1, (int) ($this->option('limit') ?: ($config['batch'] ?? 50)));

        [$done, $failed, $blocked, $totals] = [0, 0, [], []];
        $add = function (array $counts) use (&$totals) {
            foreach ($counts as $name => $count) {
                $totals[$name] = ($totals[$name] ?? 0) + $count;
            }
        };

        // Blocked accounts (e.g. a wallet balance) do not use up the batch.
        foreach (CustomerAccountService::expiredAccounts($delay)->orderBy('id')->pluck('id') as $id) {
            if ($done + $failed >= $limit) {
                break;
            }
            try {
                if ($dryRun) {
                    $user = User::withTrashed()->findOrFail($id);
                    $result = ['blockers' => $accounts->anonymizationBlockerCodes($user)];
                    $result['erased'] = $result['blockers'] === [] ? $eraser->preview($user) : [];
                } else {
                    $result = $accounts->anonymizeExpired((int) $id, $delay);
                }
            } catch (Throwable $e) {
                $failed++;
                // Never the message: a database error can quote column values.
                Log::error('personal_data_cleanup.account_failed', ['user_id' => $id, 'exception' => $e::class]);
                $this->error("Account {$id}: failed (".class_basename($e).'), left unchanged for the next run.');

                continue;
            }
            foreach ($result['blockers'] as $code) {
                $blocked[$code] = ($blocked[$code] ?? 0) + 1;
            }
            if ($result['blockers'] === []) {
                $done++;
                $add($result['erased']);
            }
            $this->line("Account {$id}: ".($result['blockers'] === [] ? ($dryRun ? 'would be anonymized' : 'anonymized') : 'kept ('.implode(', ', $result['blockers']).')'), null, 'v');
        }

        $repaired = $this->option('repair') ? $this->repair($eraser, $dryRun, $limit, $add) : 0;

        $summary = [
            'dry_run' => $dryRun, 'anonymized' => $done, 'repaired' => $repaired, 'failed' => $failed, 'blocked' => $blocked, 'records' => $totals,
            'in_recovery_window' => User::onlyTrashed()->whereNull('anonymized_at')->where('recovery_until', '>', now()->subDays($delay))->count(),
            'closed_without_deadline' => User::onlyTrashed()->whereNull('anonymized_at')->whereNull('recovery_until')->count(),
        ];
        if (! $dryRun) {
            // Production keeps warnings only: a run that removed something (or failed) must leave a trace there.
            Log::log($done + $failed + $repaired > 0 ? 'warning' : 'info', 'personal_data_cleanup.finished', $summary);
        }
        $this->info(($dryRun ? 'Would anonymize' : 'Anonymized')." {$done} account(s)".($this->option('repair') ? ", leftovers of {$repaired} older account(s)" : '').", {$failed} failed.");
        $this->table(['Item', 'Count'], collect(['Still recoverable or waiting' => $summary['in_recovery_window'], 'Closed without a recovery date (never automatic)' => $summary['closed_without_deadline']])
            ->merge(collect($blocked)->mapWithKeys(fn ($count, $code) => ["Kept: {$code}" => $count]))
            ->merge(collect($totals)->mapWithKeys(fn ($count, $name) => [($dryRun ? 'Would remove: ' : 'Removed: ').$name => $count]))
            ->map(fn ($count, $item) => [$item, $count])->values()->all());

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Accounts anonymized before phase 6 kept a few items (avatar file, notifications, item notes, trip points). */
    protected function repair(CustomerDataEraser $eraser, bool $dryRun, int $limit, \Closure $add): int
    {
        $repaired = 0;
        foreach (User::onlyTrashed()->whereNotNull('anonymized_at')->orderBy('id')->pluck('id') as $id) {
            if ($repaired >= $limit) {
                break;
            }
            $counts = $eraser->preview(User::withTrashed()->findOrFail($id));
            if ($counts === []) {
                continue;
            }
            $add($dryRun ? $counts : DB::transaction(fn () => $eraser->erase(User::withTrashed()->lockForUpdate()->findOrFail($id))));
            $repaired++;
        }

        return $repaired;
    }
}
