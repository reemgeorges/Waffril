<?php

namespace App\Console\Commands\Waffrli;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Models\OrderFulfilment;
use App\Models\OrderIssue;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-26, phase 6) — finds operational states that contradict
 * each other. READ-ONLY: it never changes an order, a preparation record,
 * an account or money; every finding is for a person to decide.
 *
 *   php artisan waffrli:fulfilment-reconcile
 *
 * Exit code 0 = consistent, 1 = something was found (usable by monitoring).
 */
class FulfilmentReconcileCommand extends Command
{
    protected $signature = 'waffrli:fulfilment-reconcile {--limit=20 : Order numbers listed per check}';

    protected $description = 'Report order preparation states that are inconsistent (read-only; changes nothing)';

    public function handle(): int
    {
        $limit = max(1, min(200, (int) $this->option('limit')));
        $found = 0;
        foreach ($this->checks() as $title => $query) {
            $count = (clone $query)->count();
            $found += $count;
            $this->line(($count > 0 ? '✗ ' : '✓ ').$title.': '.$count);
            if ($count > 0) {
                foreach ($query->orderBy('id')->limit($limit)->get() as $row) {
                    $this->line('    - '.$row->what);
                }
            }
        }

        // Not a fault: approved before this workflow existed; they finish the way they started.
        $legacy = DB::table('orders')->whereIn('status', [OrderStatus::Accepted->value, OrderStatus::Assigned->value])
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('order_fulfilments')->whereColumn('order_fulfilments.order_id', 'orders.id'))->count();
        $this->line('• Active orders without a preparation record (approved before it existed): '.$legacy);

        $found > 0
            ? $this->warn("{$found} finding(s). Nothing was changed.")
            : $this->info('Preparation states are consistent. Nothing was changed.');

        return $found > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<string, Builder> each selects `id` and `what` (order number and state; no personal data) */
    private function checks(): array
    {
        $order = fn () => DB::query()->fromSub(
            DB::table('order_fulfilments as f')->join('orders as o', 'o.id', '=', 'f.order_id')
                ->select(['f.*', 'o.status as order_status'])->selectRaw($this->concat(['o.order_number', "' ('", 'o.status', "' / '", 'f.state', "')'"]).' AS what'), 'x');
        $mismatch = function (Builder $q): void {
            foreach ([
                [[FulfilmentState::AwaitingStore, FulfilmentState::Issue], [OrderStatus::Pending]],
                [[FulfilmentState::Preparing, FulfilmentState::Ready], [OrderStatus::Accepted, OrderStatus::Assigned]],
                // A collected order may still be cancelled later: its preparation record stays "collected".
                [[FulfilmentState::Collected], [OrderStatus::PickedUp, OrderStatus::DriverArrived, OrderStatus::Delivered, OrderStatus::Cancelled]],
                [[FulfilmentState::Cancelled], [OrderStatus::Cancelled]],
            ] as [$states, $statuses]) {
                $q->orWhere(fn (Builder $w) => $w->whereIn('state', array_column($states, 'value'))->whereNotIn('order_status', array_column($statuses, 'value')));
            }
        };
        $open = FulfilmentState::open();
        $confirmed = [FulfilmentState::Preparing->value, FulfilmentState::Ready->value];

        return [
            'Preparation state does not match the order status' => $order()->where($mismatch),
            'Confirmed order without a confirmation or expected ready time' => $order()->whereIn('state', $confirmed)->where(fn (Builder $q) => $q->whereNull('confirmed_at')->orWhereNull('current_ready_at')),
            'Ready order without a ready time' => $order()->where('state', FulfilmentState::Ready->value)->whereNull('ready_at'),
            'Recorded times in an impossible order' => $order()->where(fn (Builder $q) => $q->whereColumn('confirmed_at', '<', 'approved_at')->orWhereColumn('ready_at', '<', 'confirmed_at')->orWhereColumn('collected_at', '<', 'ready_at')),
            'Deadline check overdue by more than 5 minutes (is the scheduler running?)' => $order()->whereIn('state', $open)->where('next_due_at', '<', now()->subMinutes(5)),
            'Waiting for the store without a deadline' => $order()->where('state', FulfilmentState::AwaitingStore->value)->whereNull('taken_over_at')->whereNull('confirmation_deadline_at'),
            'Store request not delivered to the notification queue for 2 minutes' => $order()->where('state', FulfilmentState::AwaitingStore->value)->where('processing_mode', OrderFulfilment::MODE_APP)
                ->whereNull('taken_over_at')->whereNull('request_notified_at')->where('requested_at', '<', now()->subMinutes(2)),
            'Rejected order without an open store report' => $order()->where('state', FulfilmentState::Issue->value)
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('order_issues')->whereColumn('order_issues.order_id', 'x.order_id')->whereNull('resolved_at')->where('kind', OrderIssue::KIND_REJECTION)),
            'Open alert on a finished order' => DB::query()->fromSub(DB::table('operational_alerts as a')->join('orders as o', 'o.id', '=', 'a.order_id')->join('order_fulfilments as f', 'f.order_id', '=', 'o.id')
                ->whereNull('a.resolved_at')->whereNotIn('f.state', $open)->select('a.id')->selectRaw($this->concat(['o.order_number', "': '", 'a.type']).' AS what'), 'x'),
            'Branch access outside the account\'s store' => DB::query()->fromSub(DB::table('store_account_branches as s')->join('store_accounts as a', 'a.id', '=', 's.store_account_id')->join('branches as b', 'b.id', '=', 's.branch_id')
                ->whereColumn('a.store_id', '!=', 'b.store_id')->select('s.id')->selectRaw($this->concat(["'account #'", 'a.id', "', branch #'", 'b.id']).' AS what'), 'x'),
            'Store pause in force on a branch that accepts orders' => DB::query()->fromSub(DB::table('branch_pauses as p')->join('branches as b', 'b.id', '=', 'p.branch_id')
                ->whereNotNull('p.open_branch_marker')->where('b.is_accepting_orders', true)->select('p.id')->selectRaw($this->concat(["'branch #'", 'b.id']).' AS what'), 'x'),
        ];
    }

    /** @param list<string> $parts */
    private function concat(array $parts): string
    {
        return DB::connection()->getDriverName() === 'mysql' ? 'CONCAT('.implode(', ', $parts).')' : implode(' || ', $parts);
    }
}
