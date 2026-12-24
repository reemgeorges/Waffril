<?php

namespace App\Services\StoreApp;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\BranchPause;
use App\Models\StoreAccount;
use App\Services\Audit\AdminAudit;
use App\Services\Realtime\Realtime;
use App\Support\StoreApp\StorePermissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-26, phase 6) — the store pauses and resumes NEW immediate
 * orders of a branch. It switches the existing `is_accepting_orders` flag,
 * which the customer catalog and checkout already respect; orders in
 * progress are untouched.
 *
 * Who closed the branch is always clear: a store pause has an open
 * `branch_pauses` row, an administrator's closure has none. The store can
 * end only its own pause. When an administrator changes the flag, any open
 * store pause ends and the administrator's decision stands (Branch model).
 */
class BranchPauseService
{
    public const MAX_MINUTES = 7 * 24 * 60;

    /** @param array{reason: string, note?: ?string, minutes?: ?int} $data */
    public function pause(StoreAccount $account, Branch $branch, array $data): BranchPause
    {
        $this->authorize($account);

        return DB::transaction(function () use ($account, $branch, $data) {
            $branch = Branch::query()->lockForUpdate()->findOrFail($branch->id);
            if (! $branch->is_accepting_orders) {
                $own = $this->open($branch);
                throw new BusinessRuleException(__('fulfilment.errors.'.($own ? 'already_paused' : 'pause_by_admin')), 409, errorCode: $own ? 'already_paused' : 'closed_by_admin');
            }
            $now = now();
            $pause = BranchPause::query()->create([
                'branch_id' => $branch->id, 'open_branch_marker' => $branch->id, 'store_account_id' => $account->id,
                'reason' => $data['reason'], 'note' => filled($data['note'] ?? null) ? mb_substr(trim($data['note']), 0, 255) : null,
                'started_at' => $now, 'ends_at' => ($data['minutes'] ?? null) !== null ? $now->copy()->addMinutes((int) $data['minutes']) : null,
            ]);
            $this->switch($branch, false);
            AdminAudit::log('branch.paused_by_store', $branch, array_filter(['username' => $account->username, 'reason' => $pause->reason, 'minutes' => $data['minutes'] ?? null]));
            $this->announce($branch);

            return $pause;
        });
    }

    /** Idempotent: a branch that already accepts orders stays as it is. */
    public function resume(StoreAccount $account, Branch $branch): void
    {
        $this->authorize($account);
        DB::transaction(function () use ($account, $branch) {
            $branch = Branch::query()->lockForUpdate()->findOrFail($branch->id);
            if ($branch->is_accepting_orders) {
                return;
            }
            $pause = $this->open($branch);
            if ($pause === null) {
                throw new BusinessRuleException(__('fulfilment.errors.pause_by_admin'), 409, errorCode: 'closed_by_admin');
            }
            $this->end($pause, 'store', (int) $account->id);
            $this->switch($branch, true);
            AdminAudit::log('branch.resumed_by_store', $branch, ['username' => $account->username]);
            $this->announce($branch);
        });
    }

    /** Pauses whose time is over (scheduler). @return int branches reopened */
    public function resumeDue(int $limit = 100): int
    {
        $count = 0;
        $due = BranchPause::query()->whereNotNull('open_branch_marker')->whereNotNull('ends_at')->where('ends_at', '<=', now())->orderBy('ends_at')->limit($limit)->pluck('branch_id');
        foreach ($due as $branchId) {
            $count += DB::transaction(function () use ($branchId) {
                $branch = Branch::withTrashed()->lockForUpdate()->find($branchId);
                $pause = $branch !== null ? $this->open($branch) : null;
                if ($pause === null || $pause->ends_at === null || $pause->ends_at->isFuture()) {
                    return 0; // ended or extended by another worker meanwhile
                }
                $this->end($pause, 'system', null);
                if (! $branch->is_accepting_orders) {
                    $this->switch($branch, true);
                    AdminAudit::log('branch.resumed_automatically', $branch, []);
                    $this->announce($branch);
                }

                return 1;
            });
        }

        return $count;
    }

    /** An administrator changed the flag, or made the closure their own: the store's pause ends. */
    public function endByAdmin(int $branchId, ?int $adminId): void
    {
        $pause = BranchPause::query()->where('open_branch_marker', $branchId)->first();
        if ($pause !== null) {
            $this->end($pause, 'admin', $adminId);
        }
    }

    public function announce(Branch $branch): void
    {
        foreach (app(StoreAppAccess::class)->accountsFor((int) $branch->store_id, (int) $branch->id)->get() as $account) {
            Realtime::storeAccount($account, 'branches_changed');
        }
    }

    public function open(Branch $branch): ?BranchPause
    {
        return BranchPause::query()->where('open_branch_marker', $branch->id)->first();
    }

    /**
     * Closed only by the store's own pause, and that pause began after $moment:
     * an order placed earlier is an existing order and can still be approved.
     * An administrator's closure has no pause, so it keeps blocking approvals.
     */
    public function startedAfter(Branch $branch, ?Carbon $moment): bool
    {
        $pause = $moment !== null ? $this->open($branch) : null;

        return $pause !== null && $pause->started_at->gte($moment);
    }

    private function end(BranchPause $pause, string $byType, ?int $byId): void
    {
        $pause->forceFill(['open_branch_marker' => null, 'ended_at' => Carbon::now(), 'ended_by_type' => $byType, 'ended_by_id' => $byId])->save();
    }

    /** Without the model event: it would read this change as an administrator's. */
    private function switch(Branch $branch, bool $accepting): void
    {
        $branch->forceFill(['is_accepting_orders' => $accepting])->saveQuietly();
    }

    private function authorize(StoreAccount $account): void
    {
        if (! $account->mayDo(StorePermissions::BRANCH_PAUSE)) {
            throw new BusinessRuleException(__('fulfilment.errors.store_forbidden'), 403, errorCode: 'permission_denied');
        }
    }
}
