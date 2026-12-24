<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-26, phase 6) — Store Application: activation flags, store
 * accounts and their branch scope, the third app's version policy rows and
 * the `store` actor of order status histories.
 *
 * Additive only. Every existing store and branch stays on the manual
 * workflow (both flags default to false); no account is created.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            // Master switch: while false, every branch of the store is processed manually.
            $table->boolean('store_app_enabled')->default(false);
            // Inherited by its branches (null = the platform default).
            $table->unsignedSmallInteger('default_preparation_minutes')->nullable();
        });
        Schema::table('branches', function (Blueprint $table) {
            // Used only while the store's master switch is on.
            $table->boolean('store_app_enabled')->default(false);
            $table->unsignedSmallInteger('default_preparation_minutes')->nullable();
        });

        Schema::create('store_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_store_accounts_store')->restrictOnDelete();
            $table->string('username', 40)->unique('uq_store_accounts_username');
            $table->string('name', 120);
            $table->string('role', 16);
            $table->string('password');
            $table->boolean('must_change_password')->default(true);
            $table->timestamp('password_changed_at')->nullable();
            // When temporary credentials were last generated (the PDF itself is never stored).
            $table->timestamp('credentials_issued_at')->nullable();
            // true: every present and future branch of the store; false: store_account_branches.
            $table->boolean('all_branches')->default(false);
            // null = every store permission; otherwise a subset (App\Support\StoreApp\StorePermissions).
            $table->json('permissions')->nullable();
            $table->json('notification_preferences')->nullable();
            $table->char('language', 2)->default('ar');
            $table->boolean('is_active')->default(true);
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspended_reason', 500)->nullable();
            // Idempotency key of the provisioning request (a retry never creates a second account).
            $table->string('provision_key', 64)->nullable()->unique('uq_store_accounts_provision');
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins', 'id', 'fk_store_accounts_admin')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['store_id', 'is_active'], 'idx_store_accounts_store');
        });
        SchemaConstraints::addCheck('store_accounts', 'chk_store_accounts_role', "role IN ('manager', 'employee')");

        Schema::create('store_account_branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_account_id')->constrained('store_accounts', 'id', 'fk_sab_account')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches', 'id', 'fk_sab_branch')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['store_account_id', 'branch_id'], 'uq_sab_account_branch');
            $table->index('branch_id', 'idx_sab_branch');
        });

        // Temporary pauses of new orders. An open row with source `store` is the only closure a
        // store employee may lift; an administrator's closure never has one.
        Schema::create('branch_pauses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained('branches', 'id', 'fk_branch_pauses_branch')->cascadeOnDelete();
            $table->unsignedBigInteger('open_branch_marker')->nullable()->unique('uq_branch_pauses_open');
            $table->foreignId('store_account_id')->nullable()->constrained('store_accounts', 'id', 'fk_branch_pauses_account')->nullOnDelete();
            $table->string('reason', 32);
            $table->string('note', 300)->nullable();
            $table->timestamp('started_at');
            // null = until someone resumes.
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            // store | admin | system (automatic resume)
            $table->string('ended_by_type', 16)->nullable();
            $table->unsignedBigInteger('ended_by_id')->nullable();
            $table->timestamps();

            $table->index(['open_branch_marker', 'ends_at'], 'idx_branch_pauses_due');
            $table->index(['branch_id', 'started_at'], 'idx_branch_pauses_branch');
        });

        $now = now();
        foreach (['android', 'ios'] as $platform) {
            if (! DB::table('app_versions')->where('app_type', 'store')->where('platform', $platform)->exists()) {
                DB::table('app_versions')->insert([
                    'app_type' => 'store', 'platform' => $platform, 'is_enabled' => false,
                    'update_mode' => 'optional', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        SchemaConstraints::dropCheck('order_status_histories', 'chk_osh_actor');
        SchemaConstraints::addCheck('order_status_histories', 'chk_osh_actor', "actor_type IN ('customer', 'admin', 'driver', 'system', 'store')");
    }

    /**
     * Rollback removes the new tables and columns only. It refuses while a
     * store has confirmed an order (its history rows would violate the old
     * constraint and must not be rewritten).
     */
    public function down(): void
    {
        if (DB::table('order_status_histories')->where('actor_type', 'store')->exists()) {
            throw new RuntimeException('Orders were confirmed through the Store Application; restore a backup instead of rolling this migration back.');
        }
        SchemaConstraints::dropCheck('order_status_histories', 'chk_osh_actor');
        SchemaConstraints::addCheck('order_status_histories', 'chk_osh_actor', "actor_type IN ('customer', 'admin', 'driver', 'system')");

        DB::table('app_versions')->where('app_type', 'store')->delete();
        Schema::dropIfExists('branch_pauses');
        Schema::dropIfExists('store_account_branches');
        Schema::dropIfExists('store_accounts');
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['store_app_enabled', 'default_preparation_minutes']));
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn(['store_app_enabled', 'default_preparation_minutes']));
    }
};
