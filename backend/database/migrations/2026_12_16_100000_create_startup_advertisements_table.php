<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-16) — startup advertisement shown once per app launch.
 * Additive only: one new table. The destination is a store or a product
 * (destination_type + destination_id, checked by the admin form and again
 * when the customer API resolves it); the customer API resolves a branch in
 * the customer's city at request time, so no branch is stored here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('startup_advertisements', function (Blueprint $table) {
            $table->id();
            $table->string('image', 255);
            $table->string('destination_type', 16);
            $table->unsignedBigInteger('destination_id');
            $table->boolean('is_active')->default(false);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            // Smaller first; id breaks ties.
            $table->unsignedInteger('priority')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'priority', 'id'], 'idx_startup_ad_order');
            $table->index(['starts_at', 'ends_at'], 'idx_startup_ad_window');
            $table->index(['destination_type', 'destination_id'], 'idx_startup_ad_destination');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('startup_advertisements');
    }
};
