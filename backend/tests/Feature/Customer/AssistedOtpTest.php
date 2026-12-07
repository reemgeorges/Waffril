<?php

namespace Tests\Feature\Customer;

use App\Exceptions\BusinessRuleException;
use App\Filament\Pages\AssistedOtpPage;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Otp;
use App\Models\Setting;
use App\Models\User;
use App\Services\Customer\Auth\AssistedOtpReauth;
use App\Services\Customer\Auth\AssistedOtpService;
use App\Services\Customer\Auth\PhoneOtpService;
use App\Support\Settings\PlatformSettings;
use Database\Seeders\AdminAccessSeeder;
use Database\Seeders\Essential\AdminRoleTemplatesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;

/**
 * WAFFRLI (2026-12-07) — admin-assisted customer OTP and the public support contact API.
 */
class AssistedOtpTest extends CustomerTestCase
{
    protected bool $seedDemo = false;

    protected const PHONE = '+963938764750';

    protected function setUp(): void
    {
        parent::setUp();
        (new AdminAccessSeeder)->run();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['waffrli.assisted_otp.enabled' => true]);
    }

    protected function operator(bool $permission = true): Admin
    {
        $admin = Admin::factory()->create(['is_active' => true, 'password' => 'correct-horse-battery']);
        if ($permission) {
            $admin->givePermissionTo('customers.assist_otp');
        }

        return $admin;
    }

    protected function reauth(Admin $admin): void
    {
        $this->actingAs($admin, 'admin_web');
        AssistedOtpReauth::confirm($admin, 'correct-horse-battery');
    }

    protected function input(array $over = []): array
    {
        return $over + ['phone' => self::PHONE, 'method' => 'outbound_call_to_number', 'case_reference' => 'CASE-1042', 'reason' => 'WhatsApp delivery fails for this customer.', 'attested' => true];
    }

    protected function issue(Admin $admin, array $over = []): array
    {
        return app(AssistedOtpService::class)->issue($admin, $this->input($over), '203.0.113.9');
    }

    protected function user(array $attrs = []): User
    {
        return User::factory()->create($attrs + ['phone' => self::PHONE]);
    }

    public function test_it_is_off_by_default_and_hidden_when_disabled(): void
    {
        $this->assertFalse((bool) (require base_path('config/waffrli.php'))['assisted_otp']['enabled'], 'Shipped default: off.');
        config(['waffrli.assisted_otp.enabled' => false]);
        $admin = $this->operator();
        $this->reauth($admin);
        $this->assertTrue($this->refused(fn () => $this->issue($admin), 403));
        $this->assertFalse(AssistedOtpPage::canAccess());
        $this->assertSame(0, Otp::where('channel', 'admin_assisted')->count());
    }

    public function test_only_an_admin_with_the_dedicated_permission_may_issue(): void
    {
        $plain = $this->operator(false);
        $this->reauth($plain);
        $this->assertFalse(AssistedOtpPage::canAccess());
        try {
            $this->issue($plain);
            $this->fail('An ordinary admin must be refused.');
        } catch (BusinessRuleException $e) {
            $this->assertSame(403, $e->getStatus());
        }
        // Not in any role template: roles do not grant it implicitly.
        $templates = AdminRoleTemplatesSeeder::class;
        $this->assertStringNotContainsString('assist_otp', file_get_contents((new \ReflectionClass($templates))->getFileName()));

        $ok = $this->operator();
        $this->reauth($ok);
        $this->assertTrue(AssistedOtpPage::canAccess());
        $this->assertSame(6, strlen($this->issue($ok)['code']));
    }

    public function test_recent_password_reauthentication_is_required(): void
    {
        $admin = $this->operator();
        $this->actingAs($admin, 'admin_web');
        $this->assertTrue($this->refused(fn () => $this->issue($admin), 403));

        $this->assertTrue($this->refused(fn () => AssistedOtpReauth::confirm($admin, 'wrong'), 403));
        AssistedOtpReauth::confirm($admin, 'correct-horse-battery');
        $this->assertNotEmpty($this->issue($admin)['code']);

        $this->travel(6)->minutes();                     // reauth window is 5 minutes
        $this->assertTrue($this->refused(fn () => $this->issue($admin, ['phone' => '+963911000111']), 403));
    }

    public function test_reauth_failures_are_limited(): void
    {
        $admin = $this->operator();
        foreach (range(1, 5) as $i) {
            $this->refused(fn () => AssistedOtpReauth::confirm($admin, 'bad'), 403);
        }
        $this->assertTrue($this->refused(fn () => AssistedOtpReauth::confirm($admin, 'correct-horse-battery'), 429));
    }

    public function test_independent_verification_and_a_case_are_mandatory(): void
    {
        $admin = $this->operator();
        $this->reauth($admin);
        foreach ([['attested' => false], ['method' => 'caller_said_so'], ['method' => ''], ['case_reference' => ''], ['case_reference' => '!!'], ['reason' => 'short']] as $bad) {
            $this->assertTrue($this->refused(fn () => $this->issue($admin, $bad), 422), json_encode($bad));
        }
        $this->assertSame(0, Otp::where('channel', 'admin_assisted')->count());
        $this->assertNotContains('caller_claims_number', AssistedOtpService::methods());
    }

    public function test_a_registered_customer_signs_in_with_the_code_once_and_the_admin_gets_no_token(): void
    {
        $user = $this->user();
        $admin = $this->operator();
        $this->reauth($admin);
        $tokens = PersonalAccessToken::count();

        $result = $this->issue($admin);
        $this->assertSame($tokens, PersonalAccessToken::count(), 'No token is issued by the assisted issuance.');
        $this->assertSame(300, $result['expires_in']);
        $row = Otp::where('channel', 'admin_assisted')->firstOrFail();
        $this->assertSame(PhoneOtpService::PURPOSE_LOGIN, $row->purpose);
        $this->assertTrue(Hash::check($result['code'], $row->code_hash));
        $this->assertStringNotContainsString($result['code'], json_encode($row->getAttributes()));
        $this->assertNull($row->delivered_at, 'Not a provider delivery.');
        $this->assertSame(300, (int) $row->created_at->diffInSeconds($row->expires_at, true));

        $this->app['auth']->forgetGuards();
        $response = $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $result['code'], 'device_id' => 'd1'])->assertOk()
            ->assertJsonPath('data.status', 'logged_in')->assertJsonPath('data.user.id', $user->id);
        $this->assertNotEmpty($response->json('data.token'));
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $result['code'], 'device_id' => 'd1'])->assertStatus(422);
        $this->assertSame($tokens + 1, PersonalAccessToken::count());
        $this->assertSame(User::class, PersonalAccessToken::latest('id')->first()->tokenable_type);
    }

    public function test_registration_assistance_for_a_phone_without_an_account(): void
    {
        $admin = $this->operator();
        $this->reauth($admin);
        $result = $this->issue($admin, ['phone' => '0911 222 333']);
        $this->assertFalse($result['registered']);
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => '+963911222333', 'code' => $result['code']])->assertOk()
            ->assertJsonPath('data.status', 'registration_required');
    }

    public function test_it_replaces_outstanding_codes_and_expires_quickly(): void
    {
        $this->user();
        Otp::query()->delete();
        $admin = $this->operator();
        $this->reauth($admin);
        $first = $this->issue($admin);
        $second = $this->issue($admin);
        $this->assertNotSame($first['code'], $second['code']);
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $first['code']])->assertStatus(422);

        $third = $this->issue($admin, ['phone' => '+963911000222']);
        $this->travel(301)->seconds();
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => '+963911000222', 'code' => $third['code']])->assertStatus(422);
    }

    public function test_a_wrong_code_hits_the_attempt_ceiling(): void
    {
        $this->user();
        $admin = $this->operator();
        $this->reauth($admin);
        $result = $this->issue($admin);
        $wrong = $result['code'] === '000000' ? '111111' : '000000';
        foreach (range(1, (int) config('otp.max_attempts')) as $i) {
            RateLimiter::clear('customer-otp-verify');
            $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $wrong])->assertStatus(422);
        }
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $result['code']])->assertStatus(422);
    }

    public function test_suspended_deleted_and_inactive_accounts_are_refused_and_audited(): void
    {
        $admin = $this->operator();
        $this->reauth($admin);
        foreach (['suspended' => ['account_status' => User::ACCOUNT_SUSPENDED], 'inactive' => ['is_active' => false]] as $name => $attrs) {
            $user = $this->user($attrs);
            $this->assertTrue($this->refused(fn () => $this->issue($admin), [403, 409]), $name);
            $user->forceDelete();
        }
        $user = $this->user();
        $user->delete();
        $this->assertTrue($this->refused(fn () => $this->issue($admin), [403, 409]), 'deleted');
        $this->assertSame(0, Otp::where('channel', 'admin_assisted')->count());
        $this->assertSame(3, AdminAuditLog::where('action', 'customer_otp.assisted_refused')->count());
    }

    public function test_per_phone_and_per_admin_rate_limits(): void
    {
        $admin = $this->operator();
        $this->reauth($admin);
        foreach (range(1, 3) as $i) {
            $this->issue($admin);
        }
        $this->assertTrue($this->refused(fn () => $this->issue($admin), 429), 'per phone');

        config(['waffrli.assisted_otp.per_admin_per_hour' => 4]);
        $this->issue($admin, ['phone' => '+963911000301']);
        $this->assertTrue($this->refused(fn () => $this->issue($admin, ['phone' => '+963911000302']), 429), 'per admin');
    }

    public function test_the_audit_names_the_admin_reason_and_target_but_never_the_code_or_full_phone(): void
    {
        $user = $this->user();
        $admin = $this->operator();
        $this->reauth($admin);
        $result = $this->issue($admin);

        $log = AdminAuditLog::where('action', 'customer_otp.assisted_issued')->firstOrFail();
        $this->assertSame($admin->id, $log->admin_id);
        $this->assertSame($user->id, (int) $log->auditable_id);
        $this->assertNotNull($log->created_at);
        $this->assertSame('CASE-1042', $log->properties['case_reference']);
        $this->assertSame('outbound_call_to_number', $log->properties['verification_method']);
        $this->assertSame('WhatsApp delivery fails for this customer.', $log->properties['reason']);
        $json = json_encode($log->getAttributes());
        $this->assertStringNotContainsString($result['code'], $json);
        $this->assertStringNotContainsString(self::PHONE, $json);
        $this->assertStringContainsString('+963', $log->properties['target']);
    }

    public function test_it_is_not_a_provider_delivery_and_does_not_feed_the_lightotp_cooldown(): void
    {
        config(['waffrli.messaging.driver' => 'lightotp']);
        $admin = $this->operator();
        $this->reauth($admin);
        $this->issue($admin);
        $row = Otp::where('channel', 'admin_assisted')->firstOrFail();
        $this->assertSame('admin_assisted', $row->delivery_provider);
        $this->assertNull($row->delivered_at);
        $method = new \ReflectionMethod(PhoneOtpService::class, 'providerCooldown');
        $this->assertSame([0, 0], $method->invoke(app(PhoneOtpService::class), PhoneOtpService::phoneHash(self::PHONE)));
    }

    public function test_the_page_flow_shows_the_code_once(): void
    {
        $admin = $this->operator();
        $this->actingAs($admin, 'admin_web');
        Livewire::test(AssistedOtpPage::class)
            ->assertSee(__('admin.assisted_otp.step_reauth'))
            ->set('data.password', 'wrong')->call('confirmPassword')
            ->set('data.password', 'correct-horse-battery')->call('confirmPassword')
            ->assertSee(__('admin.assisted_otp.step_issue'))
            ->set('data.phone', self::PHONE)->set('data.method', 'in_person')->set('data.case_reference', 'CASE-7')
            ->set('data.reason', 'Customer cannot receive WhatsApp.')->set('data.attested', true)
            ->call('issue')
            ->assertSet('issuedFor', fn ($v) => $v !== null && ! str_contains($v, self::PHONE))
            ->call('forgetCode')->assertSet('issuedCode', null);
        $this->assertSame(1, Otp::where('channel', 'admin_assisted')->count());
        $this->assertFalse(AssistedOtpReauth::fresh(), 'Hiding the code ends the reauthentication.');
    }

    public function test_the_page_is_forbidden_without_the_permission(): void
    {
        $this->actingAs($this->operator(false), 'admin_web');
        Livewire::test(AssistedOtpPage::class)->assertForbidden();
    }

    /* ---------------------------------------------------------- support API */

    public function test_the_support_contacts_are_public_and_never_invented(): void
    {
        config(['waffrli.assisted_otp.enabled' => false]);
        $this->getJson('/api/v1/customer/auth/support')->assertOk()
            ->assertJsonPath('status', true)->assertJsonPath('data.support_phone', null)
            ->assertJsonPath('data.support_whatsapp', null)->assertJsonPath('data.otp_assistance_enabled', false)
            ->assertJsonStructure(['data' => ['support_phone', 'support_whatsapp', 'otp_assistance_enabled'], 'status', 'error', 'statusCode']);
    }

    public function test_the_support_contacts_come_from_the_platform_settings(): void
    {
        Setting::updateOrCreate(['key' => 'support.phone'], ['value' => '+963112223344']);
        Setting::updateOrCreate(['key' => 'support.whatsapp'], ['value' => '+963938000111']);
        PlatformSettings::forgetMemo();
        $this->getJson('/api/v1/customer/auth/support')->assertOk()
            ->assertJsonPath('data.support_phone', '+963112223344')->assertJsonPath('data.support_whatsapp', '+963938000111')
            ->assertJsonPath('data.otp_assistance_enabled', true)
            ->assertJsonCount(3, 'data');

        Setting::updateOrCreate(['key' => 'support.phone'], ['value' => 'call me maybe']);
        PlatformSettings::forgetMemo();
        $this->getJson('/api/v1/customer/auth/support')->assertJsonPath('data.support_phone', null);
    }

    public function test_the_support_endpoint_is_rate_limited(): void
    {
        RateLimiter::clear('customer-support:127.0.0.1');
        foreach (range(1, 30) as $i) {
            $this->getJson('/api/v1/customer/auth/support')->assertOk();
        }
        $this->getJson('/api/v1/customer/auth/support')->assertStatus(429);
    }

    protected function refused(callable $callback, int|array $status): bool
    {
        try {
            $callback();
        } catch (BusinessRuleException $e) {
            return in_array($e->getStatus(), (array) $status, true);
        }

        return false;
    }
}
