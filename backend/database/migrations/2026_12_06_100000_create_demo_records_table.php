<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-06) — registry of DEMO records added next to real data
 * (the Hama demo data seeded onto the real catalogue).
 *
 * Additive only: one new table, no change to existing tables. Each row
 * names one record the demo seeder created (or one real value it changed,
 * with the original value kept in `original`), so that
 * `php artisan waffrli:demo-data purge` removes exactly that and restores
 * exactly what was changed — never anything else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_records', function (Blueprint $table) {
            $table->id();
            // Deterministic key of the demo record (e.g. "product:hama-x-n123:shawarma"): re-runs find it.
            $table->string('demo_key', 191)->unique();
            $table->string('model_type', 120);
            $table->unsignedBigInteger('model_id');
            // created = the demo seeder created the row; changed = it changed a real row (original values kept).
            $table->string('action', 16)->default('created');
            $table->json('original')->nullable();
            $table->timestamps();

            $table->index(['model_type', 'model_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_records');
    }
};
