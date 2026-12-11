<?php

use App\Services\Plus\StorePlusDiscounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI PLUS (2026-12-11): store PLUS percentages now live in the plan's
 * plus_store_discounts row (the single source of truth). Copies the old
 * stores.plus_discount_percent values that have no plan row yet. Idempotent
 * and additive: existing plan rows are never changed, nothing is deleted, no
 * plan is created, no discount is invented. The legacy column is kept as history.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('plus_plans') || ! Schema::hasTable('plus_store_discounts') || ! Schema::hasColumn('stores', 'plus_discount_percent')) {
            return;
        }
        app(StorePlusDiscounts::class)->reconcileLegacy();
    }

    public function down(): void
    {
        // Nothing to undo: the copied rows are valid plan rows and the legacy column is untouched.
    }
};
