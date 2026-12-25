<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (driver phase 7.1) — "did the previous driver already pay the
 * restaurant?" An open row stops the next driver's payment until the
 * operations team has the answer. Only new objects: existing rows and
 * amounts are not touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_payment_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders', 'id', 'fk_rpk_order')->restrictOnDelete();
            // The driver the order was taken from.
            $table->foreignId('driver_id')->constrained('drivers', 'id', 'fk_rpk_driver')->restrictOnDelete();
            $table->string('status', 16)->default('open');
            $table->timestamp('opened_at')->nullable();
            $table->foreignId('opened_by_admin_id')->nullable()->constrained('admins', 'id', 'fk_rpk_opened_by')->restrictOnDelete();
            $table->timestamp('cleared_at')->nullable();
            $table->foreignId('cleared_by_admin_id')->nullable()->constrained('admins', 'id', 'fk_rpk_cleared_by')->restrictOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'driver_id'], 'uq_rpk_order_driver');
        });
        SchemaConstraints::addCheck('restaurant_payment_checks', 'chk_rpk_status', "status IN ('open', 'cleared', 'claimed')");

        Schema::table('restaurant_payment_claims', function (Blueprint $table) {
            // Set when the operations team stated the payment for the driver (it still needs a decision).
            $table->foreignId('submitted_by_admin_id')->nullable()->after('driver_note')->constrained('admins', 'id', 'fk_rpc_submitted_by')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_payment_claims', function (Blueprint $table) {
            $table->dropForeign('fk_rpc_submitted_by');
            $table->dropColumn('submitted_by_admin_id');
        });
        Schema::dropIfExists('restaurant_payment_checks');
    }
};
