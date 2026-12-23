<?php

namespace Tests\Feature\Admin;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\MarketingBroadcasts\Pages\ListMarketingBroadcasts;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\MarketingBroadcast;
use App\Models\PlusCycle;
use App\Models\User;
use App\Services\Notifications\MarketingBroadcastService;
use App\Services\Push\DeviceTokenService;
use App\Services\Push\FakePushTransport;
use Filament\Facades\Filament;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Livewire;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * 2026-12-23 — marketing audiences: any combination of regular customers,
 * active PLUS customers (the pricing rule: an active cycle right now) and
 * drivers, plus the presets "all customers" and "everyone". Recipients are
 * unique, resolved at delivery time, and never sent twice.
 * Demo data: customers 1 and 2 have an active PLUS cycle; customer 3 only an
 * expired one (a regular customer).
 */
class MarketingAudienceGroupsTest extends CustomerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        FakePushTransport::reset();
        config(['waffrli.push.driver' => 'fake', 'waffrli.push.skip_when_online' => false]);
    }

    private function sender(): Admin
    {
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->givePermissionTo('notifications.marketing');

        return $admin;
    }

    private function send(array $extra = []): MarketingBroadcast
    {
        return app(MarketingBroadcastService::class)->create($this->sender(), array_merge([
            'title' => ['ar' => 'عرض', 'en' => 'Offer'], 'body' => ['ar' => 'نص', 'en' => 'Text'],
        ], $extra))->fresh();
    }

    /** @return array{users: list<int>, drivers: list<int>} who received this broadcast */
    private function receivers(MarketingBroadcast $broadcast): array
    {
        $rows = DatabaseNotification::query()->where('type', 'marketing.message')->where('data->marketing_broadcast_id', $broadcast->id)->get();

        return [
            'users' => $rows->where('notifiable_type', (new User)->getMorphClass())->pluck('notifiable_id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
            'drivers' => $rows->where('notifiable_type', (new Driver)->getMorphClass())->pluck('notifiable_id')->map(fn ($id) => (int) $id)->sort()->values()->all(),
        ];
    }

    private function activeCustomerIds(): array
    {
        return User::query()->whereNull('anonymized_at')->where('is_active', true)->where('account_status', '!=', User::ACCOUNT_SUSPENDED)
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function plusIds(): array
    {
        return [$this->demoCustomer(1)->id, $this->demoCustomer(2)->id];
    }

    private function driverIds(): array
    {
        return Driver::query()->where('is_active', true)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_every_audience_combination_reaches_exactly_its_groups_once(): void
    {
        $plus = $this->plusIds();
        sort($plus);
        $regular = array_values(array_diff($this->activeCustomerIds(), $plus));
        $all = $this->activeCustomerIds();
        $drivers = $this->driverIds();
        $this->assertContains($this->demoCustomer(3)->id, $regular, 'An expired PLUS membership is a regular customer.');

        $cases = [
            'regular only' => [['regular_customers'], $regular, []],
            'plus only' => [['plus_customers'], $plus, []],
            'regular + plus' => [['regular_customers', 'plus_customers'], $all, []],
            'drivers only' => [['drivers'], [], $drivers],
            'plus + drivers' => [['plus_customers', 'drivers'], $plus, $drivers],
            'regular + drivers' => [['regular_customers', 'drivers'], $regular, $drivers],
            'all customers + drivers' => [['all_customers', 'drivers'], $all, $drivers],
            'all customers preset' => [['all_customers'], $all, []],
            'everyone preset' => [['everyone'], $all, $drivers],
            'overlapping selection' => [['everyone', 'plus_customers', 'all_customers'], $all, $drivers],
        ];
        foreach ($cases as $label => [$selection, $users, $driverIds]) {
            $estimate = app(MarketingBroadcastService::class)->estimate($selection);
            $this->assertSame(count($users) + count($driverIds), $estimate['total'], "estimate: {$label}");

            $broadcast = $this->send(['audiences' => $selection]);
            $got = $this->receivers($broadcast);
            $this->assertSame($users, $got['users'], $label);
            $this->assertSame($driverIds, $got['drivers'], $label);
            $this->assertSame(count($users) + count($driverIds), $broadcast->recipients_count, $label);
            $this->assertSame(array_sum($broadcast->audience_counts), $broadcast->recipients_count, $label);
        }
    }

    public function test_recipient_type_stays_compatible_and_audiences_are_recorded(): void
    {
        $this->assertSame(MarketingBroadcast::RECIPIENTS_BOTH, $this->send(['audiences' => ['plus_customers', 'drivers']])->recipient_type);
        $this->assertSame(MarketingBroadcast::RECIPIENTS_DRIVERS, $this->send(['audiences' => ['drivers']])->recipient_type);
        $legacy = $this->send(['recipient_type' => 'both']);
        $this->assertSame(['regular_customers', 'plus_customers', 'drivers'], $legacy->audiences);
        $this->expectException(BusinessRuleException::class);
        $this->send(['audiences' => ['vip']]);
    }

    public function test_a_scheduled_message_resolves_plus_eligibility_when_it_is_sent(): void
    {
        $broadcast = $this->send(['audiences' => ['plus_customers'], 'scheduled_for' => now()->addHour()->toIso8601String()]);
        $this->assertSame(MarketingBroadcast::STATUS_QUEUED, $broadcast->status, 'Not sent before its time (the sync queue ran the job early).');
        $this->assertSame(0, $broadcast->recipients_count);

        // Customer 1's PLUS expires before the send time.
        PlusCycle::query()->where('user_id', $this->demoCustomer(1)->id)->where('status', PlusCycle::STATUS_ACTIVE)->update(['ends_at' => now()->addMinutes(30)]);
        $this->travel(2)->hours();
        $this->artisan('waffrli:marketing-dispatch-due')->assertSuccessful();

        $broadcast->refresh();
        $this->assertSame(MarketingBroadcast::STATUS_SENT, $broadcast->status);
        $this->assertSame([$this->demoCustomer(2)->id], $this->receivers($broadcast)['users']);
    }

    public function test_a_retried_job_never_sends_twice_and_tokens_are_counted_once(): void
    {
        config(['waffrli.push.enabled' => true, 'queue.default' => 'sync']);
        $tokens = app(DeviceTokenService::class);
        $tokens->register($this->demoCustomer(1), ['token' => 'fcm-plus-a-'.str_repeat('a', 30), 'platform' => 'android', 'device_id' => 'p1']);
        $tokens->register($this->demoCustomer(1), ['token' => 'fcm-plus-b-'.str_repeat('b', 30), 'platform' => 'ios', 'device_id' => 'p2']);
        // The same token registered again (app reinstall) is the same device, not a second one.
        $tokens->register($this->demoCustomer(2), ['token' => 'fcm-plus-c-'.str_repeat('c', 30), 'platform' => 'android', 'device_id' => 'p3']);
        $tokens->register($this->demoCustomer(2), ['token' => 'fcm-plus-c-'.str_repeat('c', 30), 'platform' => 'android', 'device_id' => 'p3']);

        $broadcast = $this->send(['audiences' => ['plus_customers']]);
        // A customer keeps one live device (the latest), and a re-registered token is one row: 2 pushes.
        $this->assertSame(2, $broadcast->push_queued_count, 'One push per unique active token.');
        $this->assertCount(2, $this->receivers($broadcast)['users']);

        // A retried / re-dispatched job: the broadcast is back to queued (worker crash after claiming).
        MarketingBroadcast::query()->whereKey($broadcast->id)->update(['status' => MarketingBroadcast::STATUS_QUEUED]);
        app(MarketingBroadcastService::class)->deliver($broadcast->fresh());
        $broadcast->refresh();
        $this->assertCount(2, $this->receivers($broadcast)['users'], 'Nobody receives it twice.');
        $this->assertSame(2, $broadcast->skipped_already_sent_count);
        $this->assertSame(2, DatabaseNotification::query()->where('data->marketing_broadcast_id', $broadcast->id)->count());
    }

    public function test_the_admin_form_sends_to_the_selected_groups_with_a_count_preview(): void
    {
        $admin = $this->sender();
        $this->actingAs($admin, 'admin_web');
        Livewire::test(ListMarketingBroadcasts::class)
            ->callAction('send', [
                'title' => ['ar' => 'عرض', 'en' => 'Offer'], 'body' => ['ar' => 'نص', 'en' => 'Text'],
                'audiences' => ['plus_customers', 'drivers'], 'audience' => MarketingBroadcast::AUDIENCE_ALL,
            ])->assertHasNoFormErrors()
            ->assertSee(__('admin.marketing.groups.plus_customers'));
        $broadcast = MarketingBroadcast::query()->latest('id')->firstOrFail();
        $this->assertSame(['plus_customers', 'drivers'], $broadcast->audiences);
        $this->assertSame(count($this->plusIds()) + count($this->driverIds()), $broadcast->recipients_count);
    }
}
