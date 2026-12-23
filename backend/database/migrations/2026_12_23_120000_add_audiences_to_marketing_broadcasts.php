<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-23) — marketing audiences: one or more of
 * regular_customers / plus_customers / drivers (stored canonical, resolved
 * at DELIVERY time), an optional scheduled time, and the per-group counts
 * recorded when sending. Additive; older broadcasts keep recipient_type and
 * are read as before (audiences null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_broadcasts', function (Blueprint $table) {
            $table->json('audiences')->nullable()->after('recipient_type');
            $table->timestamp('scheduled_for')->nullable()->after('audiences');
            $table->json('audience_counts')->nullable()->after('scheduled_for');
            $table->unsignedInteger('skipped_already_sent_count')->default(0)->after('audience_counts');
            $table->index(['status', 'scheduled_for'], 'idx_mb_status_scheduled');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_broadcasts', function (Blueprint $table) {
            $table->dropIndex('idx_mb_status_scheduled');
            $table->dropColumn(['audiences', 'scheduled_for', 'audience_counts', 'skipped_already_sent_count']);
        });
    }
};
