<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2027-01-04) — the packing marks a restaurant's devices share.
 * Additive only; no backfill: an existing order simply has no marks.
 *
 * A row means "packed"; removing a mark deletes it. `component_index` is the
 * position in the package snapshot, or -1 for an ordinary product: NULLs are
 * all different in a unique index, so NULL could be stored twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_packed_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders', 'id', 'fk_opl_order')->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items', 'id', 'fk_opl_item')->cascadeOnDelete();
            $table->smallInteger('component_index')->default(-1);
            $table->foreignId('packed_by')->nullable()->constrained('store_accounts', 'id', 'fk_opl_account')->nullOnDelete();
            $table->timestamp('packed_at');

            $table->unique(['order_id', 'order_item_id', 'component_index'], 'uq_opl_line');
        });
        SchemaConstraints::addCheck('order_packed_lines', 'chk_opl_index', 'component_index >= -1');

        Schema::table('order_fulfilments', function (Blueprint $table) {
            // Counts changes of the marks only; `revision` counts the operational ones.
            $table->unsignedInteger('packing_version')->default(0);
        });
    }

    /** Drops the marks only: orders and their preparation stay as they are. */
    public function down(): void
    {
        Schema::table('order_fulfilments', fn (Blueprint $table) => $table->dropColumn('packing_version'));
        Schema::dropIfExists('order_packed_lines');
    }
};
