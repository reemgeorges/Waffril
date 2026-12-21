<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-20) — mobile app version policy, one row per app and
 * platform (customer/driver × android/ios). Additive: a new table and its
 * four rows, all DISABLED and empty, so every installed version stays
 * "up_to_date" until an admin configures and enables a policy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_versions', function (Blueprint $table) {
            $table->id();
            $table->string('app_type', 16);
            $table->string('platform', 16);
            $table->boolean('is_enabled')->default(false);
            $table->string('latest_version', 32)->nullable();
            $table->unsignedInteger('latest_build')->nullable();
            $table->string('min_supported_version', 32)->nullable();
            $table->unsignedInteger('min_supported_build')->nullable();
            // optional: below latest the update is offered; mandatory: below latest it is required.
            $table->string('update_mode', 16)->default('optional');
            $table->string('store_url', 500)->nullable();
            $table->json('message')->nullable();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();

            $table->unique(['app_type', 'platform'], 'uq_app_versions_app_platform');
        });

        $now = now();
        foreach (['customer', 'driver'] as $app) {
            foreach (['android', 'ios'] as $platform) {
                DB::table('app_versions')->insert([
                    'app_type' => $app, 'platform' => $platform, 'is_enabled' => false,
                    'update_mode' => 'optional', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_versions');
    }
};
