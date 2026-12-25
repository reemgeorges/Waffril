<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (driver phase 7) — a driver's statement that the restaurant was
 * paid, sent when the normal confirmation is no longer possible (the phone
 * was offline and the order was cancelled, delivered or given to another
 * driver meanwhile). It has no financial effect until an administrator
 * approves it; an approval writes the order's ONE order_restaurant_payments
 * row. New table only; nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_payment_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders', 'id', 'fk_rpc_order')->restrictOnDelete();
            $table->foreignId('driver_id')->constrained('drivers', 'id', 'fk_rpc_driver')->restrictOnDelete();
            $table->foreignId('currency_id')->constrained('currencies', 'id', 'fk_rpc_currency')->restrictOnDelete();
            $table->decimal('amount', 18, 4);
            $table->uuid('operation_id');
            // When the driver says the restaurant was paid (the phone's clock); shown to the reviewer, never used for accounting.
            $table->timestamp('paid_at')->nullable();
            $table->string('driver_note', 500)->nullable();
            // What the server knew when the claim arrived.
            $table->string('order_status', 24);
            $table->foreignId('order_driver_id')->nullable()->constrained('drivers', 'id', 'fk_rpc_order_driver')->restrictOnDelete();
            $table->string('status', 16)->default('pending');
            $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('admins', 'id', 'fk_rpc_admin')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->foreignId('order_restaurant_payment_id')->nullable()->constrained('order_restaurant_payments', 'id', 'fk_rpc_payment')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['order_id', 'driver_id'], 'uq_rpc_order_driver');
            $table->unique(['driver_id', 'operation_id'], 'uq_rpc_operation');
            $table->unique('order_restaurant_payment_id', 'uq_rpc_payment');
            $table->index(['status', 'id'], 'idx_rpc_status');
        });
        SchemaConstraints::addCheck('restaurant_payment_claims', 'chk_rpc_amount', 'amount >= 0');
        SchemaConstraints::addCheck('restaurant_payment_claims', 'chk_rpc_status', "status IN ('pending', 'approved', 'rejected')");
        SchemaConstraints::addCheck('restaurant_payment_claims', 'chk_rpc_approved_payment', "(status = 'approved') = (order_restaurant_payment_id IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_payment_claims');
    }
};
