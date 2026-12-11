<?php

namespace Tests\Feature\Admin;

use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Models\User;
use App\Support\Demo\DemoData;
use Database\Seeders\Essential\DefaultPlusPlanSeeder;
use Tests\Support\WaffrliFixtures;

class ArchiveOtherPlusPlansTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    public function test_preview_and_archive_preserve_default_settings_and_demo_history(): void
    {
        $this->seed(DefaultPlusPlanSeeder::class);
        $keep = PlusPlan::where('code', PlusPlan::DEFAULT_CODE)->firstOrFail();
        $keep->update(['is_active' => true, 'display_price' => '123', 'default_duration_days' => 45]);
        $demo = PlusPlan::create(['code' => 'demo-old', 'name' => ['en' => 'Old', 'ar' => 'قديمة'], 'is_active' => true]);
        $other = PlusPlan::create(['code' => 'legacy-old', 'name' => ['en' => 'Legacy', 'ar' => 'سابقة'], 'is_active' => false]);
        $history = PlusRequest::create(['user_id' => $this->customer()->id, 'type' => PlusRequest::TYPE_NEW, 'requested_plan_id' => $demo->id, 'status' => PlusRequest::STATUS_APPROVED]);
        $user = (new User)->forceFill(['email' => 'customer-test@demo.waffrli.test']);
        $this->assertSame([$demo->id], DemoData::plansFor(PlusPlan::query(), $user)->where('is_active', true)->pluck('id')->all());
        $this->artisan('waffrli:plus-single-plan')->assertSuccessful();
        $this->assertSame(3, PlusPlan::count());
        $this->artisan('waffrli:plus-single-plan', ['--apply' => true])->assertSuccessful();
        $this->assertSame([$keep->id], PlusPlan::query()->pluck('id')->all());
        $this->assertSame(3, PlusPlan::withTrashed()->count());
        $this->assertTrue(PlusPlan::withTrashed()->findOrFail($demo->id)->trashed());
        $this->assertTrue(PlusPlan::withTrashed()->findOrFail($other->id)->trashed());
        $this->assertSame($demo->id, $history->fresh()->requestedPlan->id);
        $this->assertSame('123.0000', $keep->fresh()->display_price);
        $this->assertSame(45, $keep->fresh()->default_duration_days);
        $this->assertSame([$keep->id], DemoData::plansFor(PlusPlan::query(), $user)->where('is_active', true)->pluck('id')->all());
        $this->assertSame([$keep->id], DemoData::plansFor(PlusPlan::query(), null)->where('is_active', true)->pluck('id')->all());
        $this->artisan('waffrli:plus-single-plan', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, PlusPlan::count());
    }

    public function test_archive_refuses_inactive_default_and_pending_requests(): void
    {
        $this->seed(DefaultPlusPlanSeeder::class);
        $keep = PlusPlan::where('code', PlusPlan::DEFAULT_CODE)->firstOrFail();
        $old = PlusPlan::create(['code' => 'demo-old', 'name' => ['en' => 'Old', 'ar' => 'قديمة'], 'is_active' => true]);
        $this->artisan('waffrli:plus-single-plan', ['--apply' => true])->assertFailed();
        $keep->update(['is_active' => true]);
        PlusRequest::create(['user_id' => $this->customer()->id, 'type' => PlusRequest::TYPE_NEW, 'requested_plan_id' => $old->id]);
        $this->artisan('waffrli:plus-single-plan', ['--apply' => true])->assertFailed();
        $this->assertTrue($old->fresh()->is_active);
        $this->assertSame(2, PlusPlan::count());
    }
}
