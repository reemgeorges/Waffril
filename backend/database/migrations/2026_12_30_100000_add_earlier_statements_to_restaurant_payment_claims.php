<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (driver phase 7.1) — a driver whose claim was rejected can really
 * pay the same restaurant later. The claim is then opened again; what was
 * stated and decided before is kept here. Nullable column only; no existing
 * row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_payment_claims', function (Blueprint $table) {
            $table->json('earlier_statements')->nullable()->after('review_note');
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_payment_claims', function (Blueprint $table) {
            $table->dropColumn('earlier_statements');
        });
    }
};
