<?php

namespace App\Services\StoreApp;

use App\Enums\FulfilmentState;
use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\StoreAccount;
use App\Services\Fulfilment\FulfilmentPresenter;
use App\Support\Settings\PlatformSettings;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI (2026-12-26, phase 6) — the orders an account may see: approved
 * for the Store Application, at a branch of its scope. An order that is
 * still waiting for the administrators' review is not visible at all.
 */
class StoreOrderQuery
{
    /** `status` filter of the list. */
    public const GROUPS = ['active', 'new', 'attention', 'preparing', 'overdue', 'ready', 'issue', 'collected', 'cancelled', 'all'];

    /** Order numbers are typed with Arabic digits on many keyboards. */
    private const ARABIC_DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    public function __construct(protected StoreAppAccess $access) {}

    /** The account's branches, or the requested one; another store's branch is "not found". @return list<int> */
    public function scope(StoreAccount $account, ?int $branchId): array
    {
        $ids = $this->access->branchIds($account);
        if ($branchId === null) {
            return $ids;
        }
        if (! in_array($branchId, $ids, true)) {
            throw new BusinessRuleException(__('fulfilment.errors.branch_not_found'), 404, errorCode: 'branch_not_found');
        }

        return [$branchId];
    }

    public function branch(StoreAccount $account, int $branchId): Branch
    {
        $this->scope($account, $branchId);

        return Branch::query()->with(['store', 'activePause'])->findOrFail($branchId);
    }

    /** @param list<int> $branchIds */
    public function base(array $branchIds): Builder
    {
        return Order::query()->select('orders.*')
            ->join('order_fulfilments', fn (JoinClause $join) => $join->on('order_fulfilments.order_id', '=', 'orders.id'))
            ->where('order_fulfilments.processing_mode', OrderFulfilment::MODE_APP)
            ->whereIn('order_fulfilments.branch_id', $branchIds);
    }

    public static function group(Builder $query, string $group, Carbon $now): Builder
    {
        $state = 'order_fulfilments.state';
        $open = FulfilmentState::open();
        $overdue = fn (Builder $q) => $q->where($state, FulfilmentState::Preparing->value)->where('order_fulfilments.current_ready_at', '<', $now);
        $hasIssue = fn ($q) => $q->selectRaw('1')->from('order_issues')->whereColumn('order_issues.open_order_marker', 'order_fulfilments.order_id');

        return match ($group) {
            'active' => $query->whereIn($state, $open),
            'new' => $query->where($state, FulfilmentState::AwaitingStore->value),
            // What needs somebody in the store now: past the deadline, late, or the driver is waiting.
            'attention' => $query->whereIn($state, $open)->where(fn (Builder $q) => $q
                ->where(fn (Builder $w) => $w->where($state, FulfilmentState::AwaitingStore->value)->where('order_fulfilments.confirmation_deadline_at', '<=', $now))
                ->orWhere($overdue)
                ->orWhere(fn (Builder $w) => $w->whereIn($state, [FulfilmentState::Preparing->value, FulfilmentState::Ready->value])->whereNotNull('order_fulfilments.store_arrived_at'))
                ->orWhereExists($hasIssue)),
            'preparing' => $query->where($state, FulfilmentState::Preparing->value),
            'overdue' => $overdue($query),
            'ready' => $query->where($state, FulfilmentState::Ready->value),
            'issue' => $query->whereExists($hasIssue),
            'collected' => $query->where($state, FulfilmentState::Collected->value),
            'cancelled' => $query->where($state, FulfilmentState::Cancelled->value),
            default => $query,
        };
    }

