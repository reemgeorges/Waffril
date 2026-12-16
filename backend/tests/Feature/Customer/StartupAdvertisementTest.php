<?php

namespace Tests\Feature\Customer;

use App\Filament\Resources\StartupAdvertisements\Pages\ManageStartupAdvertisements;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Product;
use App\Models\StartupAdvertisement;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\AdminAccessSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * WAFFRLI (2026-12-16) — startup advertisement: scheduling, priority,
 * destination resolution to a branch of the customer's city, catalog
 * availability, API contract, and the Filament resource with permissions.
 */
class StartupAdvertisementTest extends CustomerTestCase
{
    protected string $token;

    protected User $damascus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->damascus = $this->demoCustomer(1);
        $this->token = $this->loginCustomer($this->damascus);
    }

    protected function store(string $slug = 'demo-shami-grill'): Store
    {
        return Store::where('slug', $slug)->firstOrFail();
    }

    protected function ad(array $attributes = [], bool $withFile = true): StartupAdvertisement
    {
        $image = $attributes['image'] ?? 'advertisements/ad-'.uniqid().'.webp';
        if ($withFile) {
            Storage::disk('public')->put($image, 'image-bytes');
        }

        return StartupAdvertisement::create(array_merge([
            'image' => $image, 'destination_type' => 'store', 'destination_id' => $this->store()->id,
            'is_active' => true, 'priority' => 0,
        ], $attributes, ['image' => $image]));
    }

    protected function current(?string $token = null): ?array
    {
        return $this->api($token ?? $this->token)->getJson('/api/v1/customer/startup-advertisement')->assertOk()
            ->assertJsonPath('status', true)->json('data.advertisement');
    }

    protected function cityBranchOf(Store $store, User $user): Branch
    {
        $city = $user->addresses()->where('is_default', true)->value('city_id');

        return Branch::where('store_id', $store->id)->where('city_id', $city)->where('is_active', true)->orderBy('id')->firstOrFail();
    }

    public function test_requires_a_customer_and_returns_null_without_an_advertisement(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/customer/startup-advertisement')->assertStatus(401);
        $this->api($this->token)->getJson('/api/v1/customer/startup-advertisement')->assertOk()
            ->assertExactJson(['data' => ['advertisement' => null], 'status' => true, 'error' => null, 'statusCode' => 200]);
    }

    public function test_store_advertisement_contract_and_branch_of_the_customer_city(): void
    {
        $ad = $this->ad();
        $data = $this->current();

        $branch = $this->cityBranchOf($this->store(), $this->damascus);
        $this->assertSame(['id', 'image_url', 'destination_type', 'destination_id', 'store_id', 'branch_id', 'product_id'], array_keys($data));
        $this->assertSame([$ad->id, 'store', $this->store()->id, $this->store()->id, $branch->id, null],
            [$data['id'], $data['destination_type'], $data['destination_id'], $data['store_id'], $data['branch_id'], $data['product_id']]);
        $this->assertMatchesRegularExpression('#^https?://.+/storage/advertisements/ad-.+\.webp$#', $data['image_url'], 'Absolute public URL, no filesystem path.');
        $this->assertStringNotContainsString(storage_path(), $data['image_url']);

        $aleppo = $this->demoCustomer(9);
        $aleppoData = $this->current($this->loginCustomer($aleppo, 'device-aleppo'));
        $this->assertSame($this->cityBranchOf($this->store(), $aleppo)->id, $aleppoData['branch_id']);
        $this->assertNotSame($data['branch_id'], $aleppoData['branch_id'], 'store_id is never used as branch_id.');
    }

    public function test_enabled_window_and_expiry(): void
    {
        $off = $this->ad(['is_active' => false, 'priority' => 0]);
        $future = $this->ad(['starts_at' => now()->addHour(), 'priority' => 1]);
        $expired = $this->ad(['ends_at' => now()->subMinute(), 'priority' => 2]);
        $this->assertNull($this->current());

        $live = $this->ad(['starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'priority' => 3]);
        $this->assertSame($live->id, $this->current()['id']);

        $this->travel(2)->hours();
        $this->assertSame($future->id, $this->current()['id'], 'Scheduled ad starts on time; the live one expired.');
        $this->assertNotContains($this->current()['id'], [$off->id, $expired->id]);
    }

    public function test_priority_then_id_and_fallback_to_the_next_valid_advertisement(): void
    {
        $later = $this->ad(['priority' => 5]);
        $tieFirst = $this->ad(['priority' => 2]);
        $tieSecond = $this->ad(['priority' => 2]);
        $this->assertSame($tieFirst->id, $this->current()['id']);

        $tieFirst->update(['is_active' => false]);
        $this->assertSame($tieSecond->id, $this->current()['id']);

        // Missing image file: skipped.
        Storage::disk('public')->delete($tieSecond->image);
        $this->assertSame($later->id, $this->current()['id']);

        $tieSecond->delete();
        $later->delete();
        $this->assertNull($this->current(), 'Soft-deleted ads are never served.');
    }

    public function test_inactive_deleted_or_out_of_city_destinations_are_skipped(): void
    {
        $fallback = $this->ad(['priority' => 9]);
        $inactive = Store::where('slug', '!=', 'demo-shami-grill')->whereHas('branches', fn ($b) => $b->where('city_id', $this->cityBranchOf($this->store(), $this->damascus)->city_id))->firstOrFail();
        $this->ad(['destination_id' => $inactive->id, 'priority' => 1]);
        $inactive->update(['is_active' => false]);
        $this->ad(['destination_id' => 999999, 'priority' => 2]);
        $this->ad(['destination_type' => 'product', 'destination_id' => 999999, 'priority' => 3]);
        $this->assertSame($fallback->id, $this->current()['id']);

        // A store with branches only in another city.
        $city = $this->damascus->addresses()->where('is_default', true)->value('city_id');
        $elsewhere = Store::whereDoesntHave('branches', fn ($b) => $b->where('city_id', $city))->whereHas('branches')->first();
        if ($elsewhere) {
            $this->ad(['destination_id' => $elsewhere->id, 'priority' => 0]);
            $this->assertSame($fallback->id, $this->current()['id']);
        }

        Branch::where('store_id', $this->store()->id)->where('city_id', $city)->update(['is_active' => false]);
        $this->assertNull($this->current(), 'Store without an active branch in the city.');

        $this->store()->delete();
        $this->assertNull($this->current());
    }

    public function test_product_advertisement_resolves_an_available_branch_of_the_city(): void
    {
        $branch = $this->cityBranchOf($this->store(), $this->damascus);
        $line = BranchProduct::where('branch_id', $branch->id)->where('is_available', true)
            ->whereHas('product', fn ($p) => $p->where('is_active', true))->orderBy('id')->firstOrFail();
        $ad = $this->ad(['destination_type' => 'product', 'destination_id' => $line->product_id]);

        $data = $this->current();
        $this->assertSame(['product', $line->product_id, $line->product_id], [$data['destination_type'], $data['destination_id'], $data['product_id']]);
        $first = BranchProduct::where('product_id', $line->product_id)->where('is_available', true)
            ->whereIn('branch_id', Branch::where('city_id', $branch->city_id)->where('is_active', true)->select('id'))->orderBy('branch_id')->value('branch_id');
        $this->assertSame($first, $data['branch_id']);
        $this->assertSame((int) Branch::find($first)->store_id, $data['store_id']);
        $this->api($this->token)->getJson("/api/v1/customer/branches/{$data['branch_id']}/products/{$data['product_id']}")->assertOk();

        BranchProduct::where('product_id', $line->product_id)->update(['is_available' => false]);
        $this->assertNull($this->current(), 'Not available anywhere in the city.');
        BranchProduct::where('product_id', $line->product_id)->update(['is_available' => true]);
        Product::whereKey($line->product_id)->update(['is_active' => false]);
        $this->assertNull($this->current());
        $this->assertSame(1, StartupAdvertisement::count(), 'Resolution never changes data.');
        $this->assertTrue($ad->fresh()->is_active);
    }

    public function test_customer_without_a_delivery_city_gets_null(): void
    {
        $this->ad();
        $user = $this->demoCustomer(2);
        $token = $this->loginCustomer($user, 'device-2');
        $user->addresses()->delete();
        $this->assertNull($this->current($token));
    }

    protected function admin(array $permissions): Admin
    {
        (new AdminAccessSeeder)->run();
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->givePermissionTo($permissions);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $admin;
    }

    public function test_admin_creates_validates_activates_and_deletes_with_content_permission(): void
    {
        $this->actingAs($this->admin(['content.manage']), 'admin_web');
        $page = fn () => Livewire::test(ManageStartupAdvertisements::class)->assertOk();

        $page()->callAction(TestAction::make('create'), [
            'image' => UploadedFile::fake()->image('ad.webp', 1080, 1350),
            'destination_type' => 'product', 'destination_id' => 999999, 'priority' => 1, 'is_active' => true,
        ])->assertHasFormErrors(['destination_id']);

        $page()->callAction(TestAction::make('create'), [
            'image' => UploadedFile::fake()->image('ad.webp', 1080, 1350),
            'destination_type' => 'store', 'destination_id' => $this->store()->id, 'priority' => 1,
            'starts_at' => now()->addDay()->format('Y-m-d H:i'), 'ends_at' => now()->format('Y-m-d H:i'), 'is_active' => true,
        ])->assertHasFormErrors(['ends_at']);

        $page()->callAction(TestAction::make('create'), [
            'image' => UploadedFile::fake()->image('ad.webp', 1080, 1350),
            'destination_type' => 'store', 'destination_id' => $this->store()->id, 'priority' => 1, 'is_active' => true,
        ])->assertHasNoFormErrors();
        $ad = StartupAdvertisement::sole();
        Storage::disk('public')->assertExists($ad->image);
        $this->assertStringStartsWith('advertisements/', $ad->image);

        Livewire::test(ManageStartupAdvertisements::class)->callAction(TestAction::make('deactivate')->table($ad));
        $this->assertFalse($ad->fresh()->is_active);
        Livewire::test(ManageStartupAdvertisements::class)->callAction(TestAction::make('activate')->table($ad));
        $this->assertTrue($ad->fresh()->is_active);

        // The customer API (it resets the auth guards, so it runs after the panel actions).
        $this->assertSame($ad->id, $this->current()['id']);
        $this->actingAs(Admin::query()->latest('id')->first(), 'admin_web');
        Livewire::test(ManageStartupAdvertisements::class)->callAction(TestAction::make('delete')->table($ad));
        $this->assertSoftDeleted($ad);
        $this->assertNull($this->current());
    }

    public function test_admins_without_content_permission_cannot_manage(): void
    {
        $this->actingAs($this->admin(['orders.view']), 'admin_web');
        $this->get('/admin/startup-advertisements')->assertForbidden();
        Livewire::test(ManageStartupAdvertisements::class)->assertForbidden();
    }

    public function test_labels_in_both_languages(): void
    {
        $this->assertSame('Startup Advertisements', __('admin.resources.startup_advertisement.plural', [], 'en'));
        $this->assertSame('الإعلانات المنبثقة', __('admin.resources.startup_advertisement.plural', [], 'ar'));
    }
}
