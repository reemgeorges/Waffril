<?php

namespace App\Services\Fulfilment;

use App\Enums\FulfilmentState;
use App\Enums\OrderStatus;
use App\Events\Realtime\CustomerPickupChanged;
use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderFulfilment;
use App\Models\OrderFulfilmentEvent;
use App\Models\OrderIssue;
use App\Models\OrderItem;
use App\Models\OrderPickup;
use App\Models\StoreAccount;
use App\Notifications\CustomerOrderUpdate;
use App\Services\Audit\AdminAudit;
use App\Services\Notifications\AdminAlerts;
use App\Services\Order\OrderStateMachine;
use App\Services\Order\PickupService;
use App\Services\Realtime\Notify;
use App\Services\Realtime\Realtime;
use App\Services\StoreApp\StoreAppAccess;
use App\Support\Auth\AdminPermissions;
use App\Support\Fulfilment\Actor;
use App\Support\Fulfilment\FulfilmentPolicy;
use App\Support\Settings\PlatformSettings;
use App\Support\StoreApp\StorePermissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2026-12-26, phase 6) — the only writer of an order's internal
 * fulfilment (docs/waffrli/store-application.md has the full transition
 * tables).
 *
 *   (none) ─approve→ awaiting_store ─confirm→ preparing ─ready→ ready ─pickup→ collected
 *                      │   ▲                      └────────pickup──────────────┘
 *                      ▼   │ reconfirm
 *                     issue ─confirm on behalf→ preparing        any open state ─cancel→ cancelled
 *
 * Rules that hold for every method:
 *  - one transaction; the ORDER row is locked first, then its fulfilment, so
 *    stores, administrators, drivers, cancellations and the scheduler are
 *    serialized and the first valid action wins;
 *  - an action that is no longer possible answers 409 with a stable
 *    `error_code` and the current state; a repeated one (same actor, same
 *    result, or the same `operation_id`) succeeds without a second effect;
 *  - orders.status changes only through OrderStateMachine: `pending →
 *    accepted` happens exactly once, at the final confirmation, so the
 *    customer hears "accepted" once and nothing before it. Nothing here
 *    touches prices, payments, stock, trips or compensation.
 */
class FulfilmentService
{
    public function __construct(
        protected OrderStateMachine $machine,
        protected FulfilmentMonitor $monitor,
        protected StoreAppAccess $access,
        protected OrderPacking $packing,
    ) {}

    /* ------------------------------------------------------------------
     * Approval by an administrator (OrderAdminService::accept, which already
     * checked permission, status, schedule, branch and availability).
     * ------------------------------------------------------------------ */

    /** Runs in the caller's transaction, with the pending order locked. */
    public function approve(Order $order, Admin $admin, ?int $minutes): Order
    {
        if (OrderFulfilment::query()->where('order_id', $order->id)->lockForUpdate()->exists()) {
            throw $this->conflict('already_approved', $order);
        }
        $branch = $order->branch;
        $mode = $this->access->modeFor($branch);
        $now = now();

        $f = new OrderFulfilment;
        $f->forceFill([
            'order_id' => $order->id, 'store_id' => $branch->store_id, 'branch_id' => $branch->id,
            'processing_mode' => $mode['mode'], 'mode_reason' => $mode['reason'],
            'policy' => FulfilmentPolicy::current(), 'revision' => 1,
            'approved_at' => $now, 'approved_by_admin_id' => $admin->id,
            'state' => FulfilmentState::AwaitingStore,
            // Column defaults, needed on the model before the row is re-read.
            'request_count' => 0, 'timeout_count' => 0, 'estimate_changes' => 0, 'admin_intervention' => false, 'collected_without_ready' => false,
        ]);

        if ($f->isAppMode()) {
            $f->setRelation('branch', $branch);
            $this->startRequest($f, $now);
            $f->save();
            FulfilmentLog::record($f, 'approved', Actor::admin($admin), ['meta' => ['mode' => $f->processing_mode]]);
            FulfilmentLog::record($f, 'confirmation_requested', Actor::system(), ['meta' => ['deadline_at' => $f->confirmation_deadline_at->toIso8601String()]]);
            StoreNotifier::requested($order, $f);
            $this->monitor->evaluate($f, $order, $now);
            AdminAudit::log('order.approved', $order, ['mode' => 'app'], $admin);
            Realtime::admin('order.fulfilment_changed', (int) $order->id, (string) $order->order_number);

            return $order;
        }

        // Manual store: approval and confirmation are one action, no waiting period.
        $minutes = FulfilmentPolicy::assertMinutes($minutes);
        FulfilmentLog::record(tap($f)->save(), 'approved', Actor::admin($admin), ['meta' => ['mode' => $f->processing_mode, 'why' => $f->mode_reason]]);

        return $this->applyConfirmation($order, $f, Actor::admin($admin), $minutes, OrderFulfilment::METHOD_MANUAL, null, null, $now);
    }

    private function startRequest(OrderFulfilment $f, Carbon $now): void
    {
        $reminder = $f->threshold('confirmation_reminder_minutes');
        $f->forceFill([
            'state' => FulfilmentState::AwaitingStore,
            'requested_at' => $now, 'first_requested_at' => $f->first_requested_at ?? $now,
            'request_count' => (int) $f->request_count + 1, 'request_notified_at' => null,
            'reminder_at' => $reminder > 0 ? $now->copy()->addMinutes($reminder) : null,
            'confirmation_deadline_at' => $now->copy()->addMinutes($f->threshold('confirmation_deadline_minutes')),
            'reminded_at' => null, 'timed_out_at' => null,
        ]);
    }

    /* ------------------------------------------------------------------
     * Final confirmation.
     * ------------------------------------------------------------------ */

    /** The store confirms; also after the deadline, while nobody else resolved the order. */
    public function confirmByStore(StoreAccount $account, int $orderId, int $minutes, ?string $operationId): Order
    {
        return $this->storeAction($account, $orderId, StorePermissions::ORDERS_CONFIRM, $operationId, 'confirmed',
            function (Order $order, OrderFulfilment $f) use ($account, $minutes, $operationId) {
                if ($f->state->isConfirmed() && Actor::store($account)->is($f->confirmed_by_type, $f->confirmed_by_id)) {
                    return $order; // a retry without operation_id after a lost answer
                }
                $this->assertAwaiting($order, $f);

                return $this->applyConfirmation($order, $f, Actor::store($account), FulfilmentPolicy::assertMinutes($minutes), OrderFulfilment::METHOD_STORE, null, $operationId, now());
            });
    }

