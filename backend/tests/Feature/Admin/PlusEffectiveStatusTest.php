<?php

namespace Tests\Feature\Admin;

use App\Filament\Support\PlusStatus;
use App\Models\PlusCycle;
use App\Models\PlusMembership;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Services\Plus\PlusService;
use Tests\Support\WaffrliFixtures;

class PlusEffectiveStatusTest extends AdminPanelTestCase
{
    use WaffrliFixtures;

    private function cycle(): PlusCycle
    {
        $this->usd();
        $plan = PlusPlan::create(['code' => 'expiry-test', 'name' => ['en' => 'PLUS', 'ar' => 'بلس'], 'default_duration_days' => 10]);
        $user = $this->customer();
        return app(PlusService::class)->approveNew(PlusRequest::create(['user_id' => $user->id, 'type' => 'new', 'requested_plan_id' => $plan->id]), $this->superAdmin(), PlusMembership::POLICY_MONTHLY);
    }

    private function membershipApi(PlusCycle $cycle)
    {
        $this->app['auth']->forgetGuards();
        return $this->withToken($cycle->user->createToken('plus-test', ['user', '*'])->plainTextToken)->getJson('/api/v1/customer/plus/membership');
    }

    public function test_elapsed_cycle_is_expired_even_before_the_scheduler_and_renewal_state_is_preserved(): void
    {
        $cycle = $this->cycle();
        $this->membershipApi($cycle)->assertOk()->assertJsonPath('data.membership.status', 'active')->assertJsonPath('data.membership.current_cycle.id', $cycle->id);
        $this->travelTo($cycle->ends_at->copy());
        $m = $cycle->membership()->firstOrFail();
        $this->assertSame('active', $m->status);
        $this->assertSame('expired', $m->effective_status);
        $this->assertSame('expired', PlusStatus::for($cycle->user()->firstOrFail())['state']);
        $this->assertTrue(PlusMembership::query()->effectiveStatus('expired')->whereKey($m->id)->exists());
        $this->assertFalse(PlusMembership::query()->effectiveStatus('active')->whereKey($m->id)->exists());
        $this->membershipApi($cycle)->assertOk()->assertJsonPath('data.membership.status', 'expired')->assertJsonPath('data.membership.membership_status', 'active')
            ->assertJsonPath('data.membership.current_cycle', null)->assertJsonPath('data.membership.has_active_cycle', false)->assertJsonPath('data.membership.past_cycles.0.status', 'expired');
        $this->assertSame('active', $cycle->fresh()->status, 'Display must not mutate cycle history.');
        // The existing renewal workflow still sees the logical active membership.
        $next = app(PlusService::class)->approveRenewal(PlusRequest::create(['user_id' => $cycle->user_id, 'type' => 'renew']), $this->superAdmin());
        app(PlusService::class)->syncCycles(now());
        $this->assertSame('active', $next->fresh()->status);
        $this->membershipApi($cycle)->assertOk()->assertJsonPath('data.membership.status', 'active')->assertJsonPath('data.membership.current_cycle.id', $next->id);
    }

    public function test_cancelled_membership_keeps_existing_benefits_until_cycle_end(): void
    {
        $cycle = $this->cycle();
        app(PlusService::class)->approveCancellation(PlusRequest::create(['user_id' => $cycle->user_id, 'type' => 'cancel']), $this->superAdmin(), null, false);
        $this->membershipApi($cycle)->assertOk()->assertJsonPath('data.membership.status', 'cancelled')->assertJsonPath('data.membership.has_active_cycle', true);
        $this->travelTo($cycle->ends_at->copy());
        $this->membershipApi($cycle)->assertOk()->assertJsonPath('data.membership.current_cycle', null)->assertJsonPath('data.membership.has_active_cycle', false);
        $this->assertSame('cancelled', $cycle->membership()->firstOrFail()->status);
    }
}
