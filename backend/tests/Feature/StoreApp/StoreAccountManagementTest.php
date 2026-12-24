<?php

namespace Tests\Feature\StoreApp;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\Branches\Pages\EditBranch;
use App\Filament\Resources\Stores\Pages\CreateStore;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Filament\Resources\Stores\RelationManagers\BranchesRelationManager;
use App\Filament\Resources\Stores\RelationManagers\StoreAccountsRelationManager;
use App\Models\AdminAuditLog;
use App\Models\Branch;
use App\Models\DeviceToken;
use App\Models\Store;
use App\Models\StoreAccount;
use App\Models\StoreCategory;
use App\Services\StoreApp\ProvisionedCredentials;
use App\Services\StoreApp\StoreAccountService;
use App\Services\StoreApp\StoreCredentialsPdf;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/** WAFFRLI (2026-12-26, phase 6) — activation, provisioning, the credentials sheet and account administration. */
class StoreAccountManagementTest extends StoreAppTestCase
{
    private function service(): StoreAccountService
    {
        return app(StoreAccountService::class);
    }

    /** @param array<string, mixed> $data */
    private function issue(array $data = [], ?string $key = null): ProvisionedCredentials
    {
        return $this->service()->provision($this->store, $data + ['name' => 'Nour', 'role' => 'manager', 'all_branches' => true], $this->admin, $key ?? (string) Str::uuid());
    }

    private function category(): StoreCategory
    {
        return StoreCategory::query()->first() ?? StoreCategory::create(['name' => ['ar' => 'مطاعم', 'en' => 'Restaurants'], 'slug' => 'restaurants', 'is_active' => true]);
    }

    private function login(string $username, string $password)
    {
        return $this->withHeaders(['X-App-Version' => '9.0.0'])->postJson('/api/v1/store/login', ['username' => $username, 'password' => $password, 'device_name' => 'Counter']);
    }

    private function accounts(): Testable
    {
        return Livewire::actingAs($this->admin, 'admin_web')->test(StoreAccountsRelationManager::class, ['ownerRecord' => $this->store->fresh(), 'pageClass' => EditStore::class]);
    }

    /** Text drawn in the PDF is glyph-encoded, so credentials are checked before drawing. */
    private function capturePdf(): object
    {
        $spy = new class
        {
            public array $calls = [];
        };
        $this->app->bind(StoreCredentialsPdf::class, function () use ($spy) {
            return new class($spy) extends StoreCredentialsPdf
            {
                public function __construct(private object $spy) {}

                public function render(StoreAccount $account, string $storeName, array $branches, string $temporaryPassword, string $locale): string
                {
                    $this->spy->calls[] = ['branches' => $branches, 'password' => $temporaryPassword, 'locale' => $locale];

                    return parent::render($account, $storeName, $branches, $temporaryPassword, $locale);
                }
            };
        });

        return $spy;
    }

    public function test_provisioning_creates_an_account_a_sheet_and_no_stored_secret(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $issued = $this->issue(['language' => 'en', 'pdf_language' => 'en']);
        $password = $issued->temporaryPassword;
        $account = $issued->account->fresh();
        $this->assertStringStartsWith('%PDF-', $issued->pdf);
        $this->assertTrue($account->must_change_password && $account->all_branches && Hash::check($password, $account->password));
        $this->assertGreaterThanOrEqual(12, strlen($password));
        $this->assertStringNotContainsString($password, $issued->pdf, 'not readable in the raw file either');

        // Nowhere in the database, audit trail, storage or serialized forms.
        $dump = json_encode([DB::table('store_accounts')->get(), DB::table('admin_audit_logs')->get(), DB::table('jobs')->get(), DB::table('cache')->get(), DB::table('notifications')->get()]);
        $this->assertStringNotContainsString($password, $dump);
        $this->assertArrayNotHasKey('password', $account->toArray());
        $this->assertArrayNotHasKey('provision_key', $account->toArray());
        $this->assertStringNotContainsString($password, print_r($issued->__debugInfo(), true));
        $this->assertSame([[], []], [Storage::disk('public')->allFiles(), Storage::disk('local')->allFiles()]);
        try {
            serialize($issued);
            $this->fail('credentials must not be serializable');
        } catch (\LogicException) {
        }

        // The account works, but only to choose its own password.
        $token = $this->login($account->username, $password)->assertOk()->assertJsonPath('data.must_change_password', true)->json('data.token');
        $this->app['auth']->forgetGuards();
        $api = $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-App-Version' => '9.0.0']);
        $api->getJson('/api/v1/store/orders')->assertStatus(403)->assertJsonPath('error_code', 'password_change_required');
    }

