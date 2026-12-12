<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\PlusPlans\PlusPlanResource;
use App\Models\PlusPlan;
use App\Policies\PlusPlanPolicy;
use Database\Seeders\Essential\DefaultPlusPlanSeeder;

class DefaultPlusPlanTest extends AdminPanelTestCase
{
    public function test_seeder_is_idempotent_and_preserves_existing_demo_plans_and_edits(): void
    {
        $demo = PlusPlan::create(['code' => 'demo-existing', 'name' => ['en' => 'Existing', 'ar' => 'قائمة'], 'is_active' => true]);
        $this->seed(DefaultPlusPlanSeeder::class);
        $plan = PlusPlan::where('code', PlusPlan::DEFAULT_CODE)->firstOrFail();
        $this->assertFalse($plan->is_active);
        $plan->update(['display_price' => '123', 'default_duration_days' => 45, 'is_active' => true]);
        $this->seed(DefaultPlusPlanSeeder::class);
        $this->assertSame(1, PlusPlan::where('code', PlusPlan::DEFAULT_CODE)->count());
        $this->assertSame(45, $plan->fresh()->default_duration_days);
        $this->assertSame('123.0000', $plan->fresh()->display_price);
        $this->assertTrue($demo->fresh()->is_active);
        $this->assertSame([$plan->id], PlusPlanResource::getEloquentQuery()->pluck('id')->all());
        $admin = $this->superAdmin();
        $policy = app(PlusPlanPolicy::class);
        $this->assertFalse($policy->create($admin));
        $this->assertFalse($policy->delete($admin, $plan));
        $this->assertTrue($policy->update($admin, $plan));
        $this->assertFalse($policy->update($admin, $demo));
        $this->assertArrayNotHasKey('create', PlusPlanResource::getPages());
    }
}
