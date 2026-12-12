<?php

namespace Tests\Feature\Customer;

use App\Filament\Pages\AssistedOtpPage;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Support\AssistedOtpActions;
use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Models\Otp;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;

/**
 * WAFFRLI (2026-12-12) — admin-assisted OTP from the sidebar page, the
 * Customers table and the customer page; the 403 cause (the switch), and the
 * generated code working once through the normal customer login.
 */
class AssistedOtpAdminActionsTest extends CustomerTestCase
{
    protected bool $seedDemo = false;

    protected const PHONE = '+963938764751';

    protected function setUp(): void
    {
        parent::setUp();
        (new AdminAccessSeeder)->run();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        config(['waffrli.assisted_otp.enabled' => true]);
    }

    protected function superAdmin(): Admin
    {
        $admin = Admin::factory()->create(['is_active' => true, 'password' => 'correct-horse-battery']);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);

        return $admin;
    }

    protected function form(array $over = []): array
    {
        return $over + ['password' => 'correct-horse-battery', 'method' => 'outbound_call_to_number', 'case_reference' => 'CASE-2001',
            'reason' => 'Customer cannot receive the WhatsApp code.', 'attested' => true];
    }

    public function test_the_403_comes_from_the_switch_and_a_super_admin_opens_the_page_when_it_is_on(): void
    {
        $admin = $this->superAdmin();
        config(['waffrli.assisted_otp.enabled' => false]);
        $this->actingAs($admin, 'admin_web')->get('/admin/otp-assistance')->assertForbidden();

        config(['waffrli.assisted_otp.enabled' => true]);
        $this->actingAs($admin, 'admin_web')->get('/admin/otp-assistance')->assertOk()
            ->assertSee(__('admin.assisted_otp.nav_label'));
        $this->assertTrue(AssistedOtpPage::canAccess());
        $this->assertSame('Generate Customer OTP', trans('admin.assisted_otp.nav_label', [], 'en'));
        $this->assertSame('توليد رمز دخول للعميل', trans('admin.assisted_otp.nav_label', [], 'ar'));
        $this->assertSame('people', AssistedOtpPage::getNavigationGroup());
    }

    public function test_an_admin_without_the_permission_gets_403_and_no_action(): void
    {
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->givePermissionTo('customers.view');
        $customer = User::factory()->create(['phone' => self::PHONE]);
        $this->actingAs($admin, 'admin_web')->get('/admin/otp-assistance')->assertForbidden();
        Livewire::test(ListCustomers::class)->assertActionHidden(TestAction::make(AssistedOtpActions::ISSUE)->table($customer));
    }

    public function test_the_customers_table_action_issues_a_code_that_signs_in_once(): void
    {
        $customer = User::factory()->create(['phone' => self::PHONE]);
        $this->actingAs($this->superAdmin(), 'admin_web');
        $tokens = PersonalAccessToken::count();

        $page = Livewire::test(ListCustomers::class)
            ->assertActionVisible(TestAction::make(AssistedOtpActions::ISSUE)->table($customer))
            ->callAction(TestAction::make(AssistedOtpActions::ISSUE)->table($customer), $this->form())
            ->assertHasNoFormErrors()
            ->assertActionMounted(AssistedOtpActions::SHOW);
        $code = (string) $page->instance()->mountedActions[0]['arguments']['code'];
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertSame(300, (int) $page->instance()->mountedActions[0]['arguments']['ttl']);
        $this->assertSame($tokens, PersonalAccessToken::count(), 'The administrator never receives a token.');
        $this->assertSame(1, Otp::where('channel', 'admin_assisted')->count());

        // The customer types it in the normal login flow; a second use is refused.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $code, 'device_id' => 'web-1'])
            ->assertOk()->assertJsonPath('data.status', 'logged_in')->assertJsonPath('data.user.id', $customer->id);
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $code, 'device_id' => 'web-1'])->assertStatus(422);

        // The audit names the case, never the code.
        $audit = AdminAuditLog::query()->where('action', 'customer_otp.assisted_issued')->latest('id')->firstOrFail();
        $this->assertStringNotContainsString($code, json_encode($audit->getAttributes()));
        $this->assertStringContainsString('CASE-2001', json_encode($audit->getAttributes()));
    }

    public function test_the_customer_page_action_issues_a_code_that_expires(): void
    {
        $customer = User::factory()->create(['phone' => self::PHONE]);
        $this->actingAs($this->superAdmin(), 'admin_web');

        $page = Livewire::test(ViewCustomer::class, ['record' => $customer->getKey()])
            ->assertActionVisible(AssistedOtpActions::ISSUE)
            ->callAction(AssistedOtpActions::ISSUE, $this->form())
            ->assertActionMounted(AssistedOtpActions::SHOW);
        $code = (string) $page->instance()->mountedActions[0]['arguments']['code'];

        Carbon::setTestNow(now()->addMinutes(6));
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/customer/auth/otp/verify', ['phone' => self::PHONE, 'code' => $code, 'device_id' => 'web-1'])->assertStatus(422);
        Carbon::setTestNow();
    }

    public function test_a_wrong_password_issues_nothing(): void
    {
        $customer = User::factory()->create(['phone' => self::PHONE]);
        $this->actingAs($this->superAdmin(), 'admin_web');
        Livewire::test(ListCustomers::class)
            ->callAction(TestAction::make(AssistedOtpActions::ISSUE)->table($customer), $this->form(['password' => 'wrong-password']));
        $this->assertSame(0, Otp::where('channel', 'admin_assisted')->count());
    }

    public function test_suspended_and_deleted_customers_get_no_action_and_the_service_refuses_them(): void
    {
        $suspended = User::factory()->create(['phone' => self::PHONE, 'account_status' => User::ACCOUNT_SUSPENDED]);
        $deleted = User::factory()->create(['phone' => '+963938764752']);
        $deleted->delete();
        $this->actingAs($this->superAdmin(), 'admin_web');
        Livewire::test(ListCustomers::class)
            ->assertActionHidden(TestAction::make(AssistedOtpActions::ISSUE)->table($suspended));
        $this->assertFalse(AssistedOtpActions::eligible($suspended));
        $this->assertFalse(AssistedOtpActions::eligible($deleted->fresh()));
        $this->assertSame(0, Otp::where('channel', 'admin_assisted')->count());
    }

    public function test_no_test_account_column_filter_or_action_remains_on_customers(): void
    {
        User::factory()->create(['phone' => self::PHONE]);
        $this->actingAs($this->superAdmin(), 'admin_web');
        $html = $this->get(CustomerResource::getUrl('index'))->assertOk()->getContent();
        foreach (['حساب اختبار', 'حسابات الاختبار', 'Test account', 'Test accounts', 'Authorize for testing', 'وضع الاختبار', 'Testing mode'] as $label) {
            $this->assertStringNotContainsString($label, $html, "No \"{$label}\" on the Customers page.");
        }
        $this->assertStringContainsString(__('admin.assisted_otp.generate_login_code'), $html);
    }
}
