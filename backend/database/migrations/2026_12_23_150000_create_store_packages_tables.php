<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-23) — store packages (bundles).
 *
 * A package belongs to one store and contains that store's products (with a
 * fixed option configuration and quantity; some may be marked free). It is
 * sold at its own price (original currency USD × store rate, or SYP), per
 * branch with availability and an optional stock. Packages never nest.
 *
 * Orders: a package is ONE order item (product_id null, store_package_id
 * set) with an immutable snapshot of its contents. order_items.product_id
 * becomes nullable for that (existing rows unchanged).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_sp_store')->restrictOnDelete();
            $table->json('name');
            $table->json('description')->nullable();
            $table->string('image')->nullable();
            $table->char('price_currency', 3);
            $table->decimal('price_amount', 18, 4);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['store_id', 'is_active'], 'idx_sp_store_active');
        });

        Schema::create('store_package_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_package_id')->constrained('store_packages', 'id', 'fk_spi_package')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'fk_spi_product')->restrictOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->boolean('is_free')->default(false);
            // product_option_id => quantity (a fixed configuration chosen by the admin).
            $table->json('options')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('store_package_branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_package_id')->constrained('store_packages', 'id', 'fk_spb_package')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches', 'id', 'fk_spb_branch')->cascadeOnDelete();
            $table->boolean('is_available')->default(true);
            // null = not tracked (unlimited); otherwise units left, deducted at checkout and restored on cancellation.
            $table->unsignedInteger('stock_quantity')->nullable();
            $table->timestamps();

            $table->unique(['store_package_id', 'branch_id'], 'uq_spb_package_branch');
        });

        Schema::create('cart_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained('carts', 'id', 'fk_cart_packages_cart')->cascadeOnDelete();
            $table->foreignId('store_package_id')->constrained('store_packages', 'id', 'fk_cart_packages_package')->cascadeOnDelete();
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['cart_id', 'store_package_id'], 'uq_cart_packages_line');
        });

        Schema::withoutForeignKeyConstraints(function () {
            Schema::table('order_items', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable()->change();
            });
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('store_package_id')->nullable()->after('branch_product_id')
                // RESTRICT like order_items.product_id: history is protected (packages are only soft-deleted),
                // and MySQL forbids a CHECK on a column whose foreign key has a referential action.
                ->constrained('store_packages', 'id', 'fk_order_items_package')->restrictOnDelete();
            $table->json('package_snapshot')->nullable()->after('price_snapshot');
            $table->unsignedInteger('package_stock_deducted')->default(0)->after('package_snapshot');
            $table->timestamp('package_stock_released_at')->nullable()->after('package_stock_deducted');
        });

        SchemaConstraints::addCheck('store_packages', 'chk_sp_price', "price_amount >= 0 AND price_currency IN ('USD', 'SYP')");
        SchemaConstraints::addCheck('store_package_items', 'chk_spi_quantity', 'quantity BETWEEN 1 AND 99');
        SchemaConstraints::addCheck('cart_packages', 'chk_cart_packages_quantity', 'quantity BETWEEN 1 AND 99');
        SchemaConstraints::addCheck('order_items', 'chk_order_items_line_kind', 'product_id IS NOT NULL OR store_package_id IS NOT NULL OR package_snapshot IS NOT NULL');
    }

    public function down(): void
    {
        SchemaConstraints::dropCheck('order_items', 'chk_order_items_line_kind');
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropForeign('fk_order_items_package');
            $table->dropColumn(['store_package_id', 'package_snapshot', 'package_stock_deducted', 'package_stock_released_at']);
        });
        // product_id stays nullable on rollback when package lines exist (never deletes order history).
        Schema::dropIfExists('cart_packages');
        Schema::dropIfExists('store_package_branches');
        Schema::dropIfExists('store_package_items');
        Schema::dropIfExists('store_packages');
    }
};
