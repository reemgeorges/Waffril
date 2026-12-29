<?php

namespace Tests\Feature\Customer;

use App\Exceptions\BusinessRuleException;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\RelationManagers\BranchPricesRelationManager;
use App\Filament\Resources\Stores\Pages\EditStore;
use App\Models\Admin;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Currency;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\Store;
use App\Support\Catalog\CatalogPrice;
use App\Support\Money\Money;
use Database\Seeders\AdminAccessSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * 2026-12-23 — per-store USD→SYP rates and mixed-currency prices. Rates and
 * SYP amounts are in STORED units (old pounds: 12000 = 120.00 displayed);
 * customers always see SYP in the displayed denomination.
 */
class StorePricingTest extends CustomerTestCase
{
    protected Branch $branch;

    protected Product $wrap;

    protected BranchProduct $bp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::whereHas('store', fn ($q) => $q->where('slug', 'demo-shami-grill'))->where('name->en', 'Mazzeh branch')->firstOrFail();
        $this->wrap = Product::where('name->en', 'Chicken shawarma wrap')->firstOrFail();
        $this->bp = BranchProduct::query()->where('branch_id', $this->branch->id)->where('product_id', $this->wrap->id)->firstOrFail();
        $this->branch->store->forceFill(['usd_to_syp_rate' => '12000'])->save();
        // Production setting: customers browse and pay in SYP (the test env also offers USD/EUR).
        $this->demoCustomer(6)->forceFill(['display_currency_id' => Currency::query()->where('code', 'SYP')->value('id')])->save();
    }

    protected function option(string $en): int
    {
        return ProductOption::where('product_id', $this->wrap->id)->where('name->en', $en)->valueOrFail('id');
    }

    protected function card(string $token): array
    {
        return $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/products/{$this->wrap->id}")->assertOk()->json('data.product');
    }

    protected function cart(string $token): array
    {
        return $this->api($token)->postJson('/api/v1/customer/cart/items', [
            'branch_id' => $this->branch->id, 'product_id' => $this->wrap->id, 'quantity' => 2,
            'options' => [['id' => $this->option('Saj bread')], ['id' => $this->option('Garlic sauce')]],
        ])->assertOk()->json('data.cart');
    }

    protected function checkout(string $token, int $cartId, array $body = [])
    {
        return $this->api($token)->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/v1/customer/carts/{$cartId}/checkout", $body);
    }

    public function test_usd_and_syp_products_in_one_store_are_shown_in_syp_and_follow_the_store_rate(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $this->bp->forceFill(['price_currency' => 'USD', 'price_amount' => '2'])->save();
        $this->assertSame('240.00', $this->card($token)['price']['amount'], '2 USD × 120 = 240 new SYP (24000 old).');
        $this->assertSame('SYP', $this->card($token)['price']['currency']);

        // Another product of the same store priced in SYP: charged as entered.
        $other = BranchProduct::query()->where('branch_id', $this->branch->id)->where('product_id', '!=', $this->wrap->id)->firstOrFail();
        $other->forceFill(['price_currency' => 'SYP', 'price_amount' => '30000'])->save();
        $otherCard = $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/products/{$other->product_id}")->json('data.product');
        $this->assertSame('300.00', $otherCard['price']['amount']);

        // The store's rate changes: USD prices follow at once, SYP prices do not.
        $this->branch->store->forceFill(['usd_to_syp_rate' => '13000'])->save();
        $this->assertSame('260.00', $this->card($token)['price']['amount']);
        $this->assertSame('300.00', $this->api($token)->getJson("/api/v1/customer/branches/{$this->branch->id}/products/{$other->product_id}")->json('data.product.price.amount'));
    }

    public function test_each_store_uses_its_own_rate(): void
    {
        $storeB = Store::query()->where('slug', '!=', 'demo-shami-grill')->whereHas('branches')->firstOrFail();
        $storeB->forceFill(['usd_to_syp_rate' => '13000'])->save();
        $bpB = BranchProduct::query()->where('store_id', $storeB->id)->firstOrFail();
        $bpB->forceFill(['price_currency' => 'USD', 'price_amount' => '2'])->save();
        $this->bp->forceFill(['price_currency' => 'USD', 'price_amount' => '2'])->save();

        $usd = Currency::query()->where('code', 'USD')->firstOrFail();
        $syp = Currency::query()->where('code', 'SYP')->firstOrFail();
        $legacy = fn () => throw new \LogicException('not used');
        $this->assertSame('24000', (string) CatalogPrice::productUnit($this->bp->fresh(), $this->branch->store->fresh(), $syp, $legacy));
        $this->assertSame('26000', (string) CatalogPrice::productUnit($bpB->fresh(), $storeB->fresh(), $syp, $legacy));
        $this->assertSame('2.00', (string) CatalogPrice::productUnit($bpB->fresh(), $storeB->fresh(), $usd, $legacy), 'A USD order pays the USD price, not a conversion.');
    }

    public function test_checkout_snapshots_the_original_price_and_rate_and_history_never_changes(): void
    {
        $user = $this->demoCustomer(6);
        $token = $this->loginCustomer($user);
        $this->bp->forceFill(['price_currency' => 'USD', 'price_amount' => '2'])->save();
        // Option prices: one in USD, one in SYP.
        BranchProductOption::query()->where('branch_product_id', $this->bp->id)->where('product_option_id', $this->option('Garlic sauce'))
            ->firstOrFail()->forceFill(['price_delta_currency' => 'USD', 'price_delta_amount' => '0.25'])->save();
        BranchProductOption::query()->where('branch_product_id', $this->bp->id)->where('product_option_id', $this->option('Saj bread'))
            ->firstOrFail()->forceFill(['price_delta_currency' => 'SYP', 'price_delta_amount' => '500'])->save();

        $cart = $this->cart($token);
        $placed = $this->checkout($token, $cart['id'])->assertOk();
        $order = Order::query()->with('items.options')->findOrFail($placed->json('data.order.id'));
        $item = $order->items->firstWhere('product_id', $this->wrap->id);
        // Unit: 24000 + 3000 (0.25 USD × 12000) + 500 = 27500 old SYP; × 2.
        $this->assertSame('24000.0000', (string) $item->base_unit_price);
        $this->assertSame('27500.0000', (string) $item->unit_price);
        $this->assertSame('55000.0000', (string) $item->line_subtotal);
        // Compared key by key: MySQL JSON columns store object keys in their own order.
        $snapshot = $item->price_snapshot;
        ksort($snapshot);
        $this->assertSame(['final_amount' => '24000.0000', 'final_currency' => 'SYP', 'original_amount' => '2.0000', 'original_currency' => 'USD', 'store_usd_to_syp_rate' => '12000', 'syp_amount' => '24000.0000'], $snapshot);
        $this->assertSame('USD', $item->options->firstWhere('unit_price_delta', '3000.0000')->price_snapshot['original_currency']);

        // The store rate changes later: the order keeps its prices.
        $this->branch->store->forceFill(['usd_to_syp_rate' => '15000'])->save();
        $this->assertSame('27500.0000', (string) $item->fresh()->unit_price);
        $this->assertSame((string) $order->total, (string) $order->fresh()->total);
    }

    public function test_cart_prices_are_revalidated_and_a_changed_price_is_reported(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $this->bp->forceFill(['price_currency' => 'USD', 'price_amount' => '2'])->save();
        $cart = $this->cart($token);
        $shown = $cart['preview']['total'];

        $this->branch->store->forceFill(['usd_to_syp_rate' => '13000'])->save();
        $this->checkout($token, $cart['id'], ['expected_total' => $shown])->assertStatus(409)
            ->assertJsonPath('error', fn ($e) => str_contains((string) $e, 'SYP'));
        $fresh = $this->api($token)->getJson("/api/v1/customer/carts/{$cart['id']}")->assertOk()->json('data.cart.preview.total');
        $this->assertNotSame($shown, $fresh);
        $this->checkout($token, $cart['id'], ['expected_total' => $fresh])->assertOk();
    }

    public function test_without_a_store_rate_usd_prices_are_never_guessed(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $this->bp->forceFill(['price_currency' => 'USD', 'price_amount' => '2'])->save();
        $cart = $this->cart($token);
        // The rate is removed in the database (the panel refuses it while USD prices exist).
        Store::query()->whereKey($this->branch->store_id)->update(['usd_to_syp_rate' => null]);
        $card = $this->card($token);
        $this->assertFalse($card['is_available']);
        $this->assertNull($card['price']['amount']);
        $this->checkout($token, $cart['id'])->assertStatus(422);

        // Saving a USD price for a store without a rate is refused.
        $this->expectException(BusinessRuleException::class);
        $this->bp->fresh()->forceFill(['price_amount' => '3'])->save();
    }

    public function test_offers_and_rounding_use_the_syp_price(): void
    {
        $token = $this->loginCustomer($this->demoCustomer(6));
        $this->branch->store->forceFill(['usd_to_syp_rate' => '12345.678'])->save();
        $this->bp->forceFill(['price_currency' => 'USD', 'price_amount' => '1.25'])->save();
        // 1.25 × 12345.678 = 15432.0975 → 15432 old SYP (0 decimals stored) → 154.32 displayed.
        $this->assertSame('154.32', $this->card($token)['price']['amount']);

        Offer::query()->create(['store_id' => $this->branch->store_id, 'product_id' => $this->wrap->id, 'name' => ['en' => 'Ten', 'ar' => 'عشرة'],
            'discount_type' => 'percent', 'discount_value' => 10, 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'created_by_admin_id' => Admin::query()->value('id') ?? Admin::factory()->create()->id]);
        $card = $this->card($token);
        $this->assertSame('138.89', $card['offer']['price_after_offer']['amount'], '15432 − 10% (1543.2) = 13888.8 → 138.89 displayed.');
    }

    public function test_the_dashboard_sets_the_store_rate_and_usd_prices_with_a_preview(): void
    {
        (new AdminAccessSeeder)->run();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = Admin::factory()->create(['is_active' => true]);
        $admin->assignRole(Admin::SUPER_ADMIN_ROLE);
        $this->actingAs($admin, 'admin_web');
        $store = $this->branch->store;

        // The rate is typed per 1 USD in NEW pounds (120.00) and stored in old pounds (12000).
        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->assertSchemaStateSet(['usd_to_syp_rate' => '120'])
            ->fillForm(['usd_to_syp_rate' => '125.5'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('12550', (string) Money::of((string) $store->fresh()->usd_to_syp_rate)->stripTrailingZeros());

        $prices = fn () => Livewire::test(BranchPricesRelationManager::class,
            ['ownerRecord' => $this->wrap, 'pageClass' => EditProduct::class]);
        $prices()->callAction(TestAction::make('edit')->table($this->bp), ['price_currency' => 'USD', 'price_amount' => '2'])->assertHasNoFormErrors();
        $bp = $this->bp->fresh();
        $this->assertSame(['USD', '2.0000'], [$bp->price_currency, (string) $bp->price_amount]);
        $this->assertSame('251.00', $this->card($this->loginCustomer($this->demoCustomer(6)))['price']['amount'], '2 × 125.50');
        $this->actingAs($admin, 'admin_web');
        // The table shows the original price; what customers pay is in its tooltip (2026-12-29).
        $prices()->assertSee('2.00')->assertSee(__('admin.pricing.preview', ['price' => '251.00 '.__('admin.pricing.syp_unit.new'), 'rate' => '125.5']))->assertDontSee('× 125.5');

        // A SYP price is typed in new pounds too.
        $prices()->callAction(TestAction::make('edit')->table($bp), ['price_currency' => 'SYP', 'price_amount' => '300.50'])->assertHasNoFormErrors();
        $this->assertSame(['SYP', '30050.0000'], [$bp->fresh()->price_currency, (string) $bp->fresh()->price_amount]);

        // Back to USD, then the rate cannot be cleared while USD prices exist.
        $prices()->callAction(TestAction::make('edit')->table($bp), ['price_currency' => 'USD', 'price_amount' => '2'])->assertHasNoFormErrors();
        Livewire::test(EditStore::class, ['record' => $store->getRouteKey()])
            ->fillForm(['usd_to_syp_rate' => null])->call('save')->assertHasFormErrors(['usd_to_syp_rate']);
    }
}
