<?php

namespace App\Services\Plus;

use App\Exceptions\BusinessRuleException;
use App\Models\PlusPlan;
use App\Models\PlusStoreDiscount;
use App\Models\Store;
use App\Services\Audit\AdminAudit;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI PLUS (2026-12-11) — the ONE source of truth for "this store gives
 * PLUS members X %": the plan's `plus_store_discounts` row (unique per plan
 * and store, `uq_psd_plan_store`). Store Management and PLUS Management both
 * read and write it; `stores.plus_discount_percent` is no longer used (kept
 * only as history, copied once by the reconciliation).
 *
 * Registered as a scoped singleton: the store → percent map is read once per
 * request / job and dropped on every write, so a long-lived worker never
 * serves a stale value.
 */
class StorePlusDiscounts
{
    /** @var array<int, string>|null store_id => percent (active, percent-type plan rows) */
    protected ?array $map = null;

    protected bool $planResolved = false;

    protected ?PlusPlan $plan = null;

    /** The plan store discounts belong to, resolved dynamically (never by id). */
    public function plan(): ?PlusPlan
    {
        // A missing plan is never memoised: it may be created or activated a moment later.
        if (! $this->planResolved) {
            $this->plan = PlusPlan::query()->where('code', PlusPlan::DEFAULT_CODE)->where('is_active', true)->first()
                ?? PlusPlan::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->first();
            $this->planResolved = $this->plan !== null;
        }

        return $this->plan;
    }

    public function flush(): void
    {
        $this->map = null;
        $this->planResolved = false;
        $this->plan = null;
    }

    /** The store's PLUS percentage ("5", "12.5") or null when it has none. */
    public function percentFor(int $storeId): ?string
    {
        if ($this->map === null) {
            $plan = $this->plan();
            if (! $plan) {
                return null;
            }
            $this->map = PlusStoreDiscount::query()
                ->where('plus_plan_id', $plan->id)->whereNull('plus_membership_id')
                ->where('is_active', true)->where('is_excluded', false)->where('discount_type', 'percent')
                ->pluck('discount_value', 'store_id')
                ->map(fn ($value) => self::clean((string) $value))->filter(fn ($v) => (float) $v > 0)->all();
        }

        return $this->map[$storeId] ?? null;
    }

    /**
     * Sets (or turns off) the store's percentage on the plan. Idempotent: the
     * plan/store row is updated in place, never duplicated; a value of 0
     * switches the existing row off and keeps it (limits stay for re-enabling).
     */
    public function set(Store $store, string|int|float|null $percent): void
    {
        $value = BigDecimal::of((string) ($percent === null || $percent === '' ? 0 : $percent));
        if ($value->isLessThan(0) || $value->isGreaterThan(100)) {
            throw new BusinessRuleException(__('admin.errors.invalid_discount'), 422);
        }
        $enabled = $value->isGreaterThan(0);

        DB::transaction(function () use ($store, $value, $enabled) {
            $plan = $this->plan();
            if (! $plan) {
                if ($enabled) {
                    throw new BusinessRuleException(__('admin.errors.no_active_plus_plan'), 422);
                }

                return;
            }
            $row = $this->lockRow($plan, $store);
            if (! $row && ! $enabled) {
                return;
            }
            $before = $row ? ['percent' => $row->discount_type === 'percent' ? self::clean((string) $row->discount_value) : null, 'active' => (bool) $row->is_active] : null;

            $attributes = ['discount_type' => 'percent', 'discount_value' => $value->toScale(4)->__toString(), 'is_active' => $enabled, 'is_excluded' => false];
            if ($row) {
                $row->forceFill($enabled ? $attributes : ['is_active' => false])->save();
            } else {
                try {
                    PlusStoreDiscount::query()->create(['plus_plan_id' => $plan->id, 'store_id' => $store->id, 'plus_membership_id' => null] + $attributes);
                } catch (QueryException) {
                    // A concurrent writer created it first (uq_psd_plan_store): update that row.
                    $this->lockRow($plan, $store)?->forceFill($attributes)->save();
                }
            }
            AdminAudit::log('plus.store_discount_set', $store, ['plan_id' => $plan->id, 'before' => $before, 'percent' => $enabled ? self::clean($value->__toString()) : null]);
        });
        $this->flush();
    }

    /**
     * Copies stores.plus_discount_percent (the pre-2026-12-11 storage) into the
     * plan rows. Idempotent: never overwrites an existing plan/store row, never
     * duplicates, never invents a discount, never creates a plan.
     *
     * @return array{created: int, kept: int, skipped_no_plan: int}
     */
    public function reconcileLegacy(): array
    {
        $result = ['created' => 0, 'kept' => 0, 'skipped_no_plan' => 0];
        $plan = $this->plan();
        $legacy = DB::table('stores')->where('plus_discount_percent', '>', 0)->whereNull('deleted_at')->get(['id', 'plus_discount_percent']);
        if (! $plan) {
            $result['skipped_no_plan'] = $legacy->count();

            return $result;
        }
        foreach ($legacy as $store) {
            DB::transaction(function () use ($plan, $store, &$result) {
                $exists = PlusStoreDiscount::query()->where('plus_plan_id', $plan->id)->where('store_id', $store->id)->lockForUpdate()->exists();
                if ($exists) {
                    $result['kept']++;

                    return;
                }
                PlusStoreDiscount::query()->create([
                    'plus_plan_id' => $plan->id, 'store_id' => $store->id, 'is_excluded' => false, 'discount_type' => 'percent',
                    'discount_value' => (string) $store->plus_discount_percent, 'is_active' => true, 'note' => 'Reconciled from the store PLUS percentage',
                ]);
                $result['created']++;
            });
        }
        $this->flush();

        return $result;
    }

    protected function lockRow(PlusPlan $plan, Store $store): ?PlusStoreDiscount
    {
        return PlusStoreDiscount::query()->where('plus_plan_id', $plan->id)->where('store_id', $store->id)->lockForUpdate()->first();
    }

    public static function clean(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
