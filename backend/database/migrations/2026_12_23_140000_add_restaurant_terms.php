<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-23) — restaurant discount split (additive).
 *
 *  - stores.restaurant_discount_percent: what the restaurant gives the
 *    platform on merchandise for EVERY order (null = not configured, 0%).
 *    Customers never see it; their price and totals are unchanged.
 *  - offers.funded_by: who funds a public offer (restaurant | platform).
 *    Existing offers stay NULL = never specified: they keep the legacy
 *    effect (the restaurant is paid as if the offer did not exist, i.e. the
 *    platform absorbs it); nothing is re-assigned to restaurants.
 *  - order_items.offer_funded_by: that choice snapshotted per line.
 *  - orders.*restaurant*: an immutable snapshot taken at checkout.
 *    Existing orders keep null (never recalculated or back-filled).
 *  - order_restaurant_payments: the driver's explicit, idempotent
 *    confirmation that the restaurant was paid at pickup (one per order).
 *  - driver_cash_settlements: restaurant payments made by the driver and the
 *    reimbursements paid back to the driver, kept apart from customer cash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->decimal('restaurant_discount_percent', 5, 2)->nullable()->after('usd_to_syp_rate');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('restaurant_discount_percent', 7, 4)->nullable()->after('plus_discount_percent');
            $table->decimal('restaurant_discount_base', 18, 4)->nullable()->after('restaurant_discount_percent');
            $table->decimal('restaurant_discount_amount', 18, 4)->nullable()->after('restaurant_discount_base');
            $table->decimal('restaurant_payable_amount', 18, 4)->nullable()->after('restaurant_discount_amount');
            // Never negative: what the platform keeps from the restaurant discount.
            $table->decimal('platform_retained_discount_amount', 18, 4)->nullable()->after('restaurant_payable_amount');
            // Explicit platform cost beyond the restaurant's funding (PLUS override / fixed benefit
            // exceeding the restaurant discount, or a platform-funded offer); never negative.
            $table->decimal('platform_subsidy_amount', 18, 4)->nullable()->after('platform_retained_discount_amount');
            $table->string('platform_subsidy_reason', 40)->nullable()->after('platform_subsidy_amount');
            $table->decimal('restaurant_funded_offer_amount', 18, 4)->nullable()->after('platform_subsidy_reason');
            $table->decimal('platform_funded_offer_amount', 18, 4)->nullable()->after('restaurant_funded_offer_amount');
            $table->string('restaurant_terms_basis', 32)->nullable()->after('platform_funded_offer_amount');
        });

        Schema::table('offers', function (Blueprint $table) {
            $table->string('funded_by', 16)->nullable()->after('discount_value');
        });
        Schema::table('order_items', function (Blueprint $table) {
            // restaurant | platform | unspecified (an offer created before funding was recorded).
            $table->string('offer_funded_by', 16)->nullable()->after('offer_discount_percent');
        });

        Schema::create('order_restaurant_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders', 'id', 'fk_orp_order')->restrictOnDelete();
            $table->foreignId('driver_id')->constrained('drivers', 'id', 'fk_orp_driver')->restrictOnDelete();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_orp_store')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches', 'id', 'fk_orp_branch')->restrictOnDelete();
            $table->foreignId('currency_id')->constrained('currencies', 'id', 'fk_orp_currency')->restrictOnDelete();
            $table->decimal('amount', 18, 4);
            $table->uuid('operation_id')->nullable();
            $table->timestamp('confirmed_at');
            $table->foreignId('driver_cash_settlement_id')->nullable()->constrained('driver_cash_settlements', 'id', 'fk_orp_settlement')->nullOnDelete();
            $table->timestamps();

            $table->unique('order_id', 'uq_orp_order');
            $table->index(['driver_id', 'currency_id', 'confirmed_at'], 'idx_orp_driver_day');
        });

        Schema::table('driver_cash_settlements', function (Blueprint $table) {
            $table->decimal('restaurant_paid_amount', 18, 4)->default(0);
            $table->decimal('reimbursed_amount', 18, 4)->default(0);
        });

        SchemaConstraints::addCheck('stores', 'chk_stores_restaurant_discount', 'restaurant_discount_percent IS NULL OR (restaurant_discount_percent >= 0 AND restaurant_discount_percent <= 100)');
        SchemaConstraints::addCheck('orders', 'chk_orders_restaurant_terms', 'restaurant_payable_amount IS NULL OR (restaurant_payable_amount >= 0 AND restaurant_discount_amount >= 0 AND restaurant_discount_base >= 0 AND platform_retained_discount_amount >= 0 AND platform_subsidy_amount >= 0)');
        SchemaConstraints::addCheck('offers', 'chk_offers_funded_by', "funded_by IS NULL OR funded_by IN ('restaurant', 'platform')");
        SchemaConstraints::addCheck('order_restaurant_payments', 'chk_orp_amount', 'amount >= 0');
        SchemaConstraints::addCheck('driver_cash_settlements', 'chk_dcs_restaurant_amounts', 'restaurant_paid_amount >= 0 AND reimbursed_amount >= 0');
    }

    public function down(): void
    {
        SchemaConstraints::dropCheck('driver_cash_settlements', 'chk_dcs_restaurant_amounts');
        SchemaConstraints::dropCheck('offers', 'chk_offers_funded_by');
        SchemaConstraints::dropCheck('orders', 'chk_orders_restaurant_terms');
        SchemaConstraints::dropCheck('stores', 'chk_stores_restaurant_discount');
        Schema::table('driver_cash_settlements', fn (Blueprint $table) => $table->dropColumn(['restaurant_paid_amount', 'reimbursed_amount']));
        Schema::dropIfExists('order_restaurant_payments');
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('offer_funded_by'));
        Schema::table('offers', fn (Blueprint $table) => $table->dropColumn('funded_by'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn([
            'restaurant_discount_percent', 'restaurant_discount_base', 'restaurant_discount_amount',
            'restaurant_payable_amount', 'platform_retained_discount_amount', 'platform_subsidy_amount', 'platform_subsidy_reason',
            'restaurant_funded_offer_amount', 'platform_funded_offer_amount', 'restaurant_terms_basis',
        ]));
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('restaurant_discount_percent'));
    }
};
