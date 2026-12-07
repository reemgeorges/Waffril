<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-07) — an EXISTING customer an authorised admin allows to
 * test the app with the demo catalogue while testing mode is on. Additive:
 * nobody is a test account until an admin marks them; no customer is created.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_test_account')->default(false);
            $table->unsignedBigInteger('test_authorized_by_admin_id')->nullable();
            $table->timestamp('test_authorized_at')->nullable();
            $table->index('is_test_account', 'users_test_account_idx');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_test_account_idx');
            $table->dropColumn(['is_test_account', 'test_authorized_by_admin_id', 'test_authorized_at']);
        });
    }
};
