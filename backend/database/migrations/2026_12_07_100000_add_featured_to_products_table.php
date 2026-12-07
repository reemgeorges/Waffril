<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-07) — backend-controlled FEATURED products. Distinct from
 * favorites (per customer), offers (discounts) and best-sellers (sales).
 * Additive and non-destructive: every existing product starts not featured.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_featured')->default(false)->after('is_active');
            $table->unsignedInteger('featured_sort_order')->nullable()->after('is_featured');
            $table->index(['is_featured', 'featured_sort_order'], 'products_featured_idx');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_featured_idx');
            $table->dropColumn(['is_featured', 'featured_sort_order']);
        });
    }
};