    /**
     * An administrator confirms for the store: after the deadline, after a
     * rejection, or after taking the order over. Before the deadline it is an
     * emergency override: `fulfilment.override` and a written reason.
     */
    public function confirmOnBehalf(Order $order, Admin $admin, ?int $minutes, ?string $reason = null): Order
    {
        $this->authorize($admin, 'fulfilment.manage');

        return $this->locked($order, function (Order $order, OrderFulfilment $f) use ($admin, $minutes, $reason) {
            if (! in_array($f->state, [FulfilmentState::AwaitingStore, FulfilmentState::Issue], true)) {
                throw $this->conflict($this->closedCode($f), $order, $f);
            }
            $this->assertPending($order, $f);
            $method = match (true) {
                $f->taken_over_at !== null => OrderFulfilment::METHOD_AFTER_TAKEOVER,
                $f->state === FulfilmentState::Issue => OrderFulfilment::METHOD_AFTER_REJECTION,
                $f->isPastDeadline() => OrderFulfilment::METHOD_AFTER_TIMEOUT,
                default => OrderFulfilment::METHOD_OVERRIDE,
            };
            if ($method === OrderFulfilment::METHOD_OVERRIDE) {
                if (! AdminPermissions::allows($admin, 'fulfilment.override')) {
                    throw new BusinessRuleException(__('fulfilment.errors.wait_for_deadline', ['at' => $f->confirmation_deadline_at->copy()->setTimezone(PlatformSettings::timezone())->format('H:i:s')]), 403, errorCode: 'deadline_not_reached', current: FulfilmentPresenter::conflict($order, $f));
                }
                $reason = $this->requiredReason($reason);
            } elseif ($method === OrderFulfilment::METHOD_AFTER_REJECTION) {
                // The store said it cannot; what was agreed with it is recorded.
                $reason = $this->requiredReason($reason);
            }
            $minutes = FulfilmentPolicy::assertMinutes($minutes);
            $this->closeIssue($order, 'confirmed', Actor::admin($admin), $reason);
            $order = $this->applyConfirmation($order, $f, Actor::admin($admin), $minutes, $method, $reason, null, now());
            AdminAudit::log('order.confirmed_on_behalf', $order, array_filter(['method' => $method, 'minutes' => $minutes, 'reason' => $reason]), $admin);
            StoreNotifier::order($order, $f, 'admin_confirmed', 'v'.$f->revision);

            return $order;
        });
    }

    /** The single place where preparation starts and the order becomes `accepted`. */
    private function applyConfirmation(Order $order, OrderFulfilment $f, Actor $actor, int $minutes, string $method, ?string $reason, ?string $operationId, Carbon $now): Order
    {
        $from = $f->state;
        $ready = $now->copy()->addMinutes($minutes);
        $f->forceFill([
            'state' => FulfilmentState::Preparing,
            'revision' => $f->revision + 1,
            'confirmed_at' => $now, 'confirmed_by_type' => $actor->type, 'confirmed_by_id' => $actor->id, 'confirmation_method' => $method,
            'admin_intervention' => ! in_array($method, [OrderFulfilment::METHOD_STORE, OrderFulfilment::METHOD_MANUAL], true),
            'first_response_at' => $f->first_response_at ?? ($method === OrderFulfilment::METHOD_STORE ? $now : null),
            'original_prep_minutes' => $minutes, 'preparation_started_at' => $now, 'original_ready_at' => $ready, 'current_ready_at' => $ready,
        ])->save();
        FulfilmentLog::record($f, 'confirmed', $actor, [
            'from' => $from, 'reason' => $reason, 'new_ready_at' => $ready, 'operation_id' => $operationId, 'meta' => ['method' => $method, 'minutes' => $minutes],
        ]);

        // pending → accepted, exactly once. accepted_by_admin_id stays the administrator who approved it.
        $order = $this->machine->transition($order, OrderStatus::Accepted, $actor->type, $actor->id, [
            'accepted_at' => $now, 'accepted_by_admin_id' => $f->approved_by_admin_id, 'urgent_at' => null,
        ]);
        $this->announce($order, $f, 'confirmed');
        $this->monitor->queueAdvice($f, $order);

        return $order;
    }

    /* ------------------------------------------------------------------
     * Rejection and problems.
     * ------------------------------------------------------------------ */

    /** @param array{reason: string, note?: ?string, order_item_id?: ?int, component_index?: ?int} $data */
    public function rejectByStore(StoreAccount $account, int $orderId, array $data, ?string $operationId): Order
    {
        return $this->storeAction($account, $orderId, StorePermissions::ORDERS_CONFIRM, $operationId, 'rejected',
            function (Order $order, OrderFulfilment $f) use ($account, $data, $operationId) {
                $open = OrderIssue::query()->where('open_order_marker', $order->id)->first();
                if ($f->state === FulfilmentState::Issue && $open !== null && Actor::store($account)->is($open->reported_by_type, $open->reported_by_id) && $open->reason === $data['reason']) {
                    return $order;
                }
                $this->assertAwaiting($order, $f);
                $issue = $this->createIssue($order, $f, OrderIssue::KIND_REJECTION, Actor::store($account), $data);
                $from = $f->state;
                $f->forceFill(['state' => FulfilmentState::Issue, 'revision' => $f->revision + 1, 'first_response_at' => $f->first_response_at ?? now()])->save();
                FulfilmentLog::record($f, 'rejected', Actor::store($account), ['from' => $from, 'reason' => $issue->note, 'operation_id' => $operationId, 'meta' => $this->issueMeta($issue)]);
                $this->announce($order, $f, 'rejected');

                return $order;
            });
    }

