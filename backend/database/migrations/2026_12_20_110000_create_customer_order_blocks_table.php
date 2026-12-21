<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-20) — customers blocked from placing orders. Additive:
 * one new table. A block targets a canonical phone (+9639XXXXXXXX), with
 * or without an account, so deleting and re-creating the account does not
 * escape it. A row is never deleted: unblocking stamps unblocked_at, so
 * the table is also the history. A phone has at most one active block
 * (unblocked_at IS NULL), enforced by the service under a lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_order_blocks', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500);
            $table->foreignId('blocked_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamp('blocked_at');
            $table->timestamp('unblocked_at')->nullable();
            $table->foreignId('unblocked_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->string('unblock_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['phone', 'unblocked_at'], 'idx_order_block_phone');
            $table->index(['user_id', 'unblocked_at'], 'idx_order_block_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_order_blocks');
    }
};
