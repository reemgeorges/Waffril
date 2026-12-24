<?php

namespace Tests\Feature;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\AppVersions\Pages\ManageAppVersions;
use App\Models\AppVersion;
use App\Services\AppVersion\AppVersionService;
use App\Support\AppVersion\SemanticVersion;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;
use Tests\Feature\Admin\AdminPanelTestCase;

/**
 * 2026-12-20 — app version management: four disabled policies by default,
 * numeric (not string) comparison with builds, optional vs mandatory,
 * localized messages, and a public advisory endpoint per app.
 */
class AppVersionCheckTest extends AdminPanelTestCase
{
    protected function configure(string $app, string $platform, array $data): AppVersion
    {
        $policy = AppVersion::query()->where('app_type', $app)->where('platform', $platform)->firstOrFail();

        return app(AppVersionService::class)->update($policy, $data + ['update_mode' => 'optional'], $this->superAdmin());
    }

    public function test_semantic_comparison_is_numeric(): void
    {
        $this->assertSame(1, SemanticVersion::compare('1.10.0', '1.9.9'));
        $this->assertSame(0, SemanticVersion::compare('2', '2.0.0'));
        $this->assertSame(0, SemanticVersion::compare('v1.4.2+45', '1.4.2-beta'));
        $this->assertSame(-1, SemanticVersion::compare('1.4.2', '1.4.10'));
        $this->assertTrue(SemanticVersion::isBelow('1.4.2', 41, '1.4.2', 42));
        $this->assertFalse(SemanticVersion::isBelow('1.4.2', 42, '1.4.2', 42));
        $this->assertFalse(SemanticVersion::isBelow('1.5.0', 1, '1.4.2', 99));
        $this->assertFalse(SemanticVersion::isValid('1.x'));
        $this->assertFalse(SemanticVersion::isValid(''));
    }

    public function test_six_disabled_policies_exist_and_everyone_is_up_to_date(): void
    {
        $this->assertSame(6, AppVersion::query()->count());
        $this->assertSame(0, AppVersion::query()->where('is_enabled', true)->count());
        foreach (['customer', 'driver', 'store'] as $app) {
            $this->getJson("/api/v1/{$app}/app-version?platform=android&version=0.0.1")->assertOk()
                ->assertJsonPath('data.status', 'up_to_date')->assertJsonPath('data.update_available', false)
                ->assertJsonPath('data.latest_version', null)->assertJsonPath('data.message', null);
        }
    }

    public function test_optional_mandatory_and_up_to_date(): void
    {
        $this->configure('customer', 'android', [
            'is_enabled' => true, 'latest_version' => '1.10.0', 'latest_build' => 120,
            'min_supported_version' => '1.2.0', 'store_url' => 'https://play.google.com/store/apps/details?id=example',
            'message' => ['ar' => 'حدّث التطبيق', 'en' => 'Please update'],
        ]);
        $url = '/api/v1/customer/app-version?platform=android';

        $this->getJson("$url&version=1.9.9&build=500")->assertOk()
            ->assertJsonPath('data.status', 'optional')->assertJsonPath('data.mandatory', false)
            ->assertJsonPath('data.latest_version', '1.10.0')->assertJsonPath('data.latest_build', 120)
            ->assertJsonPath('data.download_url', 'https://play.google.com/store/apps/details?id=example')
            ->assertJsonPath('data.message', 'Please update');
        $this->withHeaders(['Accept-Language' => 'ar'])->getJson("$url&version=1.9.9")->assertJsonPath('data.message', 'حدّث التطبيق');
        $this->getJson("$url&version=1.1.9")->assertJsonPath('data.status', 'mandatory')->assertJsonPath('data.mandatory', true);
        $this->getJson("$url&version=1.10.0&build=119")->assertJsonPath('data.status', 'optional');
        $this->getJson("$url&version=1.10.0&build=120")->assertJsonPath('data.status', 'up_to_date')->assertJsonPath('data.message', null);
        $this->getJson("$url&version=1.11.0")->assertJsonPath('data.status', 'up_to_date');

        // Other app/platform rows stay independent and disabled.
        $this->getJson('/api/v1/customer/app-version?platform=ios&version=0.1.0')->assertJsonPath('data.status', 'up_to_date');
        $this->getJson('/api/v1/driver/app-version?platform=android&version=0.1.0')->assertJsonPath('data.status', 'up_to_date');

        // Mandatory mode: anything below latest must update; default text when no message.
        $this->configure('driver', 'ios', ['is_enabled' => true, 'latest_version' => '2.0.0', 'update_mode' => 'mandatory']);
        $this->getJson('/api/v1/driver/app-version?platform=ios&version=1.99.99')
            ->assertJsonPath('data.status', 'mandatory')->assertJsonPath('data.message', __('messages.app_version.mandatory'));
    }

    public function test_bad_requests_and_bad_policies_are_refused(): void
    {
        $this->getJson('/api/v1/customer/app-version?platform=windows&version=1.0.0')->assertStatus(400);
        $this->getJson('/api/v1/customer/app-version?platform=android&version=abc')->assertStatus(400);
        $this->getJson('/api/v1/customer/app-version?platform=android')->assertStatus(400);

        foreach ([
            ['is_enabled' => true, 'latest_version' => null],
            ['latest_version' => '1.x'],
            ['latest_version' => '1.0.0', 'min_supported_version' => '1.1.0'],
            ['latest_version' => '1.0.0', 'store_url' => 'http://insecure.example'],
        ] as $bad) {
            try {
                $this->configure('customer', 'ios', $bad);
                $this->fail('Invalid policy saved: '.json_encode($bad));
            } catch (BusinessRuleException) {
                $this->assertFalse(AppVersion::query()->where('app_type', 'customer')->where('platform', 'ios')->value('is_enabled'));
            }
        }
    }

    public function test_the_check_never_blocks_login_or_otp(): void
    {
        $this->configure('customer', 'android', ['is_enabled' => true, 'latest_version' => '9.0.0', 'update_mode' => 'mandatory']);
        $this->postJson('/api/v1/customer/auth/otp/request', ['phone' => '0991234567'], ['X-App-Version' => '0.0.1'])->assertOk();
    }

    public function test_admin_edits_a_policy_with_permission_only(): void
    {
        $record = AppVersion::query()->where('app_type', 'driver')->where('platform', 'android')->firstOrFail();
        $this->actingAsAdmin($this->employee(['settings.manage']));
        Livewire::test(ManageAppVersions::class)
            ->callAction(TestAction::make('configure')->table($record), [
                'is_enabled' => true, 'latest_version' => '3.1.0', 'latest_build' => 310, 'update_mode' => 'optional',
                'store_url' => 'https://play.google.com/store/apps/details?id=driver', 'message' => ['ar' => 'تحديث', 'en' => 'Update'],
            ])->assertHasNoFormErrors();
        $this->assertSame('3.1.0', $record->fresh()->latest_version);
        $this->assertTrue($record->fresh()->is_enabled);

        $this->actingAsAdmin($this->employee(['customers.view']));
        $this->get(ManageAppVersions::getUrl())->assertForbidden();
    }
}
