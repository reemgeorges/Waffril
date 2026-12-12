<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * WAFFRLI (2026-12-13), stage 2 (contract) of the live-only change.
 *
 * Stage 1 (2026_12_12_100000) stopped every read and write of these and
 * cleared the flags. This drops what nothing uses any more:
 * - users.is_test_account / test_authorized_by_admin_id / test_authorized_at
 *   and their index;
 * - the demo_records registry (bookkeeping rows only: the records it named
 *   are ordinary live rows and are NOT touched);
 * - the testing.manage permission and its role/user grants.
 *
 * No customer, order, payment, wallet or catalogue row is changed. down()
 * restores the empty structure (not the old flags, which were already cleared).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'is_test_account')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex('users_test_account_idx');
                $table->dropColumn(['is_test_account', 'test_authorized_by_admin_id', 'test_authorized_at']);
            });
        }

        Schema::dropIfExists('demo_records');

        $tables = config('permission.table_names');
        if (is_array($tables) && Schema::hasTable($tables['permissions'] ?? 'permissions')) {
            $ids = DB::table($tables['permissions'])->where('name', 'testing.manage')->pluck('id');
            if ($ids->isNotEmpty()) {
                DB::table($tables['role_has_permissions'])->whereIn('permission_id', $ids)->delete();
                DB::table($tables['model_has_permissions'])->whereIn('permission_id', $ids)->delete();
                DB::table($tables['permissions'])->whereIn('id', $ids)->delete();
            }
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'is_test_account')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_test_account')->default(false);
                $table->unsignedBigInteger('test_authorized_by_admin_id')->nullable();
                $table->timestamp('test_authorized_at')->nullable();
                $table->index('is_test_account', 'users_test_account_idx');
            });
        }

        if (! Schema::hasTable('demo_records')) {
            Schema::create('demo_records', function (Blueprint $table) {
                $table->id();
                $table->string('demo_key', 191)->unique();
                $table->string('model_type', 120);
                $table->unsignedBigInteger('model_id');
                $table->string('action', 16)->default('created');
                $table->json('original')->nullable();
                $table->timestamps();
                $table->index(['model_type', 'model_id']);
            });
        }
    }
};
