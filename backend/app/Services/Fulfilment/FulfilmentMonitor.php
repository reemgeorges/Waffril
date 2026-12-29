<?php

namespace App\Services\Fulfilment;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Jobs\Fulfilment\RefreshDispatchEstimate;
use App\Models\OperationalAlert;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\OrderIssue;
use App\Models\OrderPickup;
use App\Notifications\CustomerOrderUpdate;
use App\Services\Notifications\AdminAlerts;
use App\Services\Realtime\Notify;
use App\Services\Realtime\Realtime;
use App\Services\StoreApp\StoreAppAccess;
use App\Support\Fulfilment\Actor;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WAFFRLI (2026-12-26, phase 6) — deadlines and operational alerts.
 *
 * One rule set, evaluate(), decides from an order's ACTUAL state which
 * problems exist now, opens and resolves the matching `operational_alerts`
 * rows, sends each notification once, and stores the next moment something
 * can change (`next_due_at`, indexed). It runs
 *  - inside every fulfilment/assignment change (same transaction), and
 *  - from the scheduler (`waffrli:fulfilment-sweep`, every 15 s), which only
 *    reads due rows, in bounded batches, one row lock at a time.
 *
 * Because everything is derived from persisted timestamps, a missed run is
 * caught up by the next one, several workers cannot send twice (the marker
 * is written under the order's lock) and nothing depends on an app staying
 * open. Nothing here confirms, readies, assigns or cancels an order.
 *
 * Accuracy: a deadline is noticed within one sweep (≤ 15 s plus the run).
 */
class FulfilmentMonitor
{
    /** A request whose notification was lost between commit and queue is sent again after this. */
    private const RENOTIFY_SECONDS = 30;

    /** How often road advice is refreshed for an order still without a driver. */
    private const ADVICE_REFRESH_MINUTES = 5;

    public function __construct(protected StoreAppAccess $access) {}

    /* ------------------------------------------------------------------
     * Rules.
     * ------------------------------------------------------------------ */

    /**
     * The problems that exist at $now: alert type => context.
     *
     * @return array<string, array<string, mixed>>
     */
    public function conditions(OrderFulfilment $f, Order $order, Carbon $now, ?OrderIssue $issue): array
    {
        $found = [];
        if (! $f->state->isOpen()) {
            return $found;
        }

        if ($f->state === FulfilmentState::AwaitingStore && $f->taken_over_at === null && $f->confirmation_deadline_at !== null && $now->gte($f->confirmation_deadline_at)) {
            $found['confirmation_timeout'] = ['deadline_at' => $f->confirmation_deadline_at->toIso8601String()];
        }
        if ($issue !== null) {
            $found[$issue->kind === OrderIssue::KIND_REJECTION ? 'store_rejected' : 'store_issue'] = ['issue_id' => (int) $issue->id, 'reason' => $issue->reason];
        }
        // The store can no longer act on its own order: an administrator must take it over.
        if ($f->isStoreManaged() && $f->branch !== null && ($reason = $this->access->unavailableReason($f->branch)) !== null) {
            $found['app_unavailable'] = ['reason' => $reason];
        }
        if (! $f->state->isConfirmed()) {
            return $found;
        }

        // Self-pickup: nobody is dispatched; the only things that can go wrong are a late kitchen and a customer who does not come.
        if ($order->isPickup()) {
            if ($f->isOverdue($now)) {
                $found['preparation_overdue'] = ['expected_ready_at' => $f->current_ready_at->toIso8601String()];
            }
            if ($f->state === FulfilmentState::Ready && $now->gte($f->ready_at->copy()->addMinutes($f->threshold('pickup_uncollected_minutes')))) {
                $found['pickup_uncollected'] = ['since' => $f->ready_at->toIso8601String()];
            }

            return $found;
        }

        $assigned = $order->status === OrderStatus::Assigned;
        if (! $assigned) {
            if ($f->state === FulfilmentState::Ready) {
                $found['ready_without_driver'] = [];
            } elseif ($now->gte($this->unassignedAlertAt($f))) {
                $found['driver_required'] = [
                    'expected_ready_at' => $f->current_ready_at->toIso8601String(),
                    'because' => $now->gte($this->fixedAlertAt($f)) ? 'time' : 'travel',
                ];
            }
        }
        if ($f->isOverdue($now)) {
            $found['preparation_overdue'] = ['expected_ready_at' => $f->current_ready_at->toIso8601String()];
        }
        if ($assigned && $f->store_arrived_at === null && $now->gte($this->driverLateAt($f, $order))) {
            $found['driver_late'] = ['driver_id' => (int) $order->driver_id];
        }
        if ($assigned && $f->store_arrived_at !== null && $now->gte($f->store_arrived_at->copy()->addMinutes($f->threshold('driver_waiting_minutes')))) {
            $found['driver_waiting'] = ['driver_id' => (int) $order->driver_id, 'since' => $f->store_arrived_at->toIso8601String()];
        }
        if ($f->state === FulfilmentState::Ready && $now->gte($f->ready_at->copy()->addMinutes($f->threshold('ready_waiting_minutes')))) {
            $found['ready_waiting'] = ['since' => $f->ready_at->toIso8601String()];
        }

        return $found;
    }

    public function fixedAlertAt(OrderFulfilment $f): Carbon
    {
        return $f->current_ready_at->copy()->subMinutes($f->threshold('unassigned_alert_minutes'));
    }

    /** The fixed rule, or earlier when the road estimate of the best driver says so. */
    public function unassignedAlertAt(OrderFulfilment $f): Carbon
    {
        $fixed = $this->fixedAlertAt($f);

        return $f->recommended_dispatch_at !== null && $f->recommended_dispatch_at->lt($fixed) ? $f->recommended_dispatch_at->copy() : $fixed;
    }

    /** The driver should have reached the store by the later of readiness and assignment, plus the tolerance. */
    public function driverLateAt(OrderFulfilment $f, Order $order): Carbon
    {
        $base = $order->assigned_at !== null && $order->assigned_at->gt($f->current_ready_at) ? $order->assigned_at : $f->current_ready_at;

        return $base->copy()->addMinutes($f->threshold('driver_late_minutes'));
    }

    /** Next moment a condition can start by itself (time passing), or null. */
    protected function nextDue(OrderFulfilment $f, Order $order, Carbon $now): ?Carbon
    {
        if (! $f->state->isOpen()) {
            return null;
        }
        $times = [];
        if ($f->state === FulfilmentState::AwaitingStore && $f->taken_over_at === null) {
            if ($f->request_notified_at === null) {
                $times[] = $f->requested_at->copy()->addSeconds(self::RENOTIFY_SECONDS);
            }
            if ($f->reminded_at === null) {
                $times[] = $f->reminder_at;
            }
            $times[] = $f->confirmation_deadline_at;
        }
        if ($f->state->isConfirmed() && $order->isPickup()) {
            $times[] = $f->state === FulfilmentState::Preparing && $f->isAppMode() ? $f->current_ready_at : null;
            if ($f->state === FulfilmentState::Ready) {
                $times[] = $this->pickupReminderAt($f);
                $times[] = $f->ready_at->copy()->addMinutes($f->threshold('pickup_uncollected_minutes'));
            }
        } elseif ($f->state->isConfirmed()) {
            $assigned = $order->status === OrderStatus::Assigned;
            if ($f->state === FulfilmentState::Preparing) {
                if ($f->isAppMode()) {
                    $times[] = $f->current_ready_at;
                }
                if (! $assigned) {
                    $times[] = $this->unassignedAlertAt($f);
                    if (PlatformSettings::get('fulfilment.smart_dispatch') && $now->lt($this->unassignedAlertAt($f))) {
                        $times[] = ($f->dispatch_estimated_at ?? $f->confirmed_at)->copy()->addMinutes(self::ADVICE_REFRESH_MINUTES);
                    }
                }
            }
            if ($this->tracksDriver($f, $order, $now)) {
                $times[] = ($f->dispatch_estimated_at ?? $order->assigned_at ?? $now)->copy()->addMinutes(self::ADVICE_REFRESH_MINUTES);
            }
            if ($assigned) {
                $times[] = $f->store_arrived_at === null ? $this->driverLateAt($f, $order) : $f->store_arrived_at->copy()->addMinutes($f->threshold('driver_waiting_minutes'));
            }
            if ($f->state === FulfilmentState::Ready) {
                $times[] = $f->ready_at->copy()->addMinutes($f->threshold('ready_waiting_minutes'));
            }
        }

        return collect($times)->filter(fn (?Carbon $at) => $at !== null && $at->gt($now))->sort()->first();
    }

    /* ------------------------------------------------------------------
     * Evaluation (under the order's row lock, in the caller's transaction).
     * ------------------------------------------------------------------ */

    public function evaluate(OrderFulfilment $f, Order $order, ?Carbon $now = null): void
    {
        $now ??= now();
        $issue = OrderIssue::query()->where('open_order_marker', $f->order_id)->first();

        if ($f->state === FulfilmentState::AwaitingStore && $f->taken_over_at === null) {
            $this->remindStore($f, $order, $now);
        }

        $conditions = $this->conditions($f, $order, $now, $issue);
        $this->syncAlerts($f, $order, $conditions, $now);

        if (isset($conditions['confirmation_timeout']) && $f->timed_out_at === null) {
            // The moment it was noticed; the deadline itself is confirmation_deadline_at.
            $f->forceFill(['timed_out_at' => $now, 'timeout_count' => $f->timeout_count + 1]);
            FulfilmentLog::record($f, 'confirmation_timeout', Actor::system(), ['meta' => ['deadline_at' => $f->confirmation_deadline_at->toIso8601String()]]);
            StoreNotifier::order($order, $f, 'confirmation_deadline_exceeded', 'r'.$f->request_count);
        }
        if (isset($conditions['preparation_overdue']) && $f->overdue_notified_at === null) {
            // Once per estimate: a new estimate clears the marker.
            $f->forceFill(['overdue_notified_at' => $now]);
            FulfilmentLog::record($f, 'preparation_overdue', Actor::system(), ['new_ready_at' => $f->current_ready_at]);
            StoreNotifier::order($order, $f, 'preparation_overdue', 'v'.$f->revision);
            // Not when the driver may collect anyway (taken over, or pickup authorized by an administrator).
            if ($f->isStoreManaged() && $f->pickup_authorized_at === null) {
                DriverFulfilmentNotifier::send($order, $f, 'preparation_overdue');
            }
        }

        if ($order->isPickup()) {
            $this->remindCustomer($f, $order, $now);
        }

        $f->next_due_at = $this->nextDue($f, $order, $now);
        if ($f->isDirty()) {
            $f->save();
        }
    }

    /** When the customer is reminded of a ready order (setting `fulfilment.pickup_reminder_minutes`, 0 = never). */
    private function pickupReminderAt(OrderFulfilment $f): ?Carbon
    {
        $minutes = $f->threshold('pickup_reminder_minutes');

        return $minutes > 0 && $f->ready_at !== null ? $f->ready_at->copy()->addMinutes($minutes) : null;
    }

    /** One reminder per order; marked under the order's lock. */
    private function remindCustomer(OrderFulfilment $f, Order $order, Carbon $now): void
    {
        $at = $f->state === FulfilmentState::Ready ? $this->pickupReminderAt($f) : null;
        if ($at === null || $now->lt($at) || $order->user === null
            || OrderPickup::query()->where('order_id', $order->id)->whereNull('reminded_at')->update(['reminded_at' => $now, 'updated_at' => $now]) !== 1) {
            return;
        }
        FulfilmentLog::record($f, 'pickup_reminder', Actor::system());
        Notify::send($order->user, new CustomerOrderUpdate('pickup_reminder', $order));
    }

    private function remindStore(OrderFulfilment $f, Order $order, Carbon $now): void
    {
        // Lost between commit and queue (process killed): send the request again. Same event id,
        // so a store that did receive it does not see it twice.
        if ($f->request_notified_at === null && $now->gte($f->requested_at->copy()->addSeconds(self::RENOTIFY_SECONDS))) {
            StoreNotifier::requested($order, $f);
        }
        // After an outage longer than the window only the timeout is sent, not a stale reminder.
        if ($f->reminded_at === null && $f->reminder_at !== null && $now->gte($f->reminder_at) && $now->lt($f->confirmation_deadline_at)) {
            $f->forceFill(['reminded_at' => $now]);
            FulfilmentLog::record($f, 'confirmation_reminder', Actor::system());
            StoreNotifier::order($order, $f, 'confirmation_reminder', 'r'.$f->request_count);
        }
    }

    /** @param array<string, array<string, mixed>> $conditions */
    private function syncAlerts(OrderFulfilment $f, Order $order, array $conditions, Carbon $now): void
    {
        $open = OperationalAlert::query()->where('order_id', $f->order_id)->unresolved()->get()->keyBy('type');
        $changed = false;

        foreach ($open as $type => $alert) {
            // `pickup_blocked` is opened by a refused pickup and ends when pickup becomes possible.
            $still = $type === 'pickup_blocked' ? ($f->state === FulfilmentState::Preparing && $f->pickup_authorized_at === null && $order->status === OrderStatus::Assigned) : isset($conditions[$type]);
            if (! $still) {
                $alert->forceFill(['open_key' => null, 'resolved_at' => $now, 'resolution' => $f->state->isOpen() ? 'condition_ended' : $f->state->value])->save();
                $changed = true;
            }
        }
        foreach ($conditions as $type => $context) {
            if (! $open->has($type)) {
                $changed = $this->open($f, $order, $type, $context, $now) || $changed;
            }
        }
        if ($changed) {
            Realtime::admin('order.fulfilment_changed', (int) $order->id, (string) $order->order_number);
        }
    }

    /** @param array<string, mixed> $context */
    public function open(OrderFulfilment $f, Order $order, string $type, array $context, ?Carbon $now = null): bool
    {
        $now ??= now();
        $key = $type.':'.$f->order_id;
        // The caller holds the order's lock; the unique key is the second line of defence.
        $created = DB::table('operational_alerts')->insertOrIgnore([
            'order_id' => $f->order_id, 'store_id' => $f->store_id, 'branch_id' => $f->branch_id, 'type' => $type,
            'severity' => OperationalAlert::TYPES[$type], 'open_key' => $key, 'context' => json_encode($context),
            'opened_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]) === 1;
        if ($created) {
            $id = (int) OperationalAlert::query()->where('open_key', $key)->value('id');
            AdminAlerts::send('fulfilment.'.$type, (int) $order->id, (string) $order->order_number, ['store' => $this->storeName($f)], 'operational:'.$id);
        }

        return $created;
    }

    private function storeName(OrderFulfilment $f): string
    {
        $store = $f->store;
        $branch = $f->branch;

        return trim(($store?->name ?? '—').($branch !== null ? ' · '.$branch->name : ''));
    }

    /* ------------------------------------------------------------------
     * Entry points.
     * ------------------------------------------------------------------ */

    /** Re-evaluates one order from its current state (scheduler, offer outcomes, account changes). */
    public function reevaluate(int $orderId, bool $refreshAdvice = false): void
    {
        DB::transaction(function () use ($orderId, $refreshAdvice) {
            $order = Order::query()->lockForUpdate()->find($orderId);
            $f = OrderFulfilment::query()->where('order_id', $orderId)->lockForUpdate()->first();
            if ($order === null || $f === null) {
                return;
            }
            $this->evaluate($f, $order);
            if ($refreshAdvice || $this->adviceIsDue($f, $order)) {
                $this->queueAdvice($f, $order);
            }
        });
    }

    private function adviceIsDue(OrderFulfilment $f, Order $order): bool
    {
        if ($order->isPickup()) {
            return false;
        }
        $since = match (true) {
            $f->state === FulfilmentState::Preparing && $order->status === OrderStatus::Accepted && now()->lt($this->unassignedAlertAt($f)) => $f->dispatch_estimated_at ?? $f->confirmed_at,
            $this->tracksDriver($f, $order, now()) => $f->dispatch_estimated_at ?? $order->assigned_at,
            default => null,
        };

        return $since !== null && now()->gte($since->copy()->addMinutes(self::ADVICE_REFRESH_MINUTES));
    }

    /** The assigned driver's arrival time at the store is kept fresh until the arrival (at most an hour past "late"). */
    private function tracksDriver(OrderFulfilment $f, Order $order, Carbon $now): bool
    {
        return $f->state->isConfirmed() && $f->state->isOpen() && $order->status === OrderStatus::Assigned && $f->store_arrived_at === null
            && PlatformSettings::get('fulfilment.smart_dispatch') && $now->lt($this->driverLateAt($f, $order)->addHour());
    }

    /** Road advice is computed by a queued job after the commit, never while rows are locked. */
    public function queueAdvice(OrderFulfilment $f, Order $order): void
    {
        if ($order->isPickup()) {
            return;
        }
        $needsDriver = $f->state === FulfilmentState::Preparing && $order->status === OrderStatus::Accepted && PlatformSettings::get('fulfilment.smart_dispatch');
        if (! $needsDriver && ! $this->tracksDriver($f, $order, now())) {
            return;
        }
        $orderId = (int) $order->id;
        DB::afterCommit(function () use ($orderId) {
            try {
                RefreshDispatchEstimate::dispatch($orderId);
            } catch (Throwable $e) {
                Log::warning('fulfilment.advice_not_queued', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            }
        });
    }

    /** Result of RefreshDispatchEstimate; dropped when the order, its estimate or its driver changed meanwhile. */
    public function storeDispatchEstimate(int $orderId, int $revision, ?int $driverId, ?Carbon $dispatchAt, array $estimate): void
    {
        DB::transaction(function () use ($orderId, $revision, $driverId, $dispatchAt, $estimate) {
            $order = Order::query()->lockForUpdate()->find($orderId);
            $f = OrderFulfilment::query()->where('order_id', $orderId)->lockForUpdate()->first();
            if ($order === null || $f === null || (int) $f->revision !== $revision
                || ($order->driver_id !== null ? (int) $order->driver_id : null) !== $driverId || ! $f->state->isOpen()) {
                return;
            }
            $f->forceFill(['recommended_dispatch_at' => $dispatchAt, 'dispatch_estimate' => $estimate, 'dispatch_estimated_at' => now()]);
            $this->evaluate($f, $order);
        });
    }

    /**
     * Processes the due rows. Bounded: $limit rows per run, read by the
     * next_due_at index; a failing row is logged, postponed and never blocks
     * the others.
     *
     * @return array{processed: int, failed: int}
     */
    public function sweep(int $limit = 200): array
    {
        $processed = $failed = 0;
        $ids = OrderFulfilment::query()->whereNotNull('next_due_at')->where('next_due_at', '<=', now())->orderBy('next_due_at')->limit($limit)->pluck('order_id');
        foreach ($ids as $orderId) {
            try {
                $this->reevaluate((int) $orderId);
                $processed++;
            } catch (Throwable $e) {
                $failed++;
                report($e);
                Log::error('fulfilment.deadline_failed', ['order_id' => (int) $orderId, 'error' => $e->getMessage()]);
                OrderFulfilment::query()->where('order_id', $orderId)->update(['next_due_at' => now()->addMinute()]);
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    /**
     * Activation, scope or account changes of a store: open application
     * orders are re-checked, so an order nobody can answer any more raises
     * an alert at once (and it ends when access returns).
     */
    public function accessChanged(int $storeId): void
    {
        $ids = OrderFulfilment::query()->where('store_id', $storeId)->open()->where('processing_mode', OrderFulfilment::MODE_APP)
            ->whereNull('taken_over_at')->orderBy('id')->limit(500)->pluck('order_id');
        foreach ($ids as $orderId) {
            $this->reevaluate((int) $orderId);
        }
    }
}
