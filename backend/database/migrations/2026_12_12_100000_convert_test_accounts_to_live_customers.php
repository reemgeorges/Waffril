<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-12) — ONE LIVE ENVIRONMENT, stage 1 of 2 (expand/contract).
 *
 * The application no longer reads any test-account or testing-mode state.
 * This migration only turns the old classification off in the data, so the
 * containers still running the PREVIOUS code during the deployment window
 * (migrations run before the containers are replaced) also treat every
 * customer as an ordinary customer:
 *  - users.is_test_account = false and the authorisation trail cleared;
 *  - the platform settings `testing.mode_enabled` and
 *    `testing.bypass_branch_availability` removed (the old code reads them as off).
 *
 * Nothing else changes: no row is deleted except those two settings, IDs,
 * relationships, account statuses, orders, payments, wallets and PLUS records
 * stay exactly as they are (historical DEMO-… order numbers included).
 * Columns, the demo_records table and the retired permission are dropped by the
 * stage-2 migration in a later release, once no running code references them.
 *
 * down(): intentionally a no-op — the retired classification is not restored.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'is_test_account')) {
            $updates = ['is_test_account' => false];
            foreach (['test_authorized_at', 'test_authorized_by_admin_id'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $updates[$column] = null;
                }
            }
            DB::table('users')
                ->where(fn ($q) => $q->where('is_test_account', true)->orWhereNotNull('test_authorized_at'))
                ->update($updates);
        }

        if (Schema::hasTable('settings')) {
            DB::table('settings')->whereIn('key', ['testing.mode_enabled', 'testing.bypass_branch_availability'])->delete();
        }
    }

    public function down(): void
    {
        // The retired test-account classification is not restored.
    }
};
