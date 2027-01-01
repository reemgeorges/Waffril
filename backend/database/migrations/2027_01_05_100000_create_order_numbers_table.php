<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2027-01-05) — the counter behind new order references (WF000001 …),
 * one row per number handed out: see App\Services\Order\OrderNumbers. Orders
 * keep the reference they have; nothing is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_numbers', function (Blueprint $table) {
            $table->id();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_numbers');
    }
};