    /** @param array{status?: ?string, search?: ?string, from?: ?string, to?: ?string} $filters */
    public function paginate(array $branchIds, array $filters, int $perPage): LengthAwarePaginator
    {
        // Without a status: the work in progress, or everything when the employee looks for an order or a day.
        $looking = filled($filters['search'] ?? null) || filled($filters['from'] ?? null) || filled($filters['to'] ?? null);
        $group = $filters['status'] ?? ($looking ? 'all' : 'active');
        $timezone = PlatformSettings::timezone();
        $query = self::group($this->base($branchIds), $group, now())
            ->when($filters['search'] ?? null, fn (Builder $q, string $term) => $q->where('orders.order_number', 'like', '%'.addcslashes(trim(strtr($term, self::ARABIC_DIGITS), " #\t"), '%_\\').'%'))
            ->when($filters['from'] ?? null, fn (Builder $q, string $day) => $q->where('order_fulfilments.approved_at', '>=', Carbon::parse($day, $timezone)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $q, string $day) => $q->where('order_fulfilments.approved_at', '<=', Carbon::parse($day, $timezone)->endOfDay()->utc()));

        // Work lists: the most urgent first; history: the newest first.
        in_array($group, ['collected', 'cancelled', 'all'], true)
            ? $query->orderByDesc('order_fulfilments.id')
            : $query->orderByRaw('COALESCE(order_fulfilments.current_ready_at, order_fulfilments.confirmation_deadline_at)')->orderBy('order_fulfilments.id');

        return $query->with(FulfilmentPresenter::STORE_WITH)->paginate($perPage);
    }

    public function find(StoreAccount $account, int $orderId): Order
    {
        $order = $this->base($this->access->branchIds($account))->with(FulfilmentPresenter::STORE_WITH)->where('orders.id', $orderId)->first();
        if ($order === null) {
            throw new BusinessRuleException(__('fulfilment.errors.order_not_found'), 404, errorCode: 'order_not_found');
        }

        return $order;
    }

    /**
     * Counters for the first screen: two indexed queries, whatever the number
     * of orders on the day.
     *
     * @param  list<int>  $branchIds
     * @return array{open: array<string, int>, today: array<string, int|null>}
     */
    public function counters(array $branchIds): array
    {
        $now = now();
        $open = FulfilmentState::open();
        $f = fn () => OrderFulfilment::query()->toBase()->where('processing_mode', OrderFulfilment::MODE_APP)->whereIn('branch_id', $branchIds);
        $row = $f()->whereIn('state', $open)->selectRaw("
            SUM(CASE WHEN state = 'awaiting_store' THEN 1 ELSE 0 END) AS new_orders,
            SUM(CASE WHEN state = 'awaiting_store' AND confirmation_deadline_at <= ? THEN 1 ELSE 0 END) AS deadline_passed,
            SUM(CASE WHEN state = 'preparing' THEN 1 ELSE 0 END) AS preparing,
            SUM(CASE WHEN state = 'preparing' AND current_ready_at < ? THEN 1 ELSE 0 END) AS overdue,
            SUM(CASE WHEN state = 'ready' THEN 1 ELSE 0 END) AS ready,
            SUM(CASE WHEN state = 'issue' THEN 1 ELSE 0 END) AS rejected,
            SUM(CASE WHEN state IN ('preparing', 'ready') AND store_arrived_at IS NOT NULL THEN 1 ELSE 0 END) AS driver_waiting", [$now, $now])->first();

        $day = $now->copy()->setTimezone(PlatformSettings::timezone())->startOfDay()->utc();
        $today = $f()->where('approved_at', '>=', $day)->selectRaw("
            COUNT(*) AS received,
            SUM(CASE WHEN confirmation_method = 'store_app' THEN 1 ELSE 0 END) AS confirmed_by_store,
            SUM(CASE WHEN confirmed_at IS NOT NULL AND confirmation_method <> 'store_app' THEN 1 ELSE 0 END) AS confirmed_by_admin,
            SUM(CASE WHEN state = 'collected' THEN 1 ELSE 0 END) AS collected,
            SUM(CASE WHEN state = 'cancelled' THEN 1 ELSE 0 END) AS cancelled")->first();

        return [
            'open' => array_map('intval', [
                'new' => $row->new_orders, 'deadline_passed' => $row->deadline_passed, 'preparing' => $row->preparing, 'overdue' => $row->overdue,
                'ready' => $row->ready, 'rejected' => $row->rejected, 'driver_waiting' => $row->driver_waiting,
                'attention' => self::group($this->base($branchIds), 'attention', $now)->count('orders.id'),
            ]),
            'today' => array_map('intval', (array) $today),
        ];
    }
}