    /** A problem found after confirming; the order stays in its real state and an administrator decides. */
    public function reportIssue(StoreAccount $account, int $orderId, array $data, ?string $operationId): Order
    {
        return $this->storeAction($account, $orderId, StorePermissions::ORDERS_CONFIRM, $operationId, 'issue_reported',
            function (Order $order, OrderFulfilment $f) use ($account, $data, $operationId) {
                if (! $f->state->isConfirmed()) {
                    throw $this->conflict($f->state === FulfilmentState::AwaitingStore ? 'not_confirmed' : $this->closedCode($f), $order, $f);
                }
                $open = OrderIssue::query()->where('open_order_marker', $order->id)->first();
                if ($open !== null) {
                    if (Actor::store($account)->is($open->reported_by_type, $open->reported_by_id) && $open->reason === $data['reason']) {
                        return $order;
                    }
                    throw $this->conflict('issue_already_open', $order, $f);
                }
                $issue = $this->createIssue($order, $f, OrderIssue::KIND_ISSUE, Actor::store($account), $data);
                $f->forceFill(['revision' => $f->revision + 1])->save();
                FulfilmentLog::record($f, 'issue_reported', Actor::store($account), ['from' => $f->state, 'reason' => $issue->note, 'operation_id' => $operationId, 'meta' => $this->issueMeta($issue)]);
                $this->announce($order, $f, 'issue_reported');

                return $order;
            });
    }

    /**
     * An administrator settles a report without changing the order's lines or
     * prices: a rejection goes back to the store for a new confirmation
     * (`reconfirm`), a later problem is closed (`continue`). Confirming on
     * behalf and cancelling settle it as well.
     */
    public function resolveIssue(Order $order, Admin $admin, string $note): Order
    {
        $this->authorize($admin, 'fulfilment.manage');
        $note = $this->requiredReason($note);

        return $this->locked($order, function (Order $order, OrderFulfilment $f) use ($admin, $note) {
            $issue = OrderIssue::query()->where('open_order_marker', $order->id)->lockForUpdate()->first();
            if ($issue === null || ! $f->state->isOpen()) {
                throw $this->conflict('no_open_issue', $order, $f);
            }
            $from = $f->state;
            $actor = Actor::admin($admin);
            if ($issue->kind === OrderIssue::KIND_REJECTION) {
                $this->assertPending($order, $f);
                if (! $f->isStoreManaged()) {
                    throw $this->conflict('taken_over', $order, $f);
                }
                $this->closeIssue($order, 'reconfirm', $actor, $note);
                $this->startRequest($f, now());
                $f->forceFill(['revision' => $f->revision + 1])->save();
                FulfilmentLog::record($f, 'issue_resolved', $actor, ['from' => $from, 'reason' => $note, 'meta' => ['resolution' => 'reconfirm']]);
                FulfilmentLog::record($f, 'confirmation_requested', Actor::system(), ['meta' => ['deadline_at' => $f->confirmation_deadline_at->toIso8601String()]]);
                StoreNotifier::order($order, $f, 'issue_resolved', 'i'.$issue->id);
                StoreNotifier::requested($order, $f);
            } else {
                $this->closeIssue($order, 'continued', $actor, $note);
                $f->forceFill(['revision' => $f->revision + 1])->save();
                FulfilmentLog::record($f, 'issue_resolved', $actor, ['from' => $from, 'reason' => $note, 'meta' => ['resolution' => 'continued']]);
                StoreNotifier::order($order, $f, 'issue_resolved', 'i'.$issue->id);
            }
            AdminAudit::log('order.issue_resolved', $order, ['issue_id' => $issue->id, 'note' => $note], $admin);
            $this->announce($order, $f, 'issue_resolved');

            return $order;
        });
    }

