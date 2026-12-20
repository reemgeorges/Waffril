<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WAFFRLI (2026-12-20) — seeds the new multi-number setting `support.phones`
 * from the existing single support phone / WhatsApp, so nothing disappears
 * for customers. Additive: it only INSERTS `support.phones` when it does
 * not exist yet; the legacy `support.phone` / `support.whatsapp` rows are
 * left untouched (the API keeps returning them). down() removes only a
 * list this migration created and nobody edited since.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('settings') || DB::table('settings')->where('key', 'support.phones')->exists()) {
            return;
        }
        $read = function (string $key): ?string {
            $raw = DB::table('settings')->where('key', $key)->value('value');
            $value = $raw === null ? null : json_decode((string) $raw, true);

            return is_string($value) && preg_match('/^\+[1-9]\d{6,14}$/', $value) ? $value : null;
        };
        $phone = $read('support.phone');
        $whatsapp = $read('support.whatsapp');

        $rows = [];
        if ($phone !== null) {
            $rows[] = ['phone' => $phone, 'label' => null, 'whatsapp' => $phone === $whatsapp, 'active' => true];
        }
        if ($whatsapp !== null && $whatsapp !== $phone) {
            $rows[] = ['phone' => $whatsapp, 'label' => null, 'whatsapp' => true, 'active' => true];
        }
        if ($rows === []) {
            return;
        }

        DB::table('settings')->insert([
            'key' => 'support.phones',
            'value' => json_encode($rows),
            'is_monetary' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'support.phones')->whereNull('updated_by_admin_id')->whereColumn('created_at', 'updated_at')->delete();
    }
};
