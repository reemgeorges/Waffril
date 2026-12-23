<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-23) — per-store USD→SYP rate and per-item original price
 * currency. Additive and nullable: existing products keep their current
 * base-currency price (null currency = the existing path), nothing is
 * converted or rewritten. Order items snapshot how each price was made.
 *
 * Units: stores.usd_to_syp_rate is in STORED SYP units (old pounds) per
 * 1 USD, like currencies.exchange_rate; price_amount is in the stored units
 * of price_currency (USD dollars, or old SYP pounds).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->decimal('usd_to_syp_rate', 24, 12)->nullable()->after('sort_order');
        });
        Schema::table('branch_products', function (Blueprint $table) {
            $table->char('price_currency', 3)->nullable()->after('price');
            $table->decimal('price_amount', 18, 4)->nullable()->after('price_currency');
        });
        Schema::table('branch_product_options', function (Blueprint $table) {
            $table->char('price_delta_currency', 3)->nullable()->after('price_delta');
            $table->decimal('price_delta_amount', 18, 4)->nullable()->after('price_delta_currency');
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->json('price_snapshot')->nullable()->after('line_total');
        });
        Schema::table('order_item_options', function (Blueprint $table) {
            $table->json('price_snapshot')->nullable()->after('total_price_delta');
        });
    }

    public function down(): void
    {
        Schema::table('order_item_options', fn (Blueprint $table) => $table->dropColumn('price_snapshot'));
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('price_snapshot'));
        Schema::table('branch_product_options', fn (Blueprint $table) => $table->dropColumn(['price_delta_currency', 'price_delta_amount']));
        Schema::table('branch_products', fn (Blueprint $table) => $table->dropColumn(['price_currency', 'price_amount']));
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('usd_to_syp_rate'));
    }
};