    public function test_no_endpoint_returns_or_stores_an_existing_sheet(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->filter(fn ($uri) => str_contains($uri, 'credential') || (str_contains($uri, 'store-account') || str_contains($uri, 'store/pdf')));
        $this->assertSame([], $uris->values()->all());
    }

    public function test_a_failing_pdf_creates_no_account_and_changes_no_password(): void
    {
        $before = StoreAccount::count();
        $account = $this->issue()->account->fresh();
        $hash = $account->password;
        $this->app->bind(StoreCredentialsPdf::class, fn () => new class extends StoreCredentialsPdf
        {
            public function render(StoreAccount $account, string $storeName, array $branches, string $temporaryPassword, string $locale): string
            {
                throw new \RuntimeException('font missing');
            }
        });
        foreach ([fn () => $this->issue(), fn () => $this->service()->resetPassword($account, $this->admin)] as $attempt) {
            try {
                $attempt();
                $this->fail('expected the PDF error');
            } catch (\RuntimeException $e) {
                $this->assertSame('font missing', $e->getMessage());
            }
        }
        $this->assertSame([$before + 1, $hash], [StoreAccount::count(), $account->fresh()->password]);
    }

    public function test_a_retry_never_makes_a_second_account(): void
    {
        $key = (string) Str::uuid();
        $first = $this->issue(key: $key);
        $again = $this->issue(key: $key);
        $this->assertSame([$first->account->id, false, null, null], [$again->account->id, $again->created, $again->pdf, $again->temporaryPassword]);
        $this->assertSame(1, StoreAccount::where('provision_key', $key)->count());
        $this->assertNotSame($first->account->username, $this->issue()->account->username);
    }

