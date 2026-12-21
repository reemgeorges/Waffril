<?php

namespace Tests\Feature\Admin;

use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\PlatformSettingsPage;
use App\Models\Setting;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Settings\PlatformSettings;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * 2026-12-20 — several support numbers in Platform Settings: add, edit,
 * remove, enable/disable, order, optional label, WhatsApp flag; the public
 * support endpoint lists the active ones and keeps the legacy fields.
 */
class SupportPhonesSettingsTest extends AdminPanelTestCase
{
    protected function phones(array $rows): void
    {
        app(PlatformSettingsService::class)->save(['support.phones' => $rows], $this->superAdmin());
        PlatformSettings::forgetMemo();
    }

    public function test_numbers_are_normalized_ordered_and_only_active_ones_are_public(): void
    {
        $this->phones([
            ['phone' => '0944111222', 'label' => ['ar' => 'المبيعات', 'en' => 'Sales'], 'whatsapp' => true, 'active' => true],
            ['phone' => '011 222 3333', 'label' => null, 'whatsapp' => false, 'active' => true],
            ['phone' => '+963955000111', 'label' => ['ar' => 'مغلق', 'en' => null], 'whatsapp' => true, 'active' => false],
        ]);

        $stored = PlatformSettings::get('support.phones');
        $this->assertSame(['+963944111222', '+963112223333', '+963955000111'], array_column($stored, 'phone'));

        $this->withHeaders(['Accept-Language' => 'en'])->getJson('/api/v1/customer/auth/support')->assertOk()
            ->assertJsonCount(2, 'data.support_phones')
            ->assertJsonPath('data.support_phones.0.phone', '+963944111222')
            ->assertJsonPath('data.support_phones.0.label', 'Sales')
            ->assertJsonPath('data.support_phones.0.is_whatsapp', true)
            ->assertJsonPath('data.support_phones.0.whatsapp_url', 'https://wa.me/963944111222')
            ->assertJsonPath('data.support_phones.1.label', null)
            ->assertJsonPath('data.support_phones.1.whatsapp_url', null)
            // Legacy single fields fall back to the list when not set on their own.
            ->assertJsonPath('data.support_phone', '+963944111222')
            ->assertJsonPath('data.support_whatsapp', '+963944111222');

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson('/api/v1/customer/auth/support')
            ->assertJsonPath('data.support_phones.0.label', 'المبيعات');

        // Reorder + remove.
        $this->phones([['phone' => '+963112223333', 'active' => true], ['phone' => '+963944111222', 'whatsapp' => true]]);
        $this->getJson('/api/v1/customer/auth/support')->assertJsonPath('data.support_phones.0.phone', '+963112223333')
            ->assertJsonCount(2, 'data.support_phones');
        $this->phones([]);
        $this->assertNull(Setting::query()->where('key', 'support.phones')->value('value'));
        $this->getJson('/api/v1/customer/auth/support')->assertJsonPath('data.support_phones', []);
    }

    public function test_the_legacy_fields_win_when_set_and_other_settings_are_kept(): void
    {
        app(PlatformSettingsService::class)->save(['support.phone' => '+963911111111', 'support.email' => 'help@waffrli.example'], $this->superAdmin());
        $this->phones([['phone' => '0944111222', 'whatsapp' => true]]);
        $this->getJson('/api/v1/customer/auth/support')
            ->assertJsonPath('data.support_phone', '+963911111111')
            ->assertJsonPath('data.support_email', 'help@waffrli.example')
            ->assertJsonPath('data.support_whatsapp', '+963944111222');
    }

    public function test_invalid_or_duplicate_numbers_are_refused(): void
    {
        foreach ([[['phone' => 'abc']], [['phone' => '+963944111222'], ['phone' => '0944111222']]] as $rows) {
            try {
                $this->phones($rows);
                $this->fail('Refused list was saved.');
            } catch (BusinessRuleException) {
                $this->assertNull(Setting::query()->where('key', 'support.phones')->value('value'));
            }
        }
    }

    public function test_the_settings_page_edits_the_list(): void
    {
        $this->actingAsAdmin($this->employee(['settings.manage']));
        Livewire::test(PlatformSettingsPage::class)
            ->fillForm(['support__phones' => [
                ['phone' => '0933123456', 'label' => ['ar' => 'الدعم', 'en' => 'Support'], 'whatsapp' => true, 'active' => true],
                ['phone' => '+963112223333', 'label' => ['ar' => null, 'en' => null], 'whatsapp' => false, 'active' => false],
            ]])->call('save')->assertHasNoFormErrors();
        PlatformSettings::forgetMemo();
        $this->assertSame(['+963933123456', '+963112223333'], array_column(PlatformSettings::get('support.phones'), 'phone'));
        $this->assertFalse(PlatformSettings::get('support.phones')[1]['active']);

        Livewire::test(PlatformSettingsPage::class)
            ->fillForm(['support__phones' => [['phone' => 'not-a-phone', 'whatsapp' => false, 'active' => true]]])
            ->call('save')->assertHasFormErrors();
    }

    public function test_the_migration_copies_the_existing_support_numbers_once(): void
    {
        DB::table('settings')->insert([
            ['key' => 'support.phone', 'value' => json_encode('+963911111111'), 'is_monetary' => false, 'created_at' => now(), 'updated_at' => now()],
            ['key' => 'support.whatsapp', 'value' => json_encode('+963944000000'), 'is_monetary' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $migration = require database_path('migrations/2026_12_20_120000_copy_support_phone_into_support_phones.php');
        $migration->up();
        $migration->up(); // idempotent
        PlatformSettings::forgetMemo();

        // assertEquals: MySQL stores JSON object keys in its own order.
        $this->assertEquals([
            ['phone' => '+963911111111', 'label' => null, 'whatsapp' => false, 'active' => true],
            ['phone' => '+963944000000', 'label' => null, 'whatsapp' => true, 'active' => true],
        ], PlatformSettings::get('support.phones'));
        $this->assertSame('+963911111111', PlatformSettings::get('support.phone'), 'Legacy value untouched.');
    }
}
