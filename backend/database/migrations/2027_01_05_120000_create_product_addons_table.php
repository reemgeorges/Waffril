<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2027-01-05) — a store's library of add-ons. A product that uses
 * one has an ordinary product option linked to it, so carts, packages, orders
 * and the API keep working with option ids. Additive: existing options are
 * not linked, merged or renamed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_addons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores', 'id', 'fk_pa_store')->restrictOnDelete();
            $table->json('name');
            // Starting values of a product that begins to use the add-on.
            $table->unsignedTinyInteger('max_quantity')->default(1);
            $table->char('price_currency', 3);
            $table->decimal('price_amount', 18, 4);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        SchemaConstraints::addCheck('product_addons', 'chk_pa_price', 'price_amount >= 0');
        SchemaConstraints::addCheck('product_addons', 'chk_pa_max_quantity', 'max_quantity >= 1');

        Schema::table('product_options', function (Blueprint $table) {
            $table->foreignId('addon_id')->nullable()->after('product_id')->constrained('product_addons', 'id', 'fk_po_addon')->restrictOnDelete();
            // One option per product and add-on: adding it again brings the same option (and its prices) back.
            $table->unique(['product_id', 'addon_id'], 'uq_po_product_addon');
        });
    }

    public function down(): void
    {
        Schema::table('product_options', function (Blueprint $table) {
            $table->dropForeign('fk_po_addon');
            $table->dropUnique('uq_po_product_addon');
            $table->dropColumn('addon_id');
        });
        Schema::dropIfExists('product_addons');
    }
};
