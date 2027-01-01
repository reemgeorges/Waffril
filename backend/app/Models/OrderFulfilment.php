<?php

namespace App\Models;

use App\Enums\FulfilmentState;
use App\Support\Fulfilment\FulfilmentPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * WAFFRLI (2026-12-26, phase 6) — the internal fulfilment of one approved
 * order. Written only by App\Services\Fulfilment\* under the order's row
 * lock. Contains no money, no customer data and no copy of the assignment
 * (orders.driver_id is the only source of truth).
 */
class OrderFulfilment extends Model
{
    public const MODE_APP = 'app';

    public const MODE_MANUAL = 'manual';

    /** Confirmation methods. */
    public const METHOD_STORE = 'store_app';

    public const METHOD_MANUAL = 'admin_manual';

    public const METHOD_AFTER_TIMEOUT = 'admin_after_timeout';

    public const METHOD_AFTER_REJECTION = 'admin_after_rejection';

    public const METHOD_AFTER_TAKEOVER = 'admin_after_takeover';

    public const METHOD_OVERRIDE = 'admin_override';

    protected $guarded = [];

    protected $casts = [
        'state' => FulfilmentState::class,
        'revision' => 'integer',
        'packing_version' => 'integer',
        'policy' => 'array',
        'request_count' => 'integer',
        'timeout_count' => 'integer',
        'admin_intervention' => 'boolean',
        'original_prep_minutes' => 'integer',
        'estimate_changes' => 'integer',
        'collected_without_ready' => 'boolean',
        'dispatch_estimate' => 'array',
        'approved_at' => 'datetime', 'requested_at' => 'datetime', 'request_notified_at' => 'datetime', 'first_requested_at' => 'datetime', 'first_response_at' => 'datetime',
        'reminder_at' => 'datetime', 'confirmation_deadline_at' => 'datetime', 'reminded_at' => 'datetime', 'timed_out_at' => 'datetime',
        'confirmed_at' => 'datetime', 'taken_over_at' => 'datetime', 'preparation_started_at' => 'datetime', 'original_ready_at' => 'datetime',
        'current_ready_at' => 'datetime', 'overdue_notified_at' => 'datetime', 'ready_at' => 'datetime', 'first_assigned_at' => 'datetime',
        'store_en_route_at' => 'datetime', 'store_arrived_at' => 'datetime', 'pickup_authorized_at' => 'datetime', 'collected_at' => 'datetime',
        'cancelled_at' => 'datetime', 'recommended_dispatch_at' => 'datetime', 'dispatch_estimated_at' => 'datetime', 'next_due_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withTrashed();
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'approved_by_admin_id')->withTrashed();
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderFulfilmentEvent::class, 'order_id', 'order_id')->orderBy('id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(OrderIssue::class, 'order_id', 'order_id')->orderBy('id');
    }

    public function openAlerts(): HasMany
    {
        return $this->hasMany(OperationalAlert::class, 'order_id', 'order_id')->whereNull('resolved_at')->orderBy('id');
    }

    public function isAppMode(): bool
    {
        return $this->processing_mode === self::MODE_APP;
    }

    /**
     * The time a driver may count down to: only while the store itself reports readiness. Otherwise
     * (no application, or taken over by an administrator) nobody at the store answers for it.
     */
    public function driverReadyAt(): ?Carbon
    {
        return $this->isStoreManaged() ? $this->current_ready_at : null;
    }

    /** The store application may act: an application order no administrator took over. */
    public function isStoreManaged(): bool
    {
        return $this->isAppMode() && $this->taken_over_at === null;
    }

    /**
     * The expected time passed and a store with the application did not mark the order ready. A store
     * without the application never reports readiness, so its order cannot be late (driver phase 7):
     * its time is only the administrator's estimate.
     */
    public function isOverdue(?Carbon $now = null): bool
    {
        return $this->isAppMode() && $this->state === FulfilmentState::Preparing && $this->current_ready_at !== null && ($now ?? now())->gte($this->current_ready_at);
    }

    public function isPastDeadline(?Carbon $now = null): bool
    {
        return $this->state === FulfilmentState::AwaitingStore && $this->confirmation_deadline_at !== null && ($now ?? now())->gte($this->confirmation_deadline_at);
    }

    /** A threshold (minutes) as snapshotted when the order was approved. */
    public function threshold(string $key): int
    {
        return (int) ($this->policy[$key] ?? FulfilmentPolicy::current()[$key]);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('state', FulfilmentState::open());
    }
}
