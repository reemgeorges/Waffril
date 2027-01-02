<?php

namespace App\Services\Order;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Currency;
use App\Models\Offer;
use App\Models\Order;
use App\Models\PlusCycle;
use App\Models\PlusCycleDiscount;
use App\Models\PlusStoreDiscount;
use App\Models\ProductOption;
use App\Models\Store;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Catalog\StorePackageService;
use App\Services\Functional\Currency\CurrencyConverter;
use App\Services\Functional\Delivery\DeliveryFeeResolver;
use App\Services\Plus\PlusService;
use App\Services\Plus\StorePlusDiscounts;
use App\Support\Catalog\CatalogPrice;
use App\Support\Money\Money;
use App\Support\Orders\RestaurantTerms;
use App\Support\Plus\PlusEligibility;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * WAFFRLI (2026-11-03) — THE pricing engine (checkout, cart previews and
 * demo seeding all use it). Read-only: it validates and prices, it never
 * consumes benefits or moves money.
 *
 * Rules:
 *  - Catalog prices are in the DEFAULT currency; every unit price is
 *    converted to the order currency with the admin-configured rate and
 *    rounded to that currency's decimals, then multiplied by quantity.
 *  - Options must belong to the product, be active, available at the
 *    branch, and respect each group's min/max selection and the option's
 *    max quantity.
 *  - A PLUS store discount takes priority over public offers: when it
 *    applies, product offers are not applied to that order. Source, in
 *    order: the member's active cycle SNAPSHOT (plan rule or approved member
 *    exception) for that store; otherwise the store's general
 *    plus_discount_percent (live, snapshotted on the order), unless an
 *    approved exception excludes the member. Merchandise only, never delivery.
 *  - Delivery fee: the platform-wide quote for branch → address. PLUS: a
 *    free delivery (when requested and the cycle has one left); once the
 *    cycle's free deliveries are used up, the cycle's delivery discount %
 *    (PlusService::cycleDeliveryDiscountPercent). Never both, never < 0.
 *  - Nothing submitted by a client (prices, totals) is trusted.
 */
class OrderPricingService
{
    public function __construct(protected DeliveryFeeResolver $fees) {}

