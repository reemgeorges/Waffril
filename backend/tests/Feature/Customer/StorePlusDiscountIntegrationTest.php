<?php

namespace Tests\Feature\Customer;

use App\Filament\Resources\PlusPlans\Pages\EditPlusPlan;
use App\Filament\Resources\PlusPlans\Pages\ListPlusPlans;
use App\Filament\Resources\PlusPlans\PlusPlanResource;
use App\Filament\Resources\PlusPlans\RelationManagers\StoreDiscountsRelationManager;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Filament\Resources\Stores\Pages\ListStores;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Currency;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PlusCycleDiscount;
use App\Models\PlusMembership;
use App\Models\PlusPlan;
use App\Models\PlusRequest;
use App\Models\PlusStoreDiscount;
use App\Models\Store;
use App\Models\User;
use App\Services\Order\OrderPricingService;
use App\Services\Plus\PlusService;
use App\Services\Plus\StorePlusDiscounts;
use App\Support\Money\Money;
use Brick\Math\RoundingMode;
use Database\Seeders\AdminAccessSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * WAFFRLI PLUS (2026-12-11): a store's PLUS percentage and the plan's store
 * discount are ONE record (plus_store_discounts). Store Management, PLUS
 * Management, the catalog badge and checkout all read it.
 */
class StorePlusDiscountIntegrationTest extends CustomerTestCase
{
    protected PlusPlan $plan;

    protected Admin $staff;

    protected function setUp(): void
    {
        parent::setUp();
        (new AdminAccessSeeder)->run();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->plan = PlusPlan::query()->where('code', PlusPlan::DEFAULT_CODE)->first()
            ?? PlusPlan::create(['code' => PlusPlan::DEFAULT_CODE, 'name' => ['ar' => 'وفرلي بلس', 'en' => 'WAFFRLI PLUS'], 'free_deliveries_per_cycle' => 2, 'display_price' => 5, 'is_active' => true]);
        $this->plan->forceFill(['is_active' => true])->save();
        $this->service()->flush();   // the seeding above may have resolved another plan
        $this->staff = $this->admin();
        $this->actingAs($this->staff, 'admin_web');
    }

    protected function admin(): Admin
    {
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);

