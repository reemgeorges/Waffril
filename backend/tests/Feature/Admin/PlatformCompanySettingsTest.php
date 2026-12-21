<?php

namespace Tests\Feature\Admin;

use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\PlatformSettingsPage;
use App\Models\Setting;
use App\Services\Platform\PlatformSettingsService;
use App\Support\Settings\PlatformSettings;
use Livewire\Livewire;

/**
 * WAFFRLI (2026-12-17) — support email, head office location and commercial
 * registration details: saved, edited, cleared and served publicly.
 */
class PlatformCompanySettingsTest extends AdminPanelTestCase
{
    public function test_the_three_fields_save_edit_clear_and_keep_other_settings(): void
    {
        $this->actingAsAdmin($this->employee(['settings.manage']));
        Livewire::test(PlatformSettingsPage::class)
            ->fillForm(['support__phone' => '+963911111111'])->call('save')->assertHasNoFormErrors();

        Livewire::test(PlatformSettingsPage::class)
            ->fillForm([
                'support__email' => 'Help@Waffrli.example',
                'general__head_office_location' => 'دمشق — المزة، بناء 12 / Damascus, Mezzeh',
                'general__commercial_registration_details' => "سجل تجاري رقم 12345\nدمشق — غرفة التجارة\nCR 12345, Damascus Chamber of Commerce",
            ])->call('save')->assertHasNoFormErrors();

        PlatformSettings::forgetMemo();
        $this->assertSame('help@waffrli.example', PlatformSettings::get('support.email'));
        $this->assertSame('دمشق — المزة، بناء 12 / Damascus, Mezzeh', PlatformSettings::get('general.head_office_location'));
        $this->assertStringContainsString("12345\nدمشق", PlatformSettings::get('general.commercial_registration_details'));
        $this->assertSame('+963911111111', PlatformSettings::get('support.phone'), 'Other settings are kept.');

        Livewire::test(PlatformSettingsPage::class)->assertFormSet(['support__email' => 'help@waffrli.example']);

        Livewire::test(PlatformSettingsPage::class)
            ->fillForm(['support__email' => '', 'general__head_office_location' => '', 'general__commercial_registration_details' => ''])
            ->call('save')->assertHasNoFormErrors();
        PlatformSettings::forgetMemo();
        $this->assertNull(PlatformSettings::get('support.email'));
        $this->assertNull(PlatformSettings::get('general.head_office_location'));
        $this->assertNull(PlatformSettings::get('general.commercial_registration_details'));
        $this->assertSame('+963911111111', PlatformSettings::get('support.phone'));
    }

    public function test_email_is_validated(): void
    {
        $this->actingAsAdmin($this->employee(['settings.manage']));
        Livewire::test(PlatformSettingsPage::class)
            ->fillForm(['support__email' => 'not-an-email'])->call('save')
            ->assertHasFormErrors(['support__email']);
        $this->assertNull(Setting::where('key', 'support.email')->value('value'));

        $this->expectException(BusinessRuleException::class);
        app(PlatformSettingsService::class)->save(['support.email' => 'bad@'], $this->superAdmin());
    }

    public function test_public_support_endpoint_serves_company_information_only(): void
    {
        $this->getJson('/api/v1/customer/auth/support')->assertOk()
            ->assertJsonPath('data.support_email', null)
            ->assertJsonPath('data.company', ['head_office_location' => null, 'commercial_registration_details' => null]);

        $this->actingAsAdmin($this->employee(['settings.manage']));
        Livewire::test(PlatformSettingsPage::class)->fillForm([
            'support__email' => 'help@waffrli.example', 'general__head_office_location' => 'Damascus',
            'general__commercial_registration_details' => 'CR 12345',
        ])->call('save')->assertHasNoFormErrors();
        PlatformSettings::forgetMemo();
        $this->app['auth']->forgetGuards();

        $data = $this->getJson('/api/v1/customer/auth/support')->assertOk()->json('data');
        $this->assertSame('help@waffrli.example', $data['support_email']);
        $this->assertSame(['head_office_location' => 'Damascus', 'commercial_registration_details' => 'CR 12345'], $data['company']);
        $this->assertSame(['support_phone', 'support_whatsapp', 'otp_assistance_enabled', 'support_email', 'company', 'support_phones'], array_keys($data), 'Existing fields first and unchanged; nothing private.');
    }

    public function test_labels_and_placement_in_both_languages(): void
    {
        $this->assertSame(['support', 'general', 'general'], [PlatformSettings::definitions()['support.email']['group'], PlatformSettings::definitions()['general.head_office_location']['group'], PlatformSettings::definitions()['general.commercial_registration_details']['group']]);
        $this->assertContains('support', PlatformSettingsPage::TABS['general']['groups']);
        foreach (['ar' => ['البريد الإلكتروني للدعم', 'موقع المركز', 'تفاصيل السجل التجاري'], 'en' => ['Support Email', 'Head Office Location', 'Commercial Registration Details']] as $locale => $labels) {
            $this->assertSame($labels, [__('admin.settings.keys.support.email', [], $locale), __('admin.settings.keys.general.head_office_location', [], $locale), __('admin.settings.keys.general.commercial_registration_details', [], $locale)]);
        }
        $admin = $this->superAdmin();
        $this->actingAsAdmin($admin);
        $this->get(PlatformSettingsPage::getUrl())->assertOk()->assertSee('Support Email')->assertSee('Commercial Registration Details')->assertSee('type="email"', false);
    }
}
