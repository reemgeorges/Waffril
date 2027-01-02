<?php

namespace App\Services\Customer;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CartPackage;
use App\Models\Currency;
use App\Models\StorePackage;
use App\Models\User;
use App\Services\Catalog\StorePackageService;
use App\Services\Currency\CurrencyPolicy;
use App\Services\Order\OrderPricingService;
use App\Services\Order\PickupService;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * WAFFRLI customer API (2026-11-03) — one cart per (customer, branch);
 * a customer may have several carts (one per branch). Every line is
 * validated with the same rules as checkout (OrderPricingService) when it
 * is added; identical configurations are merged into one line.
 */
class CartService
{
    public function __construct(protected OrderPricingService $pricing, protected CustomerCatalogService $catalog) {}

    public function carts(User $user)
    {
        return Cart::query()->where('user_id', $user->id)->with(['branch.store', 'items.branchProduct.product', 'items.options.group', 'packages'])->orderByDesc('updated_at')->get()
            ->map(fn (Cart $cart) => $this->present($user, $cart))->values();
    }

    public function cart(User $user, int|string $cartId): Cart
    {
        $cart = Cart::query()->whereKey($cartId)->where('user_id', $user->id)->first();
        if (! $cart) {
            throw new BusinessRuleException(__('messages.customer.not_found'), 404);
        }

        return $cart;
    }

    /** @param array<int|string, int> $options product_option_id => quantity */
    public function addItem(User $user, int $branchId, int $productId, int $quantity, array $options, ?string $notes): array
    {
        $branch = $this->catalog->branchInCity($user, $branchId);
        $bp = BranchProduct::query()->where('branch_id', $branch->id)->where('product_id', $productId)
            ->with(['product.optionGroups.options', 'options'])->first();
        if (! $bp || ! $bp->is_available || ! $bp->product?->is_active) {
            throw new BusinessRuleException(__('messages.customer.item_unavailable'), 422, errorCode: 'item_unavailable');
        }
        $options = $this->pricing->normalizeSelection($bp, $options);
        $this->pricing->resolveOptions($bp, $options);

        $cart = DB::transaction(function () use ($user, $branch, $bp, $quantity, $options, $notes) {
            $cart = Cart::query()->firstOrCreate(['user_id' => $user->id, 'branch_id' => $branch->id]);
            $hash = OrderPricingService::configurationHash($bp->id, $options);
            $item = CartItem::query()->where('cart_id', $cart->id)->where('branch_product_id', $bp->id)->where('configuration_hash', $hash)->lockForUpdate()->first();
            if ($item) {
                $item->update(['quantity' => min(99, $item->quantity + $quantity), 'notes' => $notes ?? $item->notes]);
            } else {
                $item = CartItem::create(['cart_id' => $cart->id, 'branch_product_id' => $bp->id, 'quantity' => $quantity, 'configuration_hash' => $hash, 'notes' => $notes]);
                $item->options()->sync(collect($options)->mapWithKeys(fn ($qty, $id) => [(int) $id => ['quantity' => (int) $qty]])->all());
            }
            $cart->touch();

            return $cart;
        });

        return $this->present($user, $cart->fresh());
    }

    /** 2026-12-23: add a package to the branch's cart (one line per package; quantities add up to 99). */
    public function addPackage(User $user, int $branchId, int $packageId, int $quantity, ?string $notes): array
    {
        $branch = $this->catalog->branchInCity($user, $branchId);
        $packages = app(StorePackageService::class);
        $package = $packages->package($branch, $packageId);
        if (! $package || $package->trashed()) {
            throw new BusinessRuleException(__('messages.customer.package_unavailable'), 422, errorCode: 'package_unavailable');
        }

        $cart = DB::transaction(function () use ($user, $branch, $package, $packages, $quantity, $notes) {
            $cart = Cart::query()->firstOrCreate(['user_id' => $user->id, 'branch_id' => $branch->id]);
            $line = CartPackage::query()->where('cart_id', $cart->id)->where('store_package_id', $package->id)->lockForUpdate()->first();
            // 2026-12-24 (phase 5): the RESULTING cart quantity must be orderable now (stock included);
            // a refusal leaves the cart unchanged. Stock is still reserved only at checkout.
            $this->assertPackageOrderable($packages, $package, $branch, ($line?->quantity ?? 0) + $quantity);
            if ($line) {
                $line->update(['quantity' => $line->quantity + $quantity, 'notes' => $notes ?? $line->notes]);
            } else {
                CartPackage::query()->create(['cart_id' => $cart->id, 'store_package_id' => $package->id, 'quantity' => $quantity, 'notes' => $notes]);
            }
            $cart->touch();

            return $cart;
        });

        return $this->present($user, $cart->fresh());
    }

