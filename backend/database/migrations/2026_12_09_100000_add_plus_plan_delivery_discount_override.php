<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plus_plans', function (Blueprint $table) {
            // NULL inherits the platform default; 0 means no delivery discount.
            $table->unsignedSmallInteger('delivery_discount_percent_override')->nullable()->after('free_deliveries_override');
        });
    }

    public function down(): void
    {
        Schema::table('plus_plans', function (Blueprint $table) {
            $table->dropColumn('delivery_discount_percent_override');
        });
    }
};