    /**
     * @param  list<array{branch_product_id: int, quantity: int, options?: array<int|string, int>, notes?: ?string}>  $lines  options: product_option_id => quantity
     * @return array<string, mixed>
     */
    public function price(User $user, Branch $branch, array $lines, Currency $currency, ?UserAddress $address, bool $wantFreeDelivery, ?StorePackageService $packages = null, bool $pickup = false): array
    {
        if ($lines === []) {
            throw new BusinessRuleException(__('messages.customer.cart_empty'), 422, errorCode: 'cart_empty');
        }

        $default = Currency::query()->default()->firstOrFail();
        $rate = (string) app(CurrencyConverter::class)->crossRate($default, $currency);
        $convert = fn ($amount) => Money::roundTo(BigDecimal::of((string) $amount)->multipliedBy($rate), $currency->decimals);

        $branchProducts = BranchProduct::query()->where('branch_id', $branch->id)
            ->whereIn('id', array_values(array_filter(array_column($lines, 'branch_product_id'))))
            ->with(['product.optionGroups.options', 'options'])->get()->keyBy('id');

        $items = [];
        $subtotal = BigDecimal::zero();
        $store = $branch->store;
        // Phase 5: package lines share one operation-scoped resolver (bulk-loaded; the caller may
        // pass its own so several pricing passes over the same cart reuse it). Checkout passes none:
        // every order is priced from fresh reads.
        $packageIds = array_values(array_filter(array_map(fn ($l) => isset($l['store_package_id']) ? (int) $l['store_package_id'] : null, $lines)));
        if ($packageIds !== []) {
            $packages ??= app(StorePackageService::class);
            $packages->prime($branch, $packageIds);
        }
        foreach ($lines as $line) {
            // 2026-12-23: a package line — one item at the package price (StorePackageService).
            if (isset($line['store_package_id'])) {
                $item = $packages->priceLine($branch, $line, $currency, $convert);
                $subtotal = $subtotal->plus($item['line_subtotal']);
                $items[] = $item;

                continue;
            }
            $bp = $branchProducts->get($line['branch_product_id']);
            $product = $bp?->product;
            if (! $bp || ! $bp->is_available || ! $product || ! $product->is_active || $product->trashed()) {
                throw new BusinessRuleException(__('messages.customer.item_unavailable'), 422, errorCode: 'item_unavailable');
            }
            $quantity = (int) $line['quantity'];
            if ($quantity < 1 || $quantity > 99) {
                throw new BusinessRuleException(__('validation.between.numeric', ['attribute' => 'quantity', 'min' => 1, 'max' => 99]), 422);
            }

            $options = $this->resolveOptions($bp, $line['options'] ?? []);
            $optionsUnit = BigDecimal::zero();
            $optionRows = [];
            foreach ($options as [$option, $branchOption, $qty]) {
                // 2026-12-23: original currency (USD × store rate | SYP) when set, else the base price.
                $unitDelta = CatalogPrice::optionDelta($branchOption, $store, $currency, $convert);
                $total = $unitDelta->multipliedBy($qty);
                $optionsUnit = $optionsUnit->plus($total);
                $optionRows[] = [
                    'product_option_id' => $option->id,
                    'group_name' => $option->group->getTranslations('name'),
                    'option_name' => $option->getTranslations('name'),
                    'quantity' => $qty,
                    'unit_price_delta' => Money::toStorage($unitDelta),
                    'total_price_delta' => Money::toStorage($total),
                    'price_snapshot' => CatalogPrice::snapshot($branchOption->price_delta_currency, $branchOption->price_delta_amount, $store, $unitDelta, $currency),
                ];
            }

            $base = CatalogPrice::productUnit($bp, $store, $currency, $convert);
            $unit = $base->plus($optionsUnit);
            $lineSubtotal = $unit->multipliedBy($quantity);
            $subtotal = $subtotal->plus($lineSubtotal);

            $items[] = [
                'product_id' => $product->id, 'branch_product_id' => $bp->id,
                'product_name' => $product->getTranslations('name'), 'product_image' => $product->image,
                'base_unit_price' => $base, 'options_unit_price' => $optionsUnit, 'unit_price' => $unit,
                'quantity' => $quantity, 'line_subtotal' => $lineSubtotal,
                'offer_id' => null, 'offer_discount_amount' => BigDecimal::zero(),
                'offer_discount_type' => null, 'offer_discount_percent' => null, 'line_total' => $lineSubtotal,
                'notes' => $line['notes'] ?? null, 'options' => $optionRows,
                'price_snapshot' => CatalogPrice::snapshot($bp->price_currency, $bp->price_amount, $store, $base, $currency),
            ];
        }

        // PLUS: active cycle snapshot discount for this store.
        // 2026-12-23: the same active-PLUS rule as marketing audiences (PlusEligibility).
        $cycle = PlusEligibility::activeCycles($user->id)->first();
        // Cycle amounts (op_*) are converted from THEIR recorded currency
        // (op_currency_id), never assumed to be in the base: no double conversion.
        $convertFrom = fn ($amount, ?int $currencyId) => $currencyId !== null && $currencyId !== $default->id
            ? app(CurrencyConverter::class)->convert((string) $amount, Currency::query()->findOrFail($currencyId), $currency)
            : $convert($amount);
        [$cycleDiscount, $plusDiscount] = $this->plusDiscount($cycle, $branch->store_id, $subtotal, $convertFrom, $currency->decimals);
        $plusPercent = $cycleDiscount && $cycleDiscount->discount_type === 'percent' ? (string) $cycleDiscount->op_discount_value : null;
        // WAFFRLI PLUS (2026-12-11): the plan's plus_store_discounts row is the single source of
        // truth for a store's plain percentage. A cycle snapshot of such a row (source "plan",
        // percent, no limits) follows it live — a changed or switched-off store discount applies
        // to the very next order. Snapshots with limits or fixed amounts, and member exceptions,
        // stay immutable for the cycle. With no cycle rule at all the live row applies as well,
        // unless an approved exception excludes the member from the store.
        if ($cycle !== null) {
            $followsLive = $cycleDiscount === null
                ? ! $this->cycleHasStoreRule($cycle, $branch->store_id)
                : $this->isPlainPlanPercent($cycleDiscount);
            if ($followsLive) {
                [$plusPercent, $plusDiscount] = $this->storePlusDiscount($cycle, $branch->store, $subtotal, $currency->decimals);
                if ($plusDiscount->isZero()) {
                    $cycleDiscount = null;
                    $plusPercent = null;
                }
            }
        }

        // Public offers only when no PLUS discount applies (PLUS has priority).
        $offerTotal = BigDecimal::zero();
        if ($plusDiscount->isZero()) {
            $offers = Offer::query()->currentlyActive()->where('store_id', $branch->store_id)->whereNotNull('product_id')
                ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $branch->id))->get()->groupBy('product_id');
            foreach ($items as &$item) {
                if (($item['store_package_id'] ?? null) !== null) {
                    continue;   // packages are sold at their own price: no public offer on top
                }
                [$offer, $discount] = $this->bestOffer($offers->get($item['product_id'], collect()), $item['line_subtotal'], $item['quantity'], $convert, $currency->decimals);
                $item['offer_id'] = $offer?->id;
                $item['offer_discount_amount'] = $discount;
                // Immutable snapshot of the offer that produced THIS discount
                // (saved with the order item at checkout): its type, and its
                // own percentage for percent offers. Never derived from amounts.
                $applied = $offer !== null && $discount->isPositive();
                $item['offer_discount_type'] = $applied ? $offer->discount_type : null;
                $item['offer_discount_percent'] = $applied && $offer->discount_type === 'percent'
                    ? (string) BigDecimal::of((string) $offer->discount_value)->toScale(4) : null;
                // 2026-12-23: who funds this line's offer (restaurant | platform | unspecified = legacy, platform absorbs).
                $item['offer_funded_by'] = $applied ? RestaurantTerms::offerFunding($offer) : null;
                $item['line_total'] = $item['line_subtotal']->minus($discount);
                $offerTotal = $offerTotal->plus($discount);
            }
            unset($item);
        }

        // Delivery. 2027-01-02: a self-pickup order has none — no quote, no fee and no PLUS delivery benefit.
        $quote = $address && ! $pickup ? $this->fees->quote($branch->city_id, (float) $branch->lat, (float) $branch->lng, (float) $address->lat, (float) $address->lng) : null;
        $feeOriginal = $quote && $quote->covered ? $convert($quote->fee) : null;
        $freeRemaining = $cycle !== null ? max(0, $cycle->free_deliveries_total - $cycle->free_deliveries_used) : 0;
        $freeDeliveryAvailable = $freeRemaining > 0;
        $free = $wantFreeDelivery && $freeDeliveryAvailable && $feeOriginal !== null;
        $fee = $free ? BigDecimal::zero() : ($feeOriginal ?? BigDecimal::zero());

        // PLUS delivery discount: only once the cycle's free deliveries are
        // used up (free deliveries come first; never both on one fee).
        $deliveryPercent = null;
        $deliveryDiscount = BigDecimal::zero();
        if ($cycle !== null && ! $free && ! $freeDeliveryAvailable && $fee->isPositive()) {
            $deliveryPercent = PlusService::cycleDeliveryDiscountPercent($cycle);
            $deliveryDiscount = Money::roundTo($fee->multipliedBy($deliveryPercent)->dividedBy(100, 8, RoundingMode::HALF_UP), $currency->decimals);
            if ($deliveryDiscount->isGreaterThan($fee)) {
                $deliveryDiscount = $fee;
            }
            $fee = $fee->minus($deliveryDiscount);
            if ($deliveryDiscount->isZero()) {
                $deliveryPercent = null;
            }
        }

        $total = $subtotal->minus($offerTotal)->minus($plusDiscount)->plus($fee);
        // 2026-12-23: internal restaurant split (never part of the customer total or API).
        $restaurantFunded = BigDecimal::zero();
        foreach ($items as $line) {
            if (($line['offer_funded_by'] ?? null) === RestaurantTerms::FUNDED_RESTAURANT) {
                $restaurantFunded = $restaurantFunded->plus($line['offer_discount_amount']);
            }
        }
        $restaurant = RestaurantTerms::compute($branch->store, $subtotal, $restaurantFunded, $offerTotal->minus($restaurantFunded), $plusDiscount, $currency->decimals);
        $minOrder = $branch->min_order_amount !== null ? $convert((string) $branch->min_order_amount) : null;

        return [
            'currency' => $currency, 'default_currency' => $default, 'exchange_rate' => $rate,
            'items' => $items, 'subtotal' => $subtotal, 'offer_discount_total' => $offerTotal,
            'plus_cycle' => $cycle, 'plus_cycle_discount' => $cycleDiscount, 'plus_discount_amount' => $plusDiscount,
            'plus_discount_percent' => $plusDiscount->isZero() ? null : $plusPercent,
            'plus_delivery_discount_percent' => $deliveryPercent, 'plus_delivery_discount_amount' => $deliveryDiscount,
            'free_deliveries_remaining' => $freeRemaining,
            'quote' => $quote, 'delivery_covered' => $branch->delivery_enabled && ($quote?->covered ?? false),
            'delivery_unavailable_reason' => match (true) {
                $pickup => null,
                ! $branch->delivery_enabled => 'delivery_not_offered',
                $address === null => 'delivery_address_required',
                ! $quote->covered => 'delivery_not_covered',
                default => null,
            },
            'delivery_fee_original' => $feeOriginal ?? BigDecimal::zero(), 'delivery_fee' => $fee,
            'free_delivery_available' => $freeDeliveryAvailable, 'free_delivery_applied' => $free,
            'total' => $total, 'min_order_amount' => $minOrder, 'restaurant' => $restaurant,
            'meets_min_order' => $minOrder === null || $subtotal->minus($offerTotal)->minus($plusDiscount)->isGreaterThanOrEqualTo($minOrder),
        ];
    }

    /**
     * 2027-01-06: what a customer chooses now: an add-on is taken once per product unit, whatever
     * quantity an older app sends. Cart lines saved before keep the quantity they show.
     *
     * @param  array<int|string, int>  $selected  product_option_id => quantity
     * @return array<int, int>
     */
    public function normalizeSelection(BranchProduct $bp, array $selected): array
    {
        $addons = $bp->product->optionGroups->filter(fn ($g) => $g->isAddon())->flatMap(fn ($g) => $g->options->pluck('id'))->flip();

        return collect($selected)->mapWithKeys(fn ($qty, $id) => [(int) $id => $addons->has((int) $id) ? 1 : (int) $qty])->all();
    }

    /**
     * @param  array<int|string, int>  $selected  product_option_id => quantity
     * @return list<array{0: ProductOption, 1: BranchProductOption, 2: int}>
     */
    public function resolveOptions(BranchProduct $bp, array $selected): array
    {
        $product = $bp->product;
        $groups = $product->optionGroups->where('is_active', true)->filter(fn ($g) => ! $g->trashed());
        $branchOptions = $bp->options->keyBy('product_option_id');
        $resolved = [];

        foreach ($selected as $optionId => $qty) {
            $qty = (int) $qty;
            $option = $groups->flatMap(fn ($g) => $g->options)->firstWhere('id', (int) $optionId);
            $branchOption = $branchOptions->get((int) $optionId);
            if (! $option || ! $option->is_active || $option->trashed() || ! $branchOption || ! $branchOption->is_available
                || $qty < 1 || $qty > max(1, (int) $option->max_quantity)) {
                throw new BusinessRuleException(__('messages.customer.option_invalid'), 422, errorCode: 'option_invalid');
            }
            $resolved[] = [$option->setRelation('group', $groups->firstWhere('id', $option->option_group_id)), $branchOption, $qty];
        }

        foreach ($groups as $group) {
            $count = collect($resolved)->filter(fn ($r) => $r[0]->option_group_id === $group->id)->count();
            if (! $group->allows($count)) {
                throw new BusinessRuleException(__('messages.customer.option_selection_rule', [
                    'min' => $group->min_select, 'max' => $group->max_select, 'group' => $group->name,
                ]), 422, errorCode: 'option_selection_rule');
            }
        }

        return $resolved;
    }

    /** Stable hash of a cart line configuration (same product + same options → same line). */
    public static function configurationHash(int $branchProductId, array $options): string
    {
        $normalized = collect($options)->mapWithKeys(fn ($qty, $id) => [(int) $id => (int) $qty])->sortKeys()->all();

        return hash('sha256', $branchProductId.'|'.json_encode($normalized));
    }

    protected function bestOffer(Collection $offers, BigDecimal $lineSubtotal, int $quantity, callable $convert, int $decimals): array
    {
        $best = [null, BigDecimal::zero()];
        foreach ($offers as $offer) {
            $discount = $offer->discount_type === 'percent'
                ? Money::roundTo($lineSubtotal->multipliedBy((string) $offer->discount_value)->dividedBy(100, 8, RoundingMode::HALF_UP), $decimals)
                : $convert((string) $offer->discount_value)->multipliedBy($quantity);
            $discount = $discount->isGreaterThan($lineSubtotal) ? $lineSubtotal : $discount;
            if ($discount->isGreaterThan($best[1])) {
                $best = [$offer, $discount];
            }
        }

        return $best;
    }

    /** Whether the cycle snapshot has its own rule (plan or member exception) for the store. */
    protected function cycleHasStoreRule(PlusCycle $cycle, int $storeId): bool
    {
        return PlusCycleDiscount::query()->where('plus_cycle_id', $cycle->id)->where('store_id', $storeId)->exists();
    }

    /**
     * The store's general PLUS percentage on the merchandise subtotal for an
     * active member (0 when unset or when an approved exception excludes the
     * member from this store).
     *
     * @return array{0: ?string, 1: BigDecimal} [percent, discount]
     */
    protected function storePlusDiscount(PlusCycle $cycle, ?Store $store, BigDecimal $base, int $decimals): array
    {
        $planId = app(StorePlusDiscounts::class)->plan()?->id;   // the active plan: the same row Store Management edits
        $live = $store && $planId ? PlusStoreDiscount::query()->where('plus_plan_id', $planId)->whereNull('plus_membership_id')
            ->where('store_id', $store->id)->where('is_active', true)->where('is_excluded', false)->where('discount_type', 'percent')
            ->whereNull('max_discount_amount')->whereNull('min_order_amount')->whereNull('max_uses_per_cycle')->first() : null;
        $percent = $live ? BigDecimal::of((string) $live->discount_value) : BigDecimal::zero();
        if (! $percent->isPositive() || ! $base->isPositive()) {
            return [null, BigDecimal::zero()];
        }
        $excluded = PlusStoreDiscount::query()->where('plus_membership_id', $cycle->plus_membership_id)
            ->where('store_id', $store->id)->where('is_active', true)->where('is_excluded', true)->exists();
        if ($excluded) {
            return [null, BigDecimal::zero()];
        }
        $percent = $percent->isGreaterThan(100) ? BigDecimal::of(100) : $percent;
        $discount = Money::roundTo($base->multipliedBy($percent)->dividedBy(100, 8, RoundingMode::HALF_UP), $decimals);

        return [(string) $percent->stripTrailingZeros(), $discount->isGreaterThan($base) ? $base : $discount];
    }

    /** A plan-sourced percentage without any cap, minimum or usage limit: governed by the live plan row. */
    protected function isPlainPlanPercent(PlusCycleDiscount $row): bool
    {
        return $row->source === 'plan' && $row->discount_type === 'percent'
            && $row->op_max_discount_amount === null && $row->op_min_order_amount === null && $row->max_uses_per_cycle === null;
    }

    /** @param  callable(mixed, ?int): BigDecimal  $convertFrom  amount, source currency id (null = base) */
    protected function plusDiscount(?PlusCycle $cycle, int $storeId, BigDecimal $base, callable $convertFrom, int $decimals): array
    {
        $row = $cycle ? PlusCycleDiscount::query()->where('plus_cycle_id', $cycle->id)->where('store_id', $storeId)->first() : null;
        if (! $row) {
            return [null, BigDecimal::zero()];
        }
        $convert = fn ($amount) => $convertFrom($amount, $row->op_currency_id !== null ? (int) $row->op_currency_id : null);
        if ($row->op_min_order_amount !== null && $base->isLessThan($convert((string) $row->op_min_order_amount))) {
            return [null, BigDecimal::zero()];
        }
        if ($row->max_uses_per_cycle !== null
            && Order::query()->where('plus_cycle_discount_id', $row->id)->where('status', '!=', 'cancelled')->count() >= $row->max_uses_per_cycle) {
            return [null, BigDecimal::zero()];
        }

        $discount = $row->discount_type === 'percent'
            ? Money::roundTo($base->multipliedBy((string) $row->op_discount_value)->dividedBy(100, 8, RoundingMode::HALF_UP), $decimals)
            : $convert((string) $row->op_discount_value);
        if ($row->op_max_discount_amount !== null && $discount->isGreaterThan($convert((string) $row->op_max_discount_amount))) {
            $discount = $convert((string) $row->op_max_discount_amount);
        }

        return [$row, $discount->isGreaterThan($base) ? $base : $discount];
    }
}