    /** 2026-12-23: change a package line's quantity (0 removes it) or notes. */
    public function updatePackage(User $user, int|string $lineId, int $quantity, ?string $notes): array
    {
        $line = CartPackage::query()->whereKey($lineId)->whereHas('cart', fn ($q) => $q->where('user_id', $user->id))->first();
        if (! $line) {
            throw new BusinessRuleException(__('messages.customer.not_found'), 404);
        }
        $cart = $line->cart;
        if ($quantity === 0) {
            $line->delete();
        } else {
            // 2026-12-24 (phase 5): refuse a quantity the package cannot serve now (the line keeps its quantity).
            $packages = app(StorePackageService::class);
            $package = $packages->package($cart->branch, (int) $line->store_package_id);
            if (! $package || $package->trashed()) {
                throw new BusinessRuleException(__('messages.customer.package_unavailable'), 422, errorCode: 'package_unavailable');
            }
            $this->assertPackageOrderable($packages, $package, $cart->branch, $quantity);
            $line->update(['quantity' => $quantity] + ($notes !== null ? ['notes' => $notes] : []));
        }
        $cart->touch();

        return $this->present($user, $cart->fresh());
    }

    /**
     * A package quantity the customer may keep in the cart: at most 99 per line (an order limit, not a
     * stock limit: packages are unlimited) and the package orderable at the branch.
     */
    protected function assertPackageOrderable(StorePackageService $packages, StorePackage $package, Branch $branch, int $quantity): void
    {
        if ($quantity > 99) {
            throw new BusinessRuleException(__('validation.between.numeric', ['attribute' => 'quantity', 'min' => 1, 'max' => 99]), 422, errorCode: 'quantity_limit');
        }
        if ($packages->unavailableReason($package, $branch) !== null) {
            throw new BusinessRuleException(__('messages.customer.package_unavailable'), 422, errorCode: 'package_unavailable');
        }
    }

    public function updateItem(User $user, int|string $itemId, int $quantity, ?string $notes): array
    {
        $item = CartItem::query()->whereKey($itemId)->whereHas('cart', fn ($q) => $q->where('user_id', $user->id))->first();
        if (! $item) {
            throw new BusinessRuleException(__('messages.customer.not_found'), 404);
        }
        $cart = $item->cart;
        if ($quantity === 0) {
            $item->delete();
        } else {
            $item->update(['quantity' => $quantity] + ($notes !== null ? ['notes' => $notes] : []));
        }
        $cart->touch();

        return $this->present($user, $cart->fresh());
    }

    public function clear(User $user, int|string $cartId): void
    {
        $this->cart($user, $cartId)->delete();
    }

