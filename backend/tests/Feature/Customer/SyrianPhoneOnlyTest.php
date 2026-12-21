<?php

namespace Tests\Feature\Customer;

use App\Models\Driver;
use App\Models\Otp;
use App\Models\User;
use App\Services\Messaging\FakeTextGateway;
use App\Support\Phone\PhoneNumber;
use Database\Seeders\Demo\DemoPeopleSeeder;
use Illuminate\Support\Facades\Artisan;

/**
 * 2026-12-20 — customer and driver authentication accept Syrian mobile
 * numbers only, normalized to one canonical form (+9639XXXXXXXX), and a
 * refused number never reaches the OTP engine.
 */
class SyrianPhoneOnlyTest extends CustomerTestCase
{
    public function test_every_accepted_spelling_becomes_one_canonical_number(): void
    {
        foreach (['0938764750', '938764750', '+963938764750', '00963938764750', '963938764750', '+963 93 876 4750', '٠٩٣٨٧٦٤٧٥٠', '0938-764-750'] as $input) {
            $this->assertSame('+963938764750', PhoneNumber::syrianMobile($input), $input);
        }
        foreach (['0112345678', '+963112345678', '+12025550123', '+9647712345678', '093876475', '09387647501', '+9630938764750', '0838764750', 'abc', '', '+963'] as $input) {
            $this->assertNull(PhoneNumber::syrianMobile($input), $input);
        }
    }

    public function test_otp_request_accepts_syrian_mobiles_in_any_spelling(): void
    {
        foreach (['0991234567', '00963991234568', '+963 99 123 4569'] as $phone) {
            $this->postJson('/api/v1/customer/auth/otp/request', ['phone' => $phone])->assertOk();
        }
        $this->assertNotNull(FakeTextGateway::last('+963991234567'));
        $this->assertNotNull(FakeTextGateway::last('+963991234568'));
    }

    public function test_landlines_and_foreign_numbers_are_refused_before_any_otp(): void
    {
        $before = Otp::query()->count();
        foreach (['0112345678', '+12025550123', '+9647712345678', '+963 11 234 5678', '0991234'] as $phone) {
            cache()->flush(); // the per-IP endpoint throttle is not what this test is about
            $response = $this->postJson('/api/v1/customer/auth/otp/request', ['phone' => $phone]);
            $this->assertContains($response->status(), [400, 422], $phone);
            $this->assertStringContainsString('Syrian', json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        }
        cache()->flush();
        $this->postJson('/api/v1/customer/auth/otp/request', ['phone' => '0991234567', 'country_code' => '964'])->assertStatus(400);
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => '+12025550123', 'code' => '123456'])->assertStatus(400);
        $this->postJson('/api/v1/customer/auth/recovery/request', ['phone' => '+12025550123'])->assertStatus(400);
        $this->assertSame($before, Otp::query()->count(), 'No OTP was generated for a refused number.');
    }

    public function test_the_refusal_is_localized(): void
    {
        $this->withHeaders(['Accept-Language' => 'ar'])->postJson('/api/v1/customer/auth/otp/request', ['phone' => '+12025550123'])
            ->assertStatus(400)->assertJsonPath('error', fn ($e) => str_contains((string) $e, 'موبايل سوري'));
    }

    public function test_the_same_number_in_another_spelling_is_the_same_account(): void
    {
        $user = User::query()->whereNotNull('phone')->firstOrFail();
        $national = '0'.substr((string) $user->phone, 4);
        $this->postJson('/api/v1/customer/auth/otp/request', ['phone' => $national])->assertOk();
        $code = $this->otpFor((string) $user->phone);
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => '00963'.substr((string) $user->phone, 4), 'code' => $code, 'device_name' => 'test'])
            ->assertOk()->assertJsonPath('data.user.id', $user->id);
        $this->assertSame(1, User::withTrashed()->where('phone', $user->phone)->count());
    }

    public function test_driver_login_accepts_a_national_spelling_and_refuses_foreign_numbers(): void
    {
        $driver = DemoPeopleSeeder::driver(5);
        $driver->forceFill(['password' => 'test-only-password-1'])->save();
        $national = '0'.substr((string) $driver->phone, 4);

        $this->postJson('/api/v1/driver/login', ['phone' => $national, 'password' => 'test-only-password-1'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/driver/login', ['phone' => '+12025550123', 'password' => 'test-only-password-1'])->assertStatus(400);
    }

    public function test_the_compliance_report_lists_foreign_accounts_without_changing_them(): void
    {
        $user = User::query()->whereNotNull('phone')->firstOrFail();
        $user->forceFill(['phone' => '+12025550199'])->save();
        Driver::query()->firstOrFail()->forceFill(['phone' => '+447700900123'])->save();

        $this->assertSame(0, Artisan::call('waffrli:phone-compliance-report', ['--json' => true]));
        $report = json_decode(Artisan::output(), true);
        $this->assertSame(2, $report['count']);
        $this->assertStringNotContainsString('2025550199', Artisan::output(), 'Phones are masked.');
        $this->assertSame('+12025550199', $user->fresh()->phone, 'Nothing is changed.');
    }
}
