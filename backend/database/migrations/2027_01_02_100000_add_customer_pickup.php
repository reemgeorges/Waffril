<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2027-01-02) — self-pickup: the customer collects the order from
 * the restaurant. Additive only: every existing order is a delivery and no
 * existing branch offers pickup until an administrator turns it on.
 *
 *  - order_pickups: the order's secret code and who handed it over, when;
 *  - store_settlement_entries / store_settlements: what the platform and a
 *    restaurant owe each other for orders no driver carried money for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $table) {
            $table->boolean('delivery_enabled')->default(true);
            $table->boolean('pickup_enabled')->default(false);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('fulfillment_method', 16)->default('delivery')->after('type');
            $table->index(['fulfillment_method', 'status'], 'idx_orders_fulfillment');
        });
        SchemaConstraints::addCheck('orders', 'chk_orders_fulfillment', "fulfillment_method IN ('delivery', 'pickup')");
        // No driver, no delivery money: whatever code writes a pickup order.
        SchemaConstraints::addCheck('orders', 'chk_orders_pickup', "fulfillment_method = 'delivery' OR (driver_id IS NULL AND delivery_fee = 0 AND delivery_fee_original = 0 AND free_delivery_applied = 0 AND dispatch_state IS NULL AND status IN ('pending', 'accepted', 'delivered', 'cancelled'))");

        Schema::table('order_payments', function (Blueprint $table) {
            // Cash the restaurant took at the counter (never together with a driver).
            $table->foreignId('collected_by_branch_id')->nullable()->after('collected_by_driver_id')->constrained('branches', 'id', 'fk_op_collected_branch')->restrictOnDelete();
        });
        SchemaConstraints::addCheck('order_payments', 'chk_op_one_collector', 'collected_by_driver_id IS NULL OR collected_by_branch_id IS NULL');

        Schema::create('order_pickups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique('uq_opk_order')->constrained('orders', 'id', 'fk_opk_order')->restrictOnDelete();
            // Encrypted with the application key; shown only to the order's customer.
            $table->text('code');
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->string('verification', 16)->nullable();
            $table->string('confirmed_by_type', 16)->nullable();
            $table->unsignedBigInteger('confirmed_by_id')->nullable();
            $table->string('override_reason', 500)->nullable();
            $table->timestamps();
        });
        SchemaConstraints::addCheck('order_pickups', 'chk_opk_collected', "(collected_at IS NULL AND verification IS NULL) OR (collected_at IS NOT NULL AND verification IN ('code', 'override') AND confirmed_by_type IN ('store', 'admin') AND confirmed_by_id IS NOT NULL)");
        SchemaConstraints::addCheck('order_pickups', 'chk_opk_override', "verification IS NULL OR verification <> 'override' OR (confirmed_by_type = 'admin' AND override_reason IS NOT NULL)");

        Schema::create('store_settlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_ss_store')->restrictOnDelete();
            $table->foreignId('currency_id')->constrained('currencies', 'id', 'fk_ss_currency')->restrictOnDelete();
            $table->unsignedInteger('entries_count');
            // Signed: positive = the platform paid the restaurant, negative = the restaurant paid the platform.
            $table->decimal('amount', 18, 4);
            $table->string('reference', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('idempotency_key', 80)->unique('uq_ss_key');
            $table->foreignId('settled_by_admin_id')->constrained('admins', 'id', 'fk_ss_admin')->restrictOnDelete();
            $table->timestamp('settled_at');
            $table->timestamps();
        });

        Schema::create('store_settlement_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_sse_store')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches', 'id', 'fk_sse_branch')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders', 'id', 'fk_sse_order')->restrictOnDelete();
            $table->foreignId('currency_id')->constrained('currencies', 'id', 'fk_sse_currency')->restrictOnDelete();
            $table->string('type', 16);
            $table->decimal('restaurant_payable', 18, 4)->default(0);
            $table->decimal('customer_cash', 18, 4)->default(0);
            // Signed: positive = the platform owes the restaurant, negative = the restaurant owes the platform.
            $table->decimal('amount', 18, 4);
            $table->string('note', 500)->nullable();
            $table->string('idempotency_key', 80)->unique('uq_sse_key');
            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins', 'id', 'fk_sse_admin')->restrictOnDelete();
            $table->foreignId('store_settlement_id')->nullable()->constrained('store_settlements', 'id', 'fk_sse_settlement')->restrictOnDelete();
            $table->timestamps();
            $table->index(['store_id', 'currency_id', 'store_settlement_id'], 'idx_sse_balance');
        });
        SchemaConstraints::addCheck('store_settlement_entries', 'chk_sse_type', "type IN ('pickup_sale', 'adjustment')");
        SchemaConstraints::addCheck('store_settlement_entries', 'chk_sse_sale', "type <> 'pickup_sale' OR (order_id IS NOT NULL AND restaurant_payable >= 0 AND customer_cash >= 0 AND amount = restaurant_payable - customer_cash)");
        SchemaConstraints::addCheck('store_settlement_entries', 'chk_sse_adjustment', "type <> 'adjustment' OR (amount <> 0 AND note IS NOT NULL AND created_by_admin_id IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('store_settlement_entries');
        Schema::dropIfExists('store_settlements');
        Schema::dropIfExists('order_pickups');
        SchemaConstraints::dropCheck('order_payments', 'chk_op_one_collector');
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropForeign('fk_op_collected_branch');
            $table->dropColumn('collected_by_branch_id');
        });
        SchemaConstraints::dropCheck('orders', 'chk_orders_pickup');
        SchemaConstraints::dropCheck('orders', 'chk_orders_fulfillment');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('idx_orders_fulfillment');
            $table->dropColumn('fulfillment_method');
        });
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn(['delivery_enabled', 'pickup_enabled']));
    }
};
