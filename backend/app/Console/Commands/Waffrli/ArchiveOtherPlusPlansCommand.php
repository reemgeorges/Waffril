<?php

namespace App\Console\Commands\Waffrli;

use App\Models\PlusPlan;
use App\Models\PlusRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Explicit operator action, never invoked by automatic deployments. */
class ArchiveOtherPlusPlansCommand extends Command
{
    protected $signature = 'waffrli:plus-single-plan {--apply : Archive all other plans; without this option only preview}';

    protected $description = 'Keep WAFFRLI PLUS as the only offered plan while preserving historical subscriptions';

    public function handle(): int
    {
        return DB::transaction(function (): int {
            $plans = PlusPlan::query()->orderBy('id')->lockForUpdate()->get();
            $keep = $plans->firstWhere('code', PlusPlan::DEFAULT_CODE);
            if (! $keep) {
                $this->error('Default WAFFRLI PLUS plan is missing or archived. No changes made.');

                return self::FAILURE;
            }

            $others = $plans->where('id', '!=', $keep->id);
            $pending = PlusRequest::query()->where('status', PlusRequest::STATUS_PENDING)
                ->whereIn('requested_plan_id', $others->pluck('id'))->count();

            $this->info('KEEP: '.$keep->code.' (ID '.$keep->id.', '.($keep->is_active ? 'active' : 'inactive').')');
            $this->table(['ID', 'Code', 'Active'], $others->map(fn (PlusPlan $plan) => [$plan->id, $plan->code, $plan->is_active ? 'yes' : 'no'])->values()->all());
            $this->info('Other plans: '.$others->count().'; pending requests referencing them: '.$pending);

            if (! $this->option('apply')) {
                $this->info('Preview only. No changes made.');

                return self::SUCCESS;
            }
            if (! $keep->is_active || $pending > 0) {
                $this->error('Activate the default plan and resolve pending requests for old plans first. No changes made.');

                return self::FAILURE;
            }

            // Soft-delete only: old cycle, request and membership FKs remain valid.
            // Renewal/cycle snapshots and default-plan prices/benefits are not rewritten.
            $count = PlusPlan::query()->whereIn('id', $others->pluck('id'))->update([
                'is_active' => false,
                'deleted_at' => now(),
            ]);
            $this->info('Archived '.$count.' plans; WAFFRLI PLUS retained.');

            return self::SUCCESS;
        });
    }
}