    public function test_scope_and_input_rules(): void
    {
        $other = $this->branch($this->store(), $this->city);
        foreach ([
            'branches_required' => ['role' => 'employee', 'all_branches' => true, 'branch_ids' => [$this->branch->id]],
            'branch_not_in_store' => ['role' => 'employee', 'all_branches' => false, 'branch_ids' => [$this->branch->id, $other->id]],
            'username_invalid' => ['username' => 'a b'],
            'account_invalid' => ['role' => 'owner'],
        ] as $code => $data) {
            try {
                $this->issue($data);
                $this->fail($code);
            } catch (BusinessRuleException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->issue(['username' => 'Counter.One']);
        try {
            $this->issue(['username' => 'counter.one']);
            $this->fail('taken');
        } catch (BusinessRuleException $e) {
            $this->assertSame('username_taken', $e->errorCode);
        }
        // Only administrators with the permission.
        $this->expectException(BusinessRuleException::class);
        $this->service()->provision($this->store, ['name' => 'Nour', 'role' => 'manager', 'all_branches' => true], $this->employee(['catalog.manage']), 'k');
    }

    public function test_reset_suspension_and_session_revocation(): void
    {
        $issued = $this->issue();
        $account = $issued->account;
        $first = $this->login($account->username, $issued->temporaryPassword)->assertOk()->json('data.token');
        DeviceToken::create(['tokenable_type' => $account->getMorphClass(), 'tokenable_id' => $account->id, 'token' => 'push-1', 'platform' => 'android', 'is_active' => true]);
        $me = function (string $token) {
            $this->app['auth']->forgetGuards();

            return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-App-Version' => '9.0.0'])->getJson('/api/v1/store/me');
        };
        $me($first)->assertOk();

        $reset = $this->service()->resetPassword($account, $this->admin);
        $me($first)->assertUnauthorized();
        $this->assertFalse((bool) DeviceToken::where('token', 'push-1')->first()->is_active);
        $this->login($account->username, $issued->temporaryPassword)->assertStatus(401);
        $second = $this->login($account->username, $reset->temporaryPassword)->assertOk()->json('data.token');

        $this->service()->suspend($account, 'Left the counter', $this->admin);
        $me($second)->assertUnauthorized();
        $this->login($account->username, $reset->temporaryPassword)->assertStatus(403);
        $this->service()->reactivate($account, $this->admin);
        $this->travel(2)->minutes(); // sign-in attempts are limited per minute
        $third = $this->login($account->username, $reset->temporaryPassword)->assertOk()->json('data.token');
        $fourth = $this->login($account->username, $reset->temporaryPassword)->assertOk()->json('data.token');
        $this->assertSame(1, $this->service()->revokeSessions($account, $this->admin, (int) Str::before($third, '|')));
        $me($third)->assertUnauthorized();
        $me($fourth)->assertOk();
        $this->service()->deactivate($account, $this->admin);
        $me($fourth)->assertUnauthorized();

        $this->assertSame(['store_account.created', 'store_account.password_reset', 'store_account.suspended', 'store_account.activated', 'store_account.sessions_revoked', 'store_account.deactivated'],
            AdminAuditLog::where('auditable_type', $account->getMorphClass())->where('auditable_id', $account->id)->orderBy('id')->pluck('action')->all());
    }

    /* ------------------------------------------------------------------
     * Dashboard.
     * ------------------------------------------------------------------ */

    public function test_the_dashboard_creates_an_account_and_downloads_the_sheet_once(): void
    {
        $spy = $this->capturePdf();
        $count = $this->store->accounts()->count();
        $page = $this->accounts()->assertOk()
            ->mountAction(TestAction::make('provisionStoreAccount')->table())
            ->setActionData(['name' => 'Rana', 'role' => 'employee', 'branch_ids' => [], 'language' => 'ar', 'pdf_language' => 'ar'])
            ->callMountedAction()->assertHasActionErrors(['branch_ids' => 'required']);
        $page->setActionData(['branch_ids' => [(string) $this->branch->id]])->callMountedAction()->assertHasNoActionErrors()->assertFileDownloaded();
        $account = $this->store->accounts()->latest('id')->first();
        $this->assertSame([$count + 1, 'Rana', false, [$this->branch->id]], [$this->store->accounts()->count(), $account->name, $account->all_branches, $account->branches->pluck('id')->all()]);
        $this->assertCount(1, $spy->calls);
        $password = $spy->calls[0]['password'];
        $this->assertTrue(Hash::check($password, $account->password));
        $this->assertSame('ar', $spy->calls[0]['locale']);
        $this->assertCount(1, $spy->calls[0]['branches']);
        // Neither the page state nor its HTML carries the password.
        $this->assertStringNotContainsString($password, $page->html().json_encode($page->snapshot));

        $page->callAction(TestAction::make('resetStorePassword')->table($account), ['pdf_language' => 'en'])->assertFileDownloaded('waffrli-store-'.$account->username.'.pdf');
        $this->assertCount(2, $spy->calls);
        $page->callAction(TestAction::make('suspend')->table($account), ['reason' => 'On leave'])->assertHasNoActionErrors();
        $this->assertFalse($account->fresh()->isUsable());
        $page->assertActionHidden(TestAction::make('resetStorePassword')->table($account->fresh()))->callAction(TestAction::make('reactivate')->table($account->fresh()));
        $this->assertTrue($account->fresh()->isUsable());
        $page->callAction(TestAction::make('editAccount')->table($account->fresh()), ['name' => 'Rana K', 'role' => 'manager', 'all_branches' => true, 'language' => 'en', 'permissions' => ['orders.confirm']])->assertHasNoActionErrors();
        $this->assertSame(['Rana K', true, ['orders.confirm']], [$account->fresh()->name, $account->fresh()->all_branches, $account->fresh()->permissions]);
        $this->login($account->username, 'wrong-password');
        $account->createToken('Tablet');
        $page = $this->accounts()->callAction(TestAction::make('sessions')->table($account), ['sessions' => [(string) $account->tokens()->first()->id]])->assertHasNoActionErrors();
        $this->assertSame(0, $account->tokens()->count());
        $page->callAction(TestAction::make('deactivate')->table($account))->assertHasNoActionErrors();
        $this->assertFalse($account->fresh()->is_active);
    }

    public function test_accounts_need_their_own_permission(): void
    {
        $this->store->categories()->sync([$this->category()->id]);
        $manager = $this->employee(['catalog.view', 'catalog.manage']);
        $this->actingAs($manager, 'admin_web');
        $this->assertFalse(StoreAccountsRelationManager::canViewForRecord($this->store, EditStore::class));
        Livewire::test(EditStore::class, ['record' => $this->store->id])->assertActionHidden('provisionStoreAccount')->assertDontSee(__('fulfilment.store_app.enable_store'))
            ->fillForm(['slug' => 'renamed'])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($this->store->fresh()->store_app_enabled, 'saving without the permission changes nothing');
        $this->actingAs($this->employee(['catalog.view', 'catalog.manage', 'store_app.manage']), 'admin_web');
        $this->assertTrue(StoreAccountsRelationManager::canViewForRecord($this->store, EditStore::class));
    }

    public function test_activation_is_chosen_while_creating_a_store(): void
    {
        $this->actingAsAdmin($this->admin);
        $form = fn (string $slug) => ['name' => ['ar' => 'متجر', 'en' => 'Store'], 'slug' => $slug, 'categories' => [$this->category()->id]];
        Livewire::test(CreateStore::class)->fillForm($form('manual-store'))->call('create')->assertHasNoFormErrors();
        $this->assertFalse(Store::where('slug', 'manual-store')->first()->store_app_enabled);
        $page = Livewire::test(CreateStore::class)->fillForm($form('app-store') + ['store_app_enabled' => true, 'store_default_minutes' => 25])->call('create')->assertHasNoFormErrors();
        $store = Store::where('slug', 'app-store')->firstOrFail();
        $this->assertSame([true, 25], [$store->store_app_enabled, $store->default_preparation_minutes]);
        $page->assertRedirectContains('action=provisionStoreAccount');
        $this->assertTrue(AdminAuditLog::where('action', 'store_app.configured')->where('auditable_id', $store->id)->exists());

        // A branch added now starts in the application; each branch is still its own choice.
        $branch = $this->branch($store, $this->city);
        $this->assertFalse($branch->fresh()->store_app_enabled);
        Livewire::test(EditBranch::class, ['record' => $branch->id])->fillForm(['store_app_enabled' => true, 'default_preparation_minutes' => 40])->call('save')->assertHasNoFormErrors();
        $this->assertSame([true, 40], [$branch->fresh()->store_app_enabled, $branch->fresh()->default_preparation_minutes]);
    }

    public function test_activation_per_store_and_branch_from_the_edit_page(): void
    {
        $this->store->categories()->sync([$this->category()->id]);
        $second = $this->branch($this->store, $this->city);
        $this->actingAsAdmin($this->admin);
        Livewire::test(EditStore::class, ['record' => $this->store->id])->assertSee(__('fulfilment.store_app.enable_store'))
            ->fillForm(['store_app_branches' => [(string) $second->id]])->call('save')->assertHasNoFormErrors();
        $this->assertSame([false, true], [$this->branch->fresh()->store_app_enabled, $second->fresh()->store_app_enabled]);
        Livewire::test(EditStore::class, ['record' => $this->store->id])->fillForm(['store_app_enabled' => false])->call('save')->assertHasNoFormErrors();
        $this->assertFalse($this->store->fresh()->store_app_enabled);
        $this->assertTrue($second->fresh()->store_app_enabled, 'the choice per branch is kept');
        Livewire::test(ListStores::class)->assertOk();
    }

    public function test_an_administrator_can_make_a_store_pause_permanent(): void
    {
        $this->app()->postJson("/api/v1/store/branches/{$this->branch->id}/pause", ['reason' => 'busy', 'minutes' => 30])->assertOk();
        $this->actingAsAdmin($this->admin);
        Livewire::test(BranchesRelationManager::class, ['ownerRecord' => $this->store, 'pageClass' => EditStore::class])
            ->assertSee(__('fulfilment.pause_reasons.busy'))
            ->callAction(TestAction::make('keepClosed')->table($this->branch))->assertHasNoActionErrors();
        $this->app()->postJson("/api/v1/store/branches/{$this->branch->id}/resume")->assertStatus(409);
        $this->travel(40)->minutes();
        $this->sweep();
        $this->assertFalse(Branch::find($this->branch->id)->is_accepting_orders);
    }
}
