<?php

use App\Support\Database\SchemaConstraints;
use Illuminate\Database\Migrations\Migration;

/**
 * WAFFRLI (2026-12-24, phase 5) — the privacy policy becomes an admin-managed
 * content page (like the terms): the allowed keys grow from ('terms') to
 * ('terms', 'privacy'). No row is created: the owner writes and publishes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        SchemaConstraints::dropCheck('content_pages', 'chk_content_pages_key');
        SchemaConstraints::addCheck('content_pages', 'chk_content_pages_key', "`key` IN ('terms', 'privacy')");
    }

    public function down(): void
    {
        SchemaConstraints::dropCheck('content_pages', 'chk_content_pages_key');
        SchemaConstraints::addCheck('content_pages', 'chk_content_pages_key', "`key` IN ('terms')");
    }
};