    private function createIssue(Order $order, OrderFulfilment $f, string $kind, Actor $actor, array $data): OrderIssue
    {
        $reason = (string) ($data['reason'] ?? '');
        $note = trim((string) ($data['note'] ?? ''));
        if (! in_array($reason, OrderIssue::REASONS, true) || ($reason === 'other' && mb_strlen($note) < 3)) {
            throw new BusinessRuleException(__('fulfilment.errors.issue_reason_required'), 422, errorCode: 'reason_required');
        }
        $itemId = $data['order_item_id'] ?? null;
        $component = $data['component_index'] ?? null;
        if ($itemId !== null) {
            $item = OrderItem::query()->where('order_id', $order->id)->find($itemId);
            if ($item === null || ($component !== null && ! isset($item->package_snapshot['contents'][$component]))) {
                throw new BusinessRuleException(__('fulfilment.errors.issue_item_invalid'), 422, errorCode: 'issue_item_invalid');
            }
        } elseif (in_array($reason, OrderIssue::ITEM_REASONS, true)) {
            throw new BusinessRuleException(__('fulfilment.errors.issue_item_required'), 422, errorCode: 'issue_item_required');
        }

        return OrderIssue::query()->create([
            'order_id' => $order->id, 'store_id' => $f->store_id, 'branch_id' => $f->branch_id, 'open_order_marker' => $order->id,
            'kind' => $kind, 'reason' => $reason, 'note' => $note === '' ? null : mb_substr($note, 0, 500),
            'order_item_id' => $itemId, 'component_index' => $itemId !== null ? $component : null,
            'reported_by_type' => $actor->type, 'reported_by_id' => $actor->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function issueMeta(OrderIssue $issue): array
    {
        return array_filter(['issue_id' => (int) $issue->id, 'reason' => $issue->reason, 'order_item_id' => $issue->order_item_id, 'component_index' => $issue->component_index], fn ($v) => $v !== null);
    }

    private function closeIssue(Order $order, string $resolution, Actor $actor, ?string $note = null): ?OrderIssue
    {
        $issue = OrderIssue::query()->where('open_order_marker', $order->id)->lockForUpdate()->first();
        $issue?->forceFill([
            'open_order_marker' => null, 'resolution' => $resolution, 'resolution_note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'resolved_by_type' => $actor->type, 'resolved_by_id' => $actor->id, 'resolved_at' => now(),
        ])->save();

        return $issue;
    }

    /* ------------------------------------------------------------------
     * Preparation estimate.
     * ------------------------------------------------------------------ */

    public const ESTIMATE_ADD = 'add';

    public const ESTIMATE_REMAINING = 'remaining';

    /**
     * `add`: N minutes later than the current expected time; when that time
     * has already passed, N minutes from now. `remaining`: ready N minutes
     * from now (may be earlier than before). The preparation start and the
     * original estimate never change.
     */
    public static function revisedReadyAt(OrderFulfilment $f, string $mode, int $minutes, Carbon $now): Carbon
    {
        $base = $mode === self::ESTIMATE_ADD && $f->current_ready_at->gt($now) ? $f->current_ready_at->copy() : $now->copy();

        return $base->addMinutes($minutes);
    }

    public function changeEstimateByStore(StoreAccount $account, int $orderId, string $mode, int $minutes, ?string $reason, ?int $revision, ?string $operationId): Order
    {
        return $this->storeAction($account, $orderId, StorePermissions::ORDERS_ESTIMATE, $operationId, 'estimate_changed',
            fn (Order $order, OrderFulfilment $f) => $this->applyEstimate($order, $f, Actor::store($account), $mode, $minutes, $reason, $revision, $operationId));
    }

    public function changeEstimateByAdmin(Order $order, Admin $admin, string $mode, int $minutes, ?string $reason, ?int $revision = null): Order
    {
        $this->authorize($admin, 'fulfilment.manage');

        return $this->locked($order, function (Order $order, OrderFulfilment $f) use ($admin, $mode, $minutes, $reason, $revision) {
            $order = $this->applyEstimate($order, $f, Actor::admin($admin), $mode, $minutes, $reason, $revision, null);
            AdminAudit::log('order.preparation_changed', $order, array_filter(['ready_at' => $f->current_ready_at->toIso8601String(), 'reason' => $reason]), $admin);

            return $order;
        });
    }

    private function applyEstimate(Order $order, OrderFulfilment $f, Actor $actor, string $mode, int $minutes, ?string $reason, ?int $revision, ?string $operationId): Order
    {
        if ($f->state !== FulfilmentState::Preparing) {
            throw $this->conflict(match ($f->state) {
                FulfilmentState::AwaitingStore, FulfilmentState::Issue => 'not_confirmed',
                FulfilmentState::Ready => 'already_ready',
                default => $this->closedCode($f),
            }, $order, $f);
        }
        // The screen the change was made on must show the current estimate.
        if ($revision !== null && $revision !== (int) $f->revision) {
            throw $this->conflict('stale_revision', $order, $f);
        }
        if (! in_array($mode, [self::ESTIMATE_ADD, self::ESTIMATE_REMAINING], true) || $minutes < 1) {
            throw new BusinessRuleException(__('fulfilment.errors.preparation_out_of_range', ['min' => FulfilmentPolicy::min(), 'max' => FulfilmentPolicy::max()]), 422, errorCode: 'preparation_out_of_range');
        }
        $now = now();
        $previous = $f->current_ready_at;
        $ready = self::revisedReadyAt($f, $mode, $minutes, $now);
        if ($now->diffInMinutes($ready, false) > FulfilmentPolicy::max()) {
            throw new BusinessRuleException(__('fulfilment.errors.preparation_out_of_range', ['min' => FulfilmentPolicy::min(), 'max' => FulfilmentPolicy::max()]), 422, errorCode: 'preparation_out_of_range');
        }
        $delay = (int) ceil($previous->diffInSeconds($ready, false) / 60);
        $reason = trim((string) $reason);
        if ($reason === '' && self::reasonRequired($f, $delay)) {
            throw new BusinessRuleException(__('fulfilment.errors.extension_reason_required'), 422, errorCode: 'reason_required', current: FulfilmentPresenter::conflict($order, $f));
        }
        $f->forceFill([
            'current_ready_at' => $ready, 'estimate_changes' => $f->estimate_changes + 1, 'revision' => $f->revision + 1,
            'overdue_notified_at' => null, 'recommended_dispatch_at' => null, 'dispatch_estimate' => null, 'dispatch_estimated_at' => null,
        ])->save();
        FulfilmentLog::record($f, 'estimate_changed', $actor, [
            'from' => $f->state, 'reason' => $reason, 'previous_ready_at' => $previous, 'new_ready_at' => $ready, 'operation_id' => $operationId,
            'meta' => ['mode' => $mode, 'minutes' => $minutes, 'delay_minutes' => $delay],
        ]);
        DriverFulfilmentNotifier::send($order, $f, 'estimate_changed');
        // The customer plans the trip to the restaurant around this time.
        $this->tellPickupCustomer($order, $f, $delay !== 0 ? 'pickup_time_changed' : null);
        if ($actor->type === 'store') {
            AdminAlerts::send('fulfilment.estimate_changed', (int) $order->id, (string) $order->order_number, ['minutes' => (string) max(0, (int) ceil($now->diffInSeconds($ready, false) / 60))], 'estimate:'.$order->id.':'.$f->revision);
        } else {
            StoreNotifier::order($order, $f, 'estimate_changed', 'v'.$f->revision);
        }
        $this->announce($order, $f, 'estimate_changed', driver: false, store: $actor->type === 'store');
        $this->monitor->queueAdvice($f, $order);

        return $order;
    }

    /** Significant or repeated delays need a written reason (settings `fulfilment.extension_reason_*`). */
    public static function reasonRequired(OrderFulfilment $f, int $delayMinutes): bool
    {
        return $delayMinutes > 0 && ($delayMinutes >= (int) PlatformSettings::get('fulfilment.extension_reason_minutes')
            || $f->estimate_changes + 1 >= (int) PlatformSettings::get('fulfilment.extension_reason_from'));
    }

    /* ------------------------------------------------------------------
     * Readiness.
     * ------------------------------------------------------------------ */

    public function markReadyByStore(StoreAccount $account, int $orderId, ?string $operationId): Order
    {
        return $this->storeAction($account, $orderId, StorePermissions::ORDERS_READY, $operationId, 'ready',
            function (Order $order, OrderFulfilment $f) use ($account, $operationId) {
                if ($f->state === FulfilmentState::Ready) {
                    return $order; // already ready: the result the caller wants
                }
                if (OrderIssue::query()->where('open_order_marker', $order->id)->exists()) {
                    throw $this->conflict('issue_open', $order, $f);
                }

                return $this->applyReady($order, $f, Actor::store($account), null, $operationId);
            });
    }

    /**
     * 2027-01-04: packing marks shared by the store's devices, only during preparation. Serialized with "ready",
     * cancellation and takeover by the same locks; changes none of what they change (see OrderPacking).
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{packing: array<string, mixed>, lines: list<array<string, mixed>>}
     */
    public function setPackedByStore(StoreAccount $account, int $orderId, array $lines, ?int $expectedVersion = null): array
    {
        $result = [];
        $this->storeAction($account, $orderId, StorePermissions::ORDERS_READY, null, 'packed',
            function (Order $order, OrderFulfilment $f) use ($account, $lines, $expectedVersion, &$result) {
                if ($f->state !== FulfilmentState::Preparing) {
                    throw $this->conflict('packing_closed', $order, $f);
                }
                $result = $this->packing->apply($order, $f, $account, $lines, $expectedVersion);

                return $order;
            });

        return $result;
    }

    /** For stores without the application, and for one that forgot (then with a reason). */
    public function markReadyByAdmin(Order $order, Admin $admin, ?string $reason = null): Order
    {
        $this->authorize($admin, 'fulfilment.manage');

        return $this->locked($order, function (Order $order, OrderFulfilment $f) use ($admin, $reason) {
            if ($f->state === FulfilmentState::Ready) {
                return $order;
            }
            if ($f->isStoreManaged()) {
                $reason = $this->requiredReason($reason);
            }
            if ($f->state === FulfilmentState::Preparing) {
                $this->closeIssue($order, 'continued', Actor::admin($admin), $reason);
            }
            $order = $this->applyReady($order, $f, Actor::admin($admin), $reason, null);
            AdminAudit::log('order.marked_ready', $order, array_filter(['reason' => $reason]), $admin);
            StoreNotifier::order($order, $f, 'ready_by_admin', 'v'.$f->revision);

            return $order;
        });
    }

    private function applyReady(Order $order, OrderFulfilment $f, Actor $actor, ?string $reason, ?string $operationId): Order
    {
        if ($f->state !== FulfilmentState::Preparing) {
            throw $this->conflict(in_array($f->state, [FulfilmentState::AwaitingStore, FulfilmentState::Issue], true) ? 'not_confirmed' : $this->closedCode($f), $order, $f);
        }
        $from = $f->state;
        $f->forceFill(['state' => FulfilmentState::Ready, 'revision' => $f->revision + 1, 'ready_at' => now(), 'ready_by_type' => $actor->type, 'ready_by_id' => $actor->id])->save();
        FulfilmentLog::record($f, 'ready', $actor, ['from' => $from, 'reason' => $reason, 'operation_id' => $operationId]);
        DriverFulfilmentNotifier::send($order, $f, 'ready');
        $this->tellPickupCustomer($order, $f, 'ready_for_pickup');
        // Without a driver the monitor opens the urgent `ready_without_driver` alert instead.
        if ($actor->type === 'store' && ($order->status === OrderStatus::Assigned || $order->isPickup())) {
            AdminAlerts::send('fulfilment.order_ready', (int) $order->id, (string) $order->order_number, [], 'ready:'.$order->id);
        }
        $this->announce($order, $f, 'ready', driver: false);

        return $order;
    }

    /**
     * Self-pickup only (readiness of a delivery stays internal): the owner's
     * open screens refresh, and the owner is notified when it matters.
     */
    private function tellPickupCustomer(Order $order, OrderFulfilment $f, ?string $kind): void
    {
        if (! $order->isPickup()) {
            return;
        }
        $order->setRelation('fulfilment', $f);
        Realtime::publish(CustomerPickupChanged::for($order, $f));
        if ($kind !== null && $order->user !== null) {
            Notify::send($order->user, new CustomerOrderUpdate($kind, $order));
        }
    }

    /* ------------------------------------------------------------------
     * Handover to the customer (self-pickup).
     * ------------------------------------------------------------------ */

    /**
     * The store employee typed the customer's code. `$cashReceived` must be
     * true when the customer still has to pay: the order is recorded as paid
     * to this restaurant.
     */
    public function handOverByStore(StoreAccount $account, int $orderId, string $code, bool $cashReceived, ?string $operationId): Order
    {
        $refusal = null;
        $order = $this->storeAction($account, $orderId, StorePermissions::ORDERS_READY, $operationId, 'collected_by_customer',
            function (Order $order, OrderFulfilment $f) use ($account, $code, $cashReceived, $operationId, &$refusal) {
                $pickup = $this->pickupOf($order, $f);
                if ($pickup->collected_at !== null && Actor::store($account)->is($pickup->confirmed_by_type, $pickup->confirmed_by_id)) {
                    return $order; // a retry without operation_id after a lost answer
                }

                return $this->handOver($order, $f, $pickup, Actor::store($account), $code, null, $cashReceived, $operationId, $refusal);
            });
        // A wrong code is counted first (committed above), then refused.
        if ($refusal !== null) {
            throw $refusal;
        }

        return $order;
    }

    /**
     * An administrator hands over: with the customer's code (stores without
     * the application, or taken over), or without it as an audited recovery
     * (`fulfilment.override` and a written reason), which also covers an
     * order that was never marked ready.
     */
    public function handOverByAdmin(Order $order, Admin $admin, ?string $code, ?string $reason, bool $cashReceived): Order
    {
        $this->authorize($admin, 'fulfilment.manage');
        $refusal = null;
        $order = $this->locked($order, function (Order $order, OrderFulfilment $f) use ($admin, $code, $reason, $cashReceived, &$refusal) {
            $pickup = $this->pickupOf($order, $f);
            if ($pickup->collected_at !== null && Actor::admin($admin)->is($pickup->confirmed_by_type, $pickup->confirmed_by_id)) {
                return $order;
            }
            if (blank($code)) {
                $this->authorize($admin, 'fulfilment.override');
                $reason = $this->requiredReason($reason);
            } else {
                $reason = null;
            }
            $order = $this->handOver($order, $f, $pickup, Actor::admin($admin), $code, $reason, $cashReceived, null, $refusal);
            if ($refusal === null) {
                AdminAudit::log('order.handed_over', $order, array_filter(['verification' => $reason === null ? 'code' : 'override', 'reason' => $reason]), $admin);
            }

            return $order;
        });
        if ($refusal !== null) {
            throw $refusal;
        }

        return $order;
    }

    private function handOver(Order $order, OrderFulfilment $f, OrderPickup $pickup, Actor $actor, ?string $code, ?string $overrideReason, bool $cashReceived, ?string $operationId, ?BusinessRuleException &$refusal): Order
    {
        if ($f->state !== FulfilmentState::Ready && ! ($overrideReason !== null && $f->state === FulfilmentState::Preparing)) {
            throw $this->conflict(match ($f->state) {
                FulfilmentState::Preparing => 'pickup_not_ready',
                FulfilmentState::AwaitingStore, FulfilmentState::Issue => 'not_confirmed',
                default => $this->closedCode($f),
            }, $order, $f);
        }
        // The money question comes first: it must not cost the customer an attempt.
        $order->load('payments.method');
        if (! $cashReceived && PickupService::outstanding($order)->isPositive()) {
            throw new BusinessRuleException(__('fulfilment.errors.cash_confirmation_required', ['amount' => PickupService::payment($order)['amount_due'].' '.$order->currency?->code]), 422,
                errorCode: 'cash_confirmation_required', current: ['payment' => PickupService::payment($order)]);
        }
        $pickups = app(PickupService::class);
        if ($overrideReason === null && ($refusal = $pickups->check($pickup, (string) $code)) !== null) {
            FulfilmentLog::record($f, 'pickup_code_refused', $actor, ['from' => $f->state]);

            return $order;
        }
        FulfilmentLog::record($f, 'collected_by_customer', $actor, ['from' => $f->state, 'reason' => $overrideReason, 'operation_id' => $operationId,
            'meta' => array_filter(['verification' => $overrideReason === null ? 'code' : 'override', 'without_ready' => $f->ready_at === null])]);

        return $pickups->complete($order, $f, $pickup, $actor, $overrideReason);
    }

    private function pickupOf(Order $order, OrderFulfilment $f): OrderPickup
    {
        $pickup = $order->isPickup() ? OrderPickup::query()->where('order_id', $order->id)->lockForUpdate()->first() : null;
        if ($pickup === null) {
            throw $this->conflict('not_a_pickup_order', $order, $f);
        }

        return $pickup;
    }

    /* ------------------------------------------------------------------
     * Administrative recovery.
     * ------------------------------------------------------------------ */

    /**
     * From now on an administrator processes this application order; the store
     * sees it read-only. `fulfilment.manage` is enough when the store cannot
     * act any more; otherwise it is an override. The snapshotted mode stays.
     */
    public function takeOver(Order $order, Admin $admin, string $reason): Order
    {
        $this->authorize($admin, 'fulfilment.manage');
        $reason = $this->requiredReason($reason);

        return $this->locked($order, function (Order $order, OrderFulfilment $f) use ($admin, $reason) {
            if (! $f->state->isOpen()) {
                throw $this->conflict($this->closedCode($f), $order, $f);
            }
            if (! $f->isStoreManaged()) {
                throw $this->conflict('taken_over', $order, $f);
            }
            if ($f->branch === null || $this->access->unavailableReason($f->branch) === null) {
                $this->authorize($admin, 'fulfilment.override');
            }
            $f->forceFill(['taken_over_at' => now(), 'taken_over_by_admin_id' => $admin->id, 'revision' => $f->revision + 1, 'admin_intervention' => true])->save();
            FulfilmentLog::record($f, 'taken_over', Actor::admin($admin), ['from' => $f->state, 'reason' => $reason]);
            AdminAudit::log('order.taken_over', $order, ['reason' => $reason], $admin);
            StoreNotifier::order($order, $f, 'taken_over', 'v'.$f->revision);
            $this->announce($order, $f, 'taken_over');

            return $order;
        });
    }

    /**
     * Lets the driver collect an order the store never marked ready, after
     * the administrator verified the handover. The missing readiness stays
     * missing (ready_at null), it is never invented.
     */
    public function authorizePickup(Order $order, Admin $admin, string $reason): Order
    {
        $this->authorize($admin, 'fulfilment.override');
        $reason = $this->requiredReason($reason);

        return $this->locked($order, function (Order $order, OrderFulfilment $f) use ($admin, $reason) {
            if ($f->state !== FulfilmentState::Preparing) {
                throw $this->conflict($f->state === FulfilmentState::Ready ? 'already_ready' : (in_array($f->state, [FulfilmentState::AwaitingStore, FulfilmentState::Issue], true) ? 'not_confirmed' : $this->closedCode($f)), $order, $f);
            }
            if ($f->pickup_authorized_at === null) {
                $f->forceFill(['pickup_authorized_at' => now(), 'pickup_authorized_by_admin_id' => $admin->id, 'revision' => $f->revision + 1])->save();
                FulfilmentLog::record($f, 'pickup_authorized', Actor::admin($admin), ['from' => $f->state, 'reason' => $reason, 'driver_id' => $order->driver_id]);
                AdminAudit::log('order.pickup_authorized', $order, ['reason' => $reason], $admin);
                DriverFulfilmentNotifier::send($order, $f, 'pickup_authorized');
                $this->announce($order, $f, 'pickup_authorized', driver: false);
            }

            return $order;
        });
    }

    /* ------------------------------------------------------------------
     * The driver at the store (never shown to customers, never paid).
     * ------------------------------------------------------------------ */

    /** Idempotent; the first arrival time is kept. */
    public function arriveAtStore(Driver $driver, Order $order): Order
    {
        return $this->locked($order, function (Order $order, OrderFulfilment $f) use ($driver) {
            if ((int) $order->driver_id !== (int) $driver->id) {
                throw new BusinessRuleException(__('messages.driver.order_not_found'), 404);
            }
            if ($f->store_arrived_at !== null) {
                return $order;
            }
            if ($order->status !== OrderStatus::Assigned) {
                throw $this->conflict($this->closedCode($f), $order, $f);
            }
            $f->forceFill(['store_arrived_at' => now()])->save();
            FulfilmentLog::record($f, 'driver_arrived_at_store', Actor::driver($driver), ['from' => $f->state, 'driver_id' => $driver->id]);
            StoreNotifier::order($order, $f, 'driver_arrived', 'd'.$driver->id.':'.$order->assigned_at?->getTimestamp());
            $this->announce($order, $f, 'driver_arrived_at_store', driver: false, store: false);

            return $order;
        }, tracked: true);
    }

    /** The assigned driver opened navigation to the store (first time per assignment). */
    public function markEnRoute(Driver $driver, Order $order): void
    {
        if ((int) $order->driver_id !== (int) $driver->id || $order->status !== OrderStatus::Assigned
            || ! OrderFulfilment::query()->where('order_id', $order->id)->whereNull('store_en_route_at')->whereNull('store_arrived_at')->exists()) {
            return;
        }
        $this->locked($order, function (Order $order, OrderFulfilment $f) use ($driver) {
            if ((int) $order->driver_id === (int) $driver->id && $order->status === OrderStatus::Assigned && $f->store_en_route_at === null && $f->store_arrived_at === null) {
                $f->forceFill(['store_en_route_at' => now()])->save();
                FulfilmentLog::record($f, 'driver_en_route', Actor::driver($driver), ['from' => $f->state, 'driver_id' => $driver->id]);
                $this->announce($order, $f, 'driver_en_route', driver: false);
            }

            return $order;
        });
    }

    /**
     * Called with the order locked, before `assigned → picked_up`. An
     * application order must be ready, unless the setting is off or an
     * administrator authorized this pickup. Orders without a fulfilment (from
     * before this release) and manually processed ones are never blocked.
     */
    public function assertPickupAllowed(Order $order): void
    {
        $f = OrderFulfilment::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($f === null || $f->state !== FulfilmentState::Preparing || ! $f->isStoreManaged() || $f->pickup_authorized_at !== null
            || ! PlatformSettings::get('fulfilment.pickup_requires_ready')) {
            return;
        }
        throw $this->conflict('order_not_ready', $order, $f);
    }

    /** After a refused pickup (its transaction rolled back): the driver is at the counter, tell operations. */
    public function pickupRefused(int $orderId): void
    {
        DB::transaction(function () use ($orderId) {
            $order = Order::query()->lockForUpdate()->find($orderId);
            $f = OrderFulfilment::query()->where('order_id', $orderId)->lockForUpdate()->first();
            if ($order !== null && $f !== null && $f->state === FulfilmentState::Preparing && $order->status === OrderStatus::Assigned && $f->pickup_authorized_at === null
                && $this->monitor->open($f, $order, 'pickup_blocked', ['driver_id' => (int) $order->driver_id])) {
                FulfilmentLog::record($f, 'pickup_refused', Actor::of('driver', (int) $order->driver_id), ['from' => $f->state, 'driver_id' => $order->driver_id]);
                Realtime::admin('order.fulfilment_changed', $orderId, (string) $order->order_number);
            }
        });
    }

    /* ------------------------------------------------------------------
     * Order transitions (OrderStateMachine, same transaction).
     * ------------------------------------------------------------------ */

    public function onOrderTransition(Order $order, OrderStatus $from, OrderStatus $to, string $actorType, ?int $actorId, ?int $previousDriverId): void
    {
        $f = OrderFulfilment::query()->where('order_id', $order->id)->lockForUpdate()->first();
        if ($f === null || ! $f->state->isOpen()) {
            // No fulfilment (order from before this release), or it already ended.
            if ($f !== null && $to === OrderStatus::Cancelled && $f->state === FulfilmentState::Collected) {
                $f->forceFill(['state' => FulfilmentState::Cancelled, 'cancelled_at' => now(), 'revision' => $f->revision + 1])->save();
                FulfilmentLog::record($f, 'cancelled', Actor::of($actorType, $actorId), ['from' => FulfilmentState::Collected]);
                StoreNotifier::order($order, $f, 'cancelled');
            }

            return;
        }
        $actor = Actor::of($actorType, $actorId);
        $driverId = $order->driver_id !== null ? (int) $order->driver_id : null;
        $was = $f->state;

        if ($to === OrderStatus::Assigned && $driverId !== $previousDriverId) {
            $f->forceFill(['store_en_route_at' => null, 'store_arrived_at' => null, 'recommended_dispatch_at' => null, 'dispatch_estimate' => null, 'dispatch_estimated_at' => null,
                'first_assigned_at' => $f->first_assigned_at ?? $order->assigned_at ?? now()])->save();
            $kind = $previousDriverId === null ? 'driver_assigned' : 'driver_reassigned';
            FulfilmentLog::record($f, $kind, $actor, ['from' => $was, 'driver_id' => $driverId, 'meta' => array_filter(['previous_driver_id' => $previousDriverId])]);
            StoreNotifier::order($order, $f, $kind, 'd'.$driverId.':'.$order->assigned_at?->getTimestamp());
            $this->monitor->queueAdvice($f, $order);
        } elseif ($to === OrderStatus::Accepted && $previousDriverId !== null) {
            $f->forceFill(['store_en_route_at' => null, 'store_arrived_at' => null, 'recommended_dispatch_at' => null, 'dispatch_estimate' => null, 'dispatch_estimated_at' => null])->save();
            FulfilmentLog::record($f, 'driver_unassigned', $actor, ['from' => $was, 'driver_id' => $previousDriverId]);
            StoreNotifier::order($order, $f, 'driver_unassigned', 'd'.$previousDriverId.':'.now()->getTimestamp());
            $this->monitor->queueAdvice($f, $order);
        } elseif ($to === OrderStatus::PickedUp) {
            $f->forceFill(['state' => FulfilmentState::Collected, 'revision' => $f->revision + 1, 'collected_at' => $order->picked_up_at ?? now(), 'collected_without_ready' => $f->ready_at === null])->save();
            $this->closeIssue($order, 'collected', Actor::system());
            FulfilmentLog::record($f, 'collected', $actor, ['from' => $was, 'driver_id' => $driverId, 'meta' => $f->ready_at === null ? ['without_ready' => true] : null]);
            StoreNotifier::order($order, $f, 'collected');
        } elseif ($to === OrderStatus::Delivered && $order->isPickup()) {
            // handOver() wrote the event and its verification.
            $f->forceFill(['state' => FulfilmentState::Collected, 'revision' => $f->revision + 1, 'collected_at' => $order->delivered_at ?? now(), 'collected_without_ready' => $f->ready_at === null])->save();
            $this->closeIssue($order, 'collected', $actor);
            StoreNotifier::order($order, $f, 'collected_by_customer');
        } elseif ($to === OrderStatus::Cancelled) {
            $f->forceFill(['state' => FulfilmentState::Cancelled, 'revision' => $f->revision + 1, 'cancelled_at' => now()])->save();
            $this->closeIssue($order, 'cancelled', $actor);
            FulfilmentLog::record($f, 'cancelled', $actor, ['from' => $was, 'driver_id' => $previousDriverId]);
            StoreNotifier::order($order, $f, 'cancelled');
        }
        $this->monitor->evaluate($f, $order);
    }

    /* ------------------------------------------------------------------
     * Plumbing.
     * ------------------------------------------------------------------ */

    /**
     * A store action: order and scope are resolved together (an order of
     * another store or an unauthorized branch is simply not found), then the
     * permission, then a replay of the same `operation_id`.
     *
     * @param  callable(Order, OrderFulfilment): Order  $action
     */
    private function storeAction(StoreAccount $account, int $orderId, string $permission, ?string $operationId, string $type, callable $action): Order
    {
        if (! $account->mayDo($permission)) {
            throw new BusinessRuleException(__('fulfilment.errors.store_forbidden'), 403, errorCode: 'permission_denied');
        }

        // Read before the transaction: on MySQL the first plain read inside it would fix what every later plain read
        // sees, and a request that waited for the lock would then decide on the state before the winner's change.
        $branchIds = $this->access->branchIds($account);

        return DB::transaction(function () use ($account, $branchIds, $orderId, $operationId, $type, $action) {
            $order = Order::query()->whereIn('branch_id', $branchIds)->lockForUpdate()->find($orderId);
            $f = $order !== null ? OrderFulfilment::query()->where('order_id', $order->id)->where('processing_mode', OrderFulfilment::MODE_APP)->lockForUpdate()->first() : null;
            if ($order === null || $f === null) {
                throw new BusinessRuleException(__('fulfilment.errors.order_not_found'), 404, errorCode: 'order_not_found');
            }
            if ($operationId !== null) {
                $seen = OrderFulfilmentEvent::query()->where('order_id', $order->id)->where('operation_id', $operationId)->first();
                if ($seen !== null) {
                    if ($seen->type !== $type || ! Actor::store($account)->is($seen->actor_type, $seen->actor_id)) {
                        throw $this->conflict('operation_id_reused', $order, $f);
                    }

                    return $order; // the answer of the first request was lost: same result, no second effect
                }
            }
            if ($f->taken_over_at !== null && $f->state->isOpen()) {
                throw $this->conflict('taken_over', $order, $f);
            }

            return $action($order, $f);
        });
    }

    /** @param callable(Order, OrderFulfilment): Order $action */
    private function locked(Order $order, callable $action, bool $tracked = false): Order
    {
        return DB::transaction(function () use ($order, $action, $tracked) {
            $order = Order::query()->lockForUpdate()->findOrFail($order->getKey());
            $f = OrderFulfilment::query()->where('order_id', $order->id)->lockForUpdate()->first();
            if ($f === null) {
                throw new BusinessRuleException(__($tracked ? 'fulfilment.errors.not_tracked' : 'fulfilment.errors.not_approved'), 409, errorCode: $tracked ? 'not_tracked' : 'not_approved');
            }

            return $action($order, $f);
        });
    }

    private function assertAwaiting(Order $order, OrderFulfilment $f): void
    {
        if ($f->state !== FulfilmentState::AwaitingStore) {
            throw $this->conflict($f->state === FulfilmentState::Issue ? 'issue_open' : $this->closedCode($f), $order, $f);
        }
        $this->assertPending($order, $f);
    }

    private function assertPending(Order $order, OrderFulfilment $f): void
    {
        if ($order->status !== OrderStatus::Pending) {
            throw $this->conflict('order_not_pending', $order, $f);
        }
    }

    /** Why nothing can be done any more. */
    private function closedCode(OrderFulfilment $f): string
    {
        return match ($f->state) {
            FulfilmentState::Cancelled => 'order_cancelled',
            FulfilmentState::Collected => 'already_collected',
            default => 'already_confirmed',
        };
    }

    private function conflict(string $code, Order $order, ?OrderFulfilment $f = null): BusinessRuleException
    {
        $f ??= OrderFulfilment::query()->where('order_id', $order->id)->first();

        return new BusinessRuleException(__('fulfilment.errors.'.$code), 409, errorCode: $code, current: $f !== null ? FulfilmentPresenter::conflict($order, $f) : null);
    }

    private function requiredReason(?string $reason): string
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 5) {
            throw new BusinessRuleException(__('fulfilment.errors.reason_required'), 422, errorCode: 'reason_required');
        }

        return mb_substr($reason, 0, 500);
    }

    private function authorize(Admin $admin, string $permission): void
    {
        if (! AdminPermissions::allows($admin, $permission)) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403, errorCode: 'permission_denied');
        }
    }

    /** Alerts, next deadline and live refresh of every screen that shows the order. */
    private function announce(Order $order, OrderFulfilment $f, string $kind, bool $driver = true, bool $store = true): void
    {
        $this->monitor->evaluate($f, $order);
        Realtime::admin('order.fulfilment_changed', (int) $order->id, (string) $order->order_number);
        if ($store) {
            StoreNotifier::changed($order, $f, $kind);
        }
        if ($driver) {
            DriverFulfilmentNotifier::changed($order, $f, $kind);
        }
    }
}