    /** Cart with lines and a live server-side price preview (never trusted at checkout: re-priced there). */
    public function present(User $user, Cart $cart): array
    {
        $cart->loadMissing(['branch.store', 'items.branchProduct.product', 'items.options.group', 'packages']);
        $lines = $cart->items->map(fn ($i) => [
            'branch_product_id' => $i->branch_product_id, 'quantity' => $i->quantity,
            'options' => $i->options->mapWithKeys(fn ($o) => [$o->id => (int) $o->pivot->quantity])->all(), 'notes' => $i->notes,
        ])->all();
        // 2026-12-23: package lines are priced after the product lines (same order as checkout).
        $packageLines = $cart->packages->sortBy('id')->values();
        foreach ($packageLines as $p) {
            $lines[] = ['store_package_id' => $p->store_package_id, 'quantity' => $p->quantity, 'notes' => $p->notes];
        }
        // Phase 5: one resolver for this cart's preview (every pricing pass and the package lines below);
        // packages, components and options are loaded in bulk once. Checkout re-prices from fresh reads.
        $resolver = app(StorePackageService::class);
        if ($packageLines->isNotEmpty()) {
            $resolver->prime($cart->branch, $packageLines->pluck('store_package_id')->map(fn ($id) => (int) $id)->all());
        }

        $preview = null;
        // 2027-01-02: the same cart collected at the restaurant (only when the branch offers it).
        $pickupQuote = null;
        $issue = null;
        $pricedItems = [];   // index => server-priced line (same order as $lines)
        $fmt = null;
        if ($lines !== []) {
            try {
                $address = $user->addresses()->where('is_default', true)->first();
                // Same currency checkout charges in (CurrencyPolicy).
                $currency = CurrencyPolicy::paymentCurrency($user, null);
                // PLUS (2026-11-12): the cart shows what checkout charges by
                // default, so a free delivery is applied here whenever one is
                // available. Pricing is read-only: nothing is consumed or
                // reserved; the cycle is locked and the delivery consumed only
                // when the order is placed (CheckoutService).
                $priced = $this->pricing->price($user, $cart->branch, $lines, $currency, $address, true, $resolver);
                // Displayed denomination (new SYP), converted once here.
                $fmt = fn ($v) => Denomination::presentString(Money::roundTo($v, $currency->decimals), $currency);
                $delivery = fn (array $p) => [
                    'delivery_fee' => $fmt($p['delivery_fee']),
                    'delivery_fee_original' => $fmt($p['delivery_fee_original']),
                    'plus_delivery_discount_percent' => $p['plus_delivery_discount_percent'],
                    'plus_delivery_discount' => $fmt($p['plus_delivery_discount_amount']),
                    'total' => $fmt($p['total']),
                ];
                $preview = [
                    'currency' => $currency->code,
                    'subtotal' => $fmt($priced['subtotal']), 'offer_discount' => $fmt($priced['offer_discount_total']),
                    'plus_discount' => $fmt($priced['plus_discount_amount']), 'plus_discount_percent' => $priced['plus_discount_percent'],
                    'free_delivery_available' => $priced['free_delivery_available'],
                    'free_delivery_applied' => $priced['free_delivery_applied'],
                    'free_deliveries_remaining' => $priced['free_deliveries_remaining'],
                    'delivery_covered' => $priced['delivery_covered'],
                    // 2026-12-25 (additive): why delivery_covered is false — the code checkout would answer
                    // (delivery_address_required = no default address, delivery_not_covered = outside our areas).
                    'delivery_unavailable_reason' => $priced['delivery_unavailable_reason'],
                    'meets_min_order' => $priced['meets_min_order'],
                ] + $delivery($priced) + [
                    // The same quote with the free delivery used (kept for
                    // older apps) and without it (checkout switch turned
                    // off); both priced by the server, read-only.
                    'with_free_delivery' => null,
                    'without_free_delivery' => null,
                ];
                $pricedItems = $priced['items'];
                if (PickupService::offeredBy($cart->branch)) {
                    $collected = $this->pricing->price($user, $cart->branch, $lines, $currency, null, false, $resolver, pickup: true);
                    $pickupQuote = [
                        'currency' => $currency->code, 'subtotal' => $fmt($collected['subtotal']), 'offer_discount' => $fmt($collected['offer_discount_total']),
                        'plus_discount' => $fmt($collected['plus_discount_amount']), 'delivery_fee' => $fmt($collected['delivery_fee']),
                        'total' => $fmt($collected['total']), 'meets_min_order' => $collected['meets_min_order'],
                    ];
                }
                if ($priced['free_delivery_applied']) {
                    $preview['with_free_delivery'] = ['delivery_fee' => $fmt($priced['delivery_fee']), 'total' => $fmt($priced['total'])];
                    $preview['without_free_delivery'] = $delivery($this->pricing->price($user, $cart->branch, $lines, $currency, $address, false, $resolver));
                }
            } catch (Throwable $e) {
                $issue = $e->getMessage();
            }
        }

        return [
            'id' => $cart->id,
            'branch' => ['id' => $cart->branch->id, 'name' => $cart->branch->name, 'store' => ['id' => $cart->branch->store->id, 'name' => $cart->branch->store->name]],
            'items' => $cart->items->values()->map(function ($i, $index) use ($pricedItems, $fmt, $preview) {
                // 2026-11-22 (additive): the server's own price of this line, from
                // the same OrderPricingService call as `preview` (and checkout).
                // All amounts are strings in the payment currency (preview.currency),
                // displayed denomination. Null when the cart cannot be priced (see `issue`).
                $line = $pricedItems[$index] ?? null;
                $money = fn ($v) => $line && $fmt ? $fmt($v) : null;
                $optionPrices = collect($line['options'] ?? [])->keyBy('product_option_id');

                return [
                    'id' => $i->id, 'product_id' => $i->branchProduct->product_id, 'name' => $i->branchProduct->product->name,
                    'image_url' => $this->catalog->url($i->branchProduct->product->image), 'image_thumb_url' => $this->catalog->url($i->branchProduct->product->image_thumb), 'quantity' => $i->quantity, 'notes' => $i->notes,
                    'is_available' => (bool) $i->branchProduct->is_available && (bool) $i->branchProduct->product->is_active,
                    'options' => $i->options->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'group' => $o->group?->name, 'quantity' => (int) $o->pivot->quantity,
                        'unit_price_delta' => $money($optionPrices[$o->id]['unit_price_delta'] ?? null),
                        'total_price_delta' => $money($optionPrices[$o->id]['total_price_delta'] ?? null),
                    ])->values(),
                    'currency' => $line ? ($preview['currency'] ?? null) : null,
                    'base_unit_price' => $money($line['base_unit_price'] ?? null),
                    'options_unit_price' => $money($line['options_unit_price'] ?? null),
                    'unit_price' => $money($line['unit_price'] ?? null),
                    'line_subtotal' => $money($line['line_subtotal'] ?? null),
                    'offer_discount' => $money($line['offer_discount_amount'] ?? null),
                    'line_total' => $money($line['line_total'] ?? null),
                ];
            })->values(),
            // 2026-12-23 (additive): package lines, each one item at the package price with its contents.
            'packages' => $packageLines->map(function (CartPackage $p, $index) use ($pricedItems, $fmt, $preview, $cart, $resolver) {
                $line = $pricedItems[$cart->items->count() + $index] ?? null;
                $money = fn ($v) => $line && $fmt ? $fmt($v) : null;
                $package = $resolver->package($cart->branch, (int) $p->store_package_id);
                $reason = $package ? $resolver->unavailableReason($package, $cart->branch, $p->quantity) : 'inactive';

                return [
                    'id' => $p->id, 'package_id' => $p->store_package_id, 'name' => $package?->name,
                    'image_url' => $this->catalog->url($package?->image), 'image_thumb_url' => $this->catalog->url($package?->image_thumb), 'quantity' => $p->quantity, 'notes' => $p->notes,
                    'is_available' => $reason === null, 'unavailable_reason' => $reason,
                    'contents' => $package ? $resolver->contents($package) : [],
                    'currency' => $line ? ($preview['currency'] ?? null) : null,
                    'unit_price' => $money($line['unit_price'] ?? null),
                    'line_total' => $money($line['line_total'] ?? null),
                ];
            })->values(),
            'preview' => $preview,
            'fulfillment' => [
                'methods' => PickupService::methods($cart->branch),
                'pickup' => PickupService::offeredBy($cart->branch) ? PickupService::location($cart->branch) + ['quote' => $pickupQuote] : null,
            ],
            'issue' => $issue,
            'updated_at' => $cart->updated_at?->toIso8601String(),
        ];
    }
}