        return $admin;
    }

    protected function service(): StorePlusDiscounts
    {
        return app(StorePlusDiscounts::class);
    }

    /** Stores with sellable demo products in the demo member's city. */
    protected function branchFor(User $user, array $except = []): Branch
    {
        $city = $user->addresses()->where('is_default', true)->firstOrFail()->city_id;

        return Branch::query()->where('city_id', $city)->where('is_active', true)->whereNotIn('store_id', $except)
            ->whereHas('store', fn ($q) => $q->where('is_active', true))
            ->get()->first(fn (Branch $b) => $this->line($b) !== null) ?? $this->fail('No suitable demo branch.');
    }

    protected function line(Branch $branch): ?BranchProduct
    {
        return BranchProduct::query()->where('branch_id', $branch->id)->where('is_available', true)
            ->whereHas('product', fn ($q) => $q->where('is_active', true)
                ->whereDoesntHave('optionGroups', fn ($g) => $g->where('is_active', true)->where('min_select', '>', 0)))
            ->orderBy('id')->first();
    }

    protected function price(User $user, Branch $branch, int $quantity = 2): array
    {
        return app(OrderPricingService::class)->price($user, $branch, [['branch_product_id' => $this->line($branch)->id, 'quantity' => $quantity]],
            Currency::query()->default()->firstOrFail(), $user->addresses()->where('is_default', true)->first(), false);
    }

    /** A demo customer without any PLUS membership (not in $except). */
    protected function freeCustomer(array $except = []): User
    {
        foreach (range(2, 10) as $n) {
            $user = $this->demoCustomer($n);
            if (! in_array($user->id, $except, true) && $user->is_active && ! $user->isSuspended() && ! PlusMembership::query()->where('user_id', $user->id)->exists() && ! PlusRequest::query()->where('user_id', $user->id)->exists()) {
                return $user;
            }
        }
        $this->fail('No demo customer without a membership.');
    }

    /** A customer with an ACTIVE PLUS cycle created now (so it snapshots the current plan rows). */
    protected function newMember(): User
    {
        $user = $this->freeCustomer();
        $request = PlusRequest::create(['user_id' => $user->id, 'type' => 'new', 'requested_plan_id' => $this->plan->id]);
        app(PlusService::class)->approveNew($request, $this->admin(), PlusMembership::POLICY_MONTHLY);

        return $user;
    }

    protected function rows(Store $store)
    {
        return PlusStoreDiscount::query()->where('plus_plan_id', $this->plan->id)->where('store_id', $store->id)->get();
    }

    protected function saveFromStoreForm(Store $store, string|int|float $percent): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->staff, 'admin_web');   // API calls in the same test switch the guard
        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->fillForm(['plus_discount_percent' => $percent])->call('save')->assertHasNoFormErrors();
        $this->service()->flush();
    }

    public function test_a_store_discount_set_in_store_management_joins_the_plus_plan_and_both_screens_agree(): void
    {
        $store = $this->branchFor($this->demoCustomer(10))->store;
        $this->assertSame(0, $this->plan->activeStoreDiscounts()->count());
        $before = ['plans' => PlusPlan::count()];

        $this->saveFromStoreForm($store, 5);

        $this->assertSame($before['plans'], PlusPlan::count(), 'No plan is created.');
        $row = $this->rows($store)->sole();
        $this->assertSame($this->service()->plan()->id, $row->plus_plan_id, 'Attached to the active plan, resolved dynamically.');
        $this->assertSame('percent', $row->discount_type);
        $this->assertSame('5', StorePlusDiscounts::clean((string) $row->discount_value));
        $this->assertTrue($row->is_active);

        // PLUS Management: the plan card counts the store and the "no store discounts" label is gone.
        $card = Livewire::test(ListPlusPlans::class)->assertCanSeeTableRecords([$this->plan]);
        $this->assertSame(1, $this->plan->loadCount('activeStoreDiscounts')->active_store_discounts_count);
        $this->assertNotSame(trans_choice('admin.table.store_discounts_count', 0, ['count' => 0]), trans_choice('admin.table.store_discounts_count', 1, ['count' => 1]));
        $card->assertTableColumnStateSet('active_store_discounts_count', 1, $this->plan);

        // The participating-stores indicator lists the store and its percentage.
        $html = view('filament.plus.participating-stores', ['discounts' => $this->plan->activeStoreDiscounts()->with('store')->get(), 'editUrl' => PlusPlanResource::getUrl('edit', ['record' => $this->plan])])->render();
        $this->assertStringContainsString(e($store->getTranslation('name', app()->getLocale())), $html);
        $this->assertStringContainsString('5%', $html);

        // Store Management: the badge text and the form field.
        $this->assertSame('5', $store->fresh()->plusDiscountPercentText());
        Livewire::test(ListStores::class)->assertCanSeeTableRecords([$store]);
        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])->assertSchemaStateSet(['plus_discount_percent' => '5']);
    }

    public function test_changing_the_percentage_updates_the_same_row_and_both_screens_show_it(): void
    {
        $store = $this->branchFor($this->demoCustomer(10))->store;
        $this->saveFromStoreForm($store, 5);
        $id = $this->rows($store)->sole()->id;

        $this->saveFromStoreForm($store, 10);
        $rows = $this->rows($store);
        $this->assertCount(1, $rows);
        $this->assertSame($id, $rows->first()->id, 'Updated in place, never duplicated.');
        $this->assertSame('10', StorePlusDiscounts::clean((string) $rows->first()->discount_value));
        $this->assertSame('10', $store->fresh()->plusDiscountPercentText());
        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])->assertSchemaStateSet(['plus_discount_percent' => '10']);
        $this->assertStringContainsString('10%', view('filament.plus.participating-stores', ['discounts' => $this->plan->activeStoreDiscounts()->with('store')->get(), 'editUrl' => '#'])->render());

        // And the other direction: edited in PLUS Management, shown in Store Management.
        Livewire::test(StoreDiscountsRelationManager::class, ['ownerRecord' => $this->plan, 'pageClass' => EditPlusPlan::class])
            ->assertCanSeeTableRecords([$rows->first()]);
        $rows->first()->forceFill(['discount_value' => '12.5'])->save();
        $this->service()->flush();
        $this->assertSame('12.5', $store->fresh()->plusDiscountPercentText());
        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])->assertSchemaStateSet(['plus_discount_percent' => '12.5']);
    }

    public function test_checkout_pricing_follows_the_authoritative_row_for_new_and_existing_cycles(): void
    {
        $member = $this->newMember();                       // cycle created BEFORE any store discount
        $branch = $this->branchFor($member);
        $store = $branch->store;
        $this->assertTrue($this->price($member, $branch)['plus_discount_amount']->isZero(), 'No discount yet.');

        $this->saveFromStoreForm($store, 5);
        $five = $this->price($member, $branch);
        $this->assertSame('5', $five['plus_discount_percent']);
        $this->assertTrue($five['plus_discount_amount']->isEqualTo(Money::roundTo($five['subtotal']->multipliedBy('5')->dividedBy(100, 8, RoundingMode::HALF_UP), Currency::query()->default()->firstOrFail()->decimals)));

        // A cycle confirmed AFTER the store discount snapshots it; later edits still apply live.
        $later = $this->freeCustomer([$member->id]);
        app(PlusService::class)->approveNew(PlusRequest::create(['user_id' => $later->id, 'type' => 'new', 'requested_plan_id' => $this->plan->id]), $this->admin(), PlusMembership::POLICY_MONTHLY);
        $this->assertTrue(PlusCycleDiscount::query()->whereHas('cycle', fn ($q) => $q->where('user_id', $later->id))->where('store_id', $store->id)->exists());

        $this->saveFromStoreForm($store, 10);
        foreach ([$member, $later] as $user) {
            $priced = $this->price($user, $branch);
            $this->assertSame('10', $priced['plus_discount_percent'], 'Existing and snapshotted cycles both follow the 10%.');
            $this->assertTrue($priced['plus_discount_amount']->isPositive());
        }

        // Disabled: nobody gets it, whichever cycle they hold.
        $this->saveFromStoreForm($store, 0);
        foreach ([$member, $later] as $user) {
            $priced = $this->price($user, $branch);
            $this->assertTrue($priced['plus_discount_amount']->isZero());
            $this->assertNull($priced['plus_discount_percent']);
        }
    }

    public function test_a_real_checkout_applies_the_discount_and_snapshots_it_on_the_order(): void
    {
        $member = $this->newMember();
        $branch = $this->branchFor($member);
        $this->saveFromStoreForm($branch->store, 10);
        $token = $this->loginCustomer($member);
        $line = $this->line($branch);

        $cart = $this->api($token)->postJson('/api/v1/customer/cart/items', ['branch_id' => $branch->id, 'product_id' => $line->product_id, 'quantity' => 2])->assertOk()->json('data.cart');
        $preview = $this->api($token)->getJson("/api/v1/customer/carts/{$cart['id']}")->assertOk()->json('data.cart.preview');
        $this->assertSame('10', $preview['plus_discount_percent']);

        $data = $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cart['id']}/checkout", [])->assertOk()->json('data.order');
        $this->assertSame('10', $data['amounts']['plus_discount_percent']);
        $this->assertSame($preview['total'], $data['amounts']['total']);

        // The order keeps its figures when the store later changes or switches the discount off.
        $this->saveFromStoreForm($branch->store, 0);
        $this->assertSame($data['amounts'], $this->api($token)->getJson("/api/v1/customer/orders/{$data['id']}")->assertOk()->json('data.order.amounts'));
    }

    public function test_switching_the_discount_off_removes_the_store_from_the_plan_and_shows_the_empty_state(): void
    {
        $store = $this->branchFor($this->demoCustomer(10))->store;
        $this->saveFromStoreForm($store, 5);
        $this->saveFromStoreForm($store, 0);

        $row = $this->rows($store)->sole();
        $this->assertFalse($row->is_active, 'Kept for re-enabling, but switched off.');
        $this->assertSame(0, $this->plan->activeStoreDiscounts()->count());
        $this->assertNull($store->fresh()->plusDiscountPercentText());
        Livewire::test(ListPlusPlans::class)->assertTableColumnStateSet('active_store_discounts_count', 0, $this->plan);
        $this->assertStringContainsString(__('admin.plus.participating_stores_empty'), view('filament.plus.participating-stores', ['discounts' => $this->plan->activeStoreDiscounts()->get(), 'editUrl' => '#'])->render());
        $this->assertSame('لا خصومات متاجر', trans_choice('admin.table.store_discounts_count', 0, ['count' => 0], 'ar'));

        // Turning it back on re-uses the same row.
        $this->saveFromStoreForm($store, 7);
        $this->assertCount(1, $this->rows($store));
        $this->assertSame(1, $this->plan->activeStoreDiscounts()->count());
    }

    public function test_repeating_the_same_discount_never_duplicates_and_many_stores_can_participate(): void
    {
        // Several stores in one city: Damascus (the Homs regional stores were removed 2026-12-12).
        $member = $this->demoCustomer(1);
        $first = $this->branchFor($member)->store;
        $second = $this->branchFor($member, [$first->id])->store;

        foreach (range(1, 4) as $i) {
            $this->saveFromStoreForm($first, 5);
            $this->service()->set($first, 5);
        }
        $this->saveFromStoreForm($second, 8);

        $this->assertCount(1, $this->rows($first));
        $this->assertCount(1, $this->rows($second));
        $this->assertSame(2, PlusStoreDiscount::query()->where('plus_plan_id', $this->plan->id)->count());
        Livewire::test(ListPlusPlans::class)->assertTableColumnStateSet('active_store_discounts_count', 2, $this->plan);
        $html = view('filament.plus.participating-stores', ['discounts' => $this->plan->activeStoreDiscounts()->with('store')->get(), 'editUrl' => '#'])->render();
        $this->assertStringContainsString('5%', $html);
        $this->assertStringContainsString('8%', $html);

        // Saving a form with an unchanged value never touches the row.
        $stamp = $this->rows($first)->first()->updated_at;
        $this->travel(5)->minutes();
        $this->saveFromStoreForm($first, 5);
        $this->assertEquals($stamp, $this->rows($first)->first()->updated_at);
    }

    public function test_a_store_discount_never_touches_memberships_cycles_requests_orders_or_public_offers(): void
    {
        $member = $this->newMember();
        $branch = $this->branchFor($member);
        $store = $branch->store;
        $outsider = $this->freeCustomer([$member->id]);
        Offer::query()->currentlyActive()->where('store_id', $store->id)->count();   // public offers keep working below

        $snapshot = fn () => [
            DB::table('plus_memberships')->orderBy('id')->get()->toArray(), DB::table('plus_cycles')->orderBy('id')->get()->toArray(),
            DB::table('plus_requests')->orderBy('id')->get()->toArray(), DB::table('orders')->orderBy('id')->get()->toArray(),
            DB::table('plus_cycle_discounts')->orderBy('id')->get()->toArray(), DB::table('order_payments')->orderBy('id')->get()->toArray(),
        ];
        $nonMemberBefore = $this->price($outsider, $branch);
        $before = $snapshot();

        $this->saveFromStoreForm($store, 5);
        $this->saveFromStoreForm($store, 10);
        $this->saveFromStoreForm($store, 0);

        $this->assertEquals($before, $snapshot(), 'Memberships, cycles, requests, orders, payments and cycle snapshots are untouched.');
        $nonMemberAfter = $this->price($outsider, $branch);
        $this->assertTrue($nonMemberAfter['plus_discount_amount']->isZero());
        $this->assertTrue($nonMemberAfter['offer_discount_total']->isEqualTo($nonMemberBefore['offer_discount_total']), 'Public offers behave exactly as before for non-members.');
        $this->assertTrue($nonMemberAfter['total']->isEqualTo($nonMemberBefore['total']));
    }

    public function test_reconciliation_copies_only_missing_legacy_percentages_and_is_idempotent(): void
    {
        $member = $this->demoCustomer(1);
        $legacyOnly = $this->branchFor($member)->store;
        $explicit = $this->branchFor($member, [$legacyOnly->id])->store;
        $none = $this->branchFor($member, [$legacyOnly->id, $explicit->id])->store;

        DB::table('stores')->where('id', $legacyOnly->id)->update(['plus_discount_percent' => 7]);
        DB::table('stores')->where('id', $explicit->id)->update(['plus_discount_percent' => 9]);
        PlusStoreDiscount::create(['plus_plan_id' => $this->plan->id, 'store_id' => $explicit->id, 'discount_type' => 'percent', 'discount_value' => 3, 'is_active' => true]);
        $plans = PlusPlan::withTrashed()->count();

        $first = $this->service()->reconcileLegacy();
        $second = $this->service()->reconcileLegacy();

        $this->assertSame(1, $first['created']);
        $this->assertSame(0, $second['created'], 'Idempotent.');
        $this->assertSame('7', $legacyOnly->fresh()->plusDiscountPercentText());
        $this->assertSame('3', $explicit->fresh()->plusDiscountPercentText(), 'An explicitly configured plan row is never overwritten.');
        $this->assertNull($none->fresh()->plusDiscountPercentText(), 'No discount is invented.');
        $this->assertCount(1, $this->rows($legacyOnly));
        $this->assertSame($plans, PlusPlan::withTrashed()->count());

        // With no active plan nothing is created and no plan is recreated.
        PlusPlan::query()->update(['is_active' => false]);
        DB::table('stores')->where('id', $none->id)->update(['plus_discount_percent' => 4]);
        $this->service()->flush();
        $this->assertSame(['created' => 0, 'kept' => 0, 'skipped_no_plan' => 3], $this->service()->reconcileLegacy());
        $this->assertSame($plans, PlusPlan::withTrashed()->count());
    }
}
