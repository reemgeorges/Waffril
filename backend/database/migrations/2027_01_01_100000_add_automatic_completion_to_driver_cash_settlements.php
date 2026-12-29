<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2027-01-01) — a settlement asked for by the driver. Two nullable
 * columns; existing rows keep NULL and no amount is touched.
 *
 *  - requested_at: when the driver last asked for this day to be settled;
 *  - completion: how a day without any money to hand over was closed
 *    (DriverCashSettlement::COMPLETION_*). NULL = closed by receipts, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_cash_settlements', function (Blueprint $table) {
            $table->timestamp('requested_at')->nullable()->after('settled_at');
            $table->string('completion', 32)->nullable()->after('requested_at');
        });
    }

    public function down(): void
    {
        Schema::table('driver_cash_settlements', fn (Blueprint $table) => $table->dropColumn(['requested_at', 'completion']));
    }
};
