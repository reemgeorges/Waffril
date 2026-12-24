<?php

namespace App\Services\Catalog;

use App\Exceptions\BusinessRuleException;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Currency;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\Store;
use App\Models\StorePackage;
use App\Models\StorePackageBranch;
use App\Models\StorePackageItem;
use App\Services\Order\OrderPricingService;
use App\Support\Catalog\CatalogPrice;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * WAFFRLI (2026-12-23) — store packages (bundles): the single place that
 * validates a definition, decides whether a package can be ordered at a
 * branch, prices a package line and moves package stock.
 *
 * Rules:
 *  - Components are products of the package's own store (never another
 *    package: packages do not nest), 1..99 each, with a fixed option
 *    configuration that must satisfy the product's option rules.
 *  - Orderable at a branch only when the package is active, has an
 *    available row for that branch with enough stock (when tracked), its
 *    price can be computed (USD needs the store's rate), and EVERY
 *    component is active and available at that branch with its options.
 *  - Price: the package's own price (USD × the store's rate, or SYP);
 *    never the sum of its components. Public offers never apply to it.
 *  - Stock: deducted at checkout (row locked), restored once on cancellation.
 */
class StorePackageService
{
    /*
     * 2026-12-24 (phase 5) — OPERATION-SCOPED lookups. One instance serves one
     * request or one pricing operation (callers create it with app() and pass
     * it along); nothing is shared across requests, customers or transactions,
     * and checkout always builds its own instance (fresh reads).
     */

    /** @var array<int, array<int, BranchProduct>> branch id => product id => branch product (with product.optionGroups.options, options) */
    protected array $branchProducts = [];

    /** @var array<int, StorePackage> package id => package (items.product, branches of the primed branch) */
    protected array $packages = [];

    /** @var array<int, ProductOption> option id => option (names for contents) */
    protected array $optionNames = [];

    /** @var array<string, array|BusinessRuleException> "branch:package" => resolved components or the failure */
    protected array $resolved = [];

    public function __construct(protected OrderPricingService $pricing) {}

    /**
     * Bulk-loads everything needed to evaluate and price the given packages
     * at a branch: the packages (with items and the branch's availability
     * row), every component's branch product with its option groups,
     * options and branch options, and the option names — a fixed number of
     * queries whatever the number of packages or components.
     *
     * @param  iterable<StorePackage>|list<int>  $packages
     */
    public function prime(Branch $branch, iterable $packages): static
    {
        $models = [];
        $missing = [];
        foreach ($packages as $package) {
            if ($package instanceof StorePackage) {
                $models[$package->id] = $package;
            } else {
                $missing[] = (int) $package;
            }
        }
        $missing = array_values(array_diff($missing, array_keys($this->packages), array_keys($models)));
        if ($missing !== []) {
            foreach (StorePackage::withTrashed()->whereIn('id', $missing)->with($this->packageRelations($branch))->get() as $loaded) {
                $models[$loaded->id] = $loaded;
            }
        }
        $models = new \Illuminate\Database\Eloquent\Collection($models);
        $models->loadMissing($this->packageRelations($branch));
        foreach ($models as $id => $model) {
            $this->packages[$id] = $model;
        }

        $productIds = $models->flatMap(fn (StorePackage $p) => $p->items->pluck('product_id'))->unique()
            ->reject(fn ($id) => isset($this->branchProducts[$branch->id][(int) $id]))->values()->all();
        if ($productIds !== []) {
            $this->branchProducts[$branch->id] ??= [];
            $rows = BranchProduct::query()->where('branch_id', $branch->id)->whereIn('product_id', $productIds)
                ->with(['product.optionGroups.options', 'options'])->get();
            foreach ($rows as $row) {
                $this->branchProducts[$branch->id][(int) $row->product_id] = $row;
            }
        }

        $optionIds = $models->flatMap(fn (StorePackage $p) => $p->items->flatMap(fn (StorePackageItem $i) => array_keys($i->optionMap())))
            ->unique()->reject(fn ($id) => isset($this->optionNames[(int) $id]))->values()->all();
        if ($optionIds !== []) {
            foreach (ProductOption::query()->whereIn('id', $optionIds)->get() as $option) {
                $this->optionNames[$option->id] = $option;
            }
        }

        return $this;
    }

    /** The relations a primed package needs (items, and only this branch's availability row). */
    protected function packageRelations(Branch $branch): array
    {
        return ['items.product', 'branches' => fn ($q) => $q->where('branch_id', $branch->id)];
    }

    /** A primed package (or loaded once on demand). */
    public function package(Branch $branch, int $id): ?StorePackage
    {
        if (! array_key_exists($id, $this->packages)) {
            $this->prime($branch, [$id]);
        }

        return $this->packages[$id] ?? null;
    }

    /** The branch product of a component (from the primed lookup; loaded once on demand). */
    protected function branchProduct(Branch $branch, int $productId): ?BranchProduct
    {
        if (! isset($this->branchProducts[$branch->id]) || ! array_key_exists($productId, $this->branchProducts[$branch->id])) {
            $this->branchProducts[$branch->id][$productId] = BranchProduct::query()->where('branch_id', $branch->id)->where('product_id', $productId)
                ->with(['product.optionGroups.options', 'options'])->first();
        }

        return $this->branchProducts[$branch->id][$productId];
    }

    /**
     * What a package contains, for the customer catalog and cart (names in
     * the request language). Uses the primed option names: no query per package.
     *
     * @return list<array{product_id: int, name: mixed, quantity: int, is_free: bool, options: list<array{id: int, name: mixed, quantity: int}>}>
     */
    public function contents(StorePackage $package): array
    {
        $package->loadMissing('items.product');
        $missing = $package->items->flatMap(fn (StorePackageItem $i) => array_keys($i->optionMap()))
            ->reject(fn ($id) => isset($this->optionNames[(int) $id]))->unique()->values()->all();
        if ($missing !== []) {
            foreach (ProductOption::query()->whereIn('id', $missing)->get() as $option) {
                $this->optionNames[$option->id] = $option;
            }
        }

        return $package->items->map(fn (StorePackageItem $item) => [
            'product_id' => $item->product_id,
            'name' => $item->product?->name,
            'quantity' => $item->quantity,
            'is_free' => (bool) $item->is_free,
            'options' => collect($item->optionMap())->map(fn ($qty, $id) => ['id' => (int) $id, 'name' => ($this->optionNames[(int) $id] ?? null)?->name, 'quantity' => (int) $qty])->values()->all(),
        ])->values()->all();
    }

    /** Admin-side validation of a package definition. @param list<array{product_id:int, quantity:int, options?:array}> $items */
    public function validateDefinition(int $storeId, array $items, ?string $priceCurrency, mixed $priceAmount): void
    {
        if (! in_array(strtoupper((string) $priceCurrency), CatalogPrice::CURRENCIES, true) || ! is_numeric($priceAmount) || (float) $priceAmount < 0) {
            throw new BusinessRuleException(__('admin.packages.errors.price'), 422);
        }
        if ($items === []) {
            throw new BusinessRuleException(__('admin.packages.errors.empty'), 422);
        }
        $store = Store::query()->find($storeId);
        if (! CatalogPrice::priceable(strtoupper((string) $priceCurrency), $store)) {
            throw new BusinessRuleException(__('admin.pricing.store_rate_required'), 422);
        }
        foreach ($items as $item) {
            $product = Product::query()->with('optionGroups.options')->find((int) ($item['product_id'] ?? 0));
            if (! $product || (int) $product->store_id !== $storeId) {
                throw new BusinessRuleException(__('admin.packages.errors.other_store'), 422);
            }
            $quantity = (int) ($item['quantity'] ?? 0);
            if ($quantity < 1 || $quantity > 99) {
                throw new BusinessRuleException(__('admin.packages.errors.quantity'), 422);
            }
            $options = (new StorePackageItem(['options' => $item['options'] ?? []]))->optionMap();
            foreach (array_keys($options) as $optionId) {
                if (! ProductOption::query()->whereKey($optionId)->where('product_id', $product->id)->exists()) {
                    throw new BusinessRuleException(__('admin.packages.errors.option'), 422);
                }
            }
            foreach ($product->optionGroups->where('is_active', true) as $group) {
                $count = collect(array_keys($options))->filter(fn ($id) => $group->options->contains('id', $id))->count();
                if ($count < $group->min_select || $count > $group->max_select) {
                    throw new BusinessRuleException(__('admin.packages.errors.option_rule', ['product' => $product->name, 'group' => $group->name, 'min' => $group->min_select, 'max' => $group->max_select]), 422);
                }
            }
        }
    }

    /** The package's availability row at the branch, or null. */
    public function branchRow(StorePackage $package, Branch $branch): ?StorePackageBranch
    {
        return $package->relationLoaded('branches')
            ? $package->branches->firstWhere('branch_id', $branch->id)
            : StorePackageBranch::query()->where('store_package_id', $package->id)->where('branch_id', $branch->id)->first();
    }

    /**
     * Why the package cannot be ordered at the branch (null = it can).
     * Reasons: inactive, not_at_branch, out_of_stock, unpriceable, component_unavailable.
     */
    public function unavailableReason(StorePackage $package, Branch $branch, int $quantity = 1, bool $checkStock = true): ?string
    {
        if (! $package->is_active || $package->trashed() || (int) $package->store_id !== (int) $branch->store_id) {
            return 'inactive';
        }
        $row = $this->branchRow($package, $branch);
        if (! $row || ! $row->is_available) {
            return 'not_at_branch';
        }
        if ($checkStock && $row->stock_quantity !== null && $row->stock_quantity < $quantity) {
            return 'out_of_stock';
        }
        if (! CatalogPrice::priceable($package->price_currency, $branch->store)) {
            return 'unpriceable';
        }
        try {
            $this->components($package, $branch);
        } catch (BusinessRuleException) {
            return 'component_unavailable';
        }

        return null;
    }

    /**
     * Every component resolved at the branch (throws when one is unavailable).
     *
     * @return list<array{item: StorePackageItem, branch_product: BranchProduct, options: list<array{0: ProductOption, 1: BranchProductOption, 2: int}>}>
     */
    public function components(StorePackage $package, Branch $branch): array
    {
        $key = $branch->id.':'.$package->id;
        if (! array_key_exists($key, $this->resolved)) {
            try {
                $this->resolved[$key] = $this->resolveComponents($package, $branch);
            } catch (BusinessRuleException $e) {
                $this->resolved[$key] = $e;
            }
        }
        if ($this->resolved[$key] instanceof BusinessRuleException) {
            throw $this->resolved[$key];
        }

        return $this->resolved[$key];
    }

    /** One resolution per package and branch per operation, from the primed lookup (no query per component). */
    protected function resolveComponents(StorePackage $package, Branch $branch): array
    {
        $package->loadMissing('items.product');
        if (! isset($this->branchProducts[$branch->id])) {
            $this->prime($branch, [$package]);
        }
        $resolved = [];
        foreach ($package->items as $item) {
            $bp = $this->branchProduct($branch, (int) $item->product_id);
            $product = $bp?->product;
            if (! $bp || ! $bp->is_available || ! $product || ! $product->is_active || $product->trashed() || (int) $product->store_id !== (int) $package->store_id) {
                throw new BusinessRuleException(__('messages.customer.package_unavailable'), 422, errorCode: 'package_unavailable');
            }
            try {
                $options = $this->pricing->resolveOptions($bp, $item->optionMap());
            } catch (BusinessRuleException) {
                throw new BusinessRuleException(__('messages.customer.package_unavailable'), 422, errorCode: 'package_unavailable');
            }
            $resolved[] = ['item' => $item, 'branch_product' => $bp, 'options' => $options];
        }
        if ($resolved === []) {
            throw new BusinessRuleException(__('messages.customer.package_unavailable'), 422, errorCode: 'package_unavailable');
        }

        return $resolved;
    }

    /**
     * A priced package line for OrderPricingService (same shape as product items).
     *
     * @param  callable(string): BigDecimal  $legacy
     * @return array<string, mixed>
     */
    public function priceLine(Branch $branch, array $line, Currency $currency, callable $legacy): array
    {
        $package = $this->package($branch, (int) $line['store_package_id']);
        $quantity = (int) $line['quantity'];
        if ($quantity < 1 || $quantity > 99) {
            throw new BusinessRuleException(__('validation.between.numeric', ['attribute' => 'quantity', 'min' => 1, 'max' => 99]), 422);
        }
        if (! $package || $this->unavailableReason($package, $branch, $quantity, checkStock: ! ($line['stock_reserved'] ?? false)) !== null) {
            throw new BusinessRuleException(__('messages.customer.package_unavailable'), 422, errorCode: 'package_unavailable');
        }
        $components = $this->components($package, $branch);
        $store = $branch->store;
        $unit = CatalogPrice::inTarget($package->price_currency, $package->price_amount, $store, $currency, null, $legacy);
        $lineSubtotal = $unit->multipliedBy($quantity);

        return [
            'product_id' => null, 'branch_product_id' => null, 'store_package_id' => $package->id,
            'product_name' => $package->getTranslations('name'), 'product_image' => $package->image,
            'base_unit_price' => $unit, 'options_unit_price' => BigDecimal::zero(), 'unit_price' => $unit,
            'quantity' => $quantity, 'line_subtotal' => $lineSubtotal,
            'offer_id' => null, 'offer_discount_amount' => BigDecimal::zero(),
            'offer_discount_type' => null, 'offer_discount_percent' => null, 'line_total' => $lineSubtotal,
            'notes' => $line['notes'] ?? null, 'options' => [],
            'price_snapshot' => CatalogPrice::snapshot($package->price_currency, $package->price_amount, $store, $unit, $currency),
            'package_snapshot' => $this->snapshot($package, $components),
        ];
    }

    /** Immutable contents saved on the order item (names in both languages, quantities per package). */
    public function snapshot(StorePackage $package, array $components): array
    {
        return [
            'package_id' => $package->id,
            'name' => $package->getTranslations('name'),
            'description' => $package->getTranslations('description') ?: null,
            'price_currency' => $package->price_currency,
            'price_amount' => Money::toStorage((string) $package->price_amount),
            'contents' => array_map(fn (array $c) => [
                'product_id' => $c['item']->product_id,
                'branch_product_id' => $c['branch_product']->id,
                'name' => $c['branch_product']->product->getTranslations('name'),
                'quantity' => $c['item']->quantity,
                'is_free' => (bool) $c['item']->is_free,
                'options' => array_map(fn ($o) => [
                    'product_option_id' => $o[0]->id,
                    'group' => $o[0]->group?->getTranslations('name'),
                    'name' => $o[0]->getTranslations('name'),
                    'quantity' => $o[2],
                ], $c['options']),
            ], $components),
        ];
    }

    /** Deduct tracked stock for the order's package lines (inside the checkout transaction). */
    public function deductStock(Order $order): void
    {
        foreach (OrderItem::query()->where('order_id', $order->id)->whereNotNull('store_package_id')->get() as $item) {
            $row = StorePackageBranch::query()->where('store_package_id', $item->store_package_id)->where('branch_id', $order->branch_id)->lockForUpdate()->first();
            if (! $row || $row->stock_quantity === null) {
                continue;   // untracked
            }
            if ($row->stock_quantity < $item->quantity) {
                throw new BusinessRuleException(__('messages.customer.package_unavailable'), 422, errorCode: 'insufficient_stock');
            }
            $row->decrement('stock_quantity', $item->quantity);
            OrderItem::query()->whereKey($item->id)->update(['package_stock_deducted' => $item->quantity]);
        }
    }

    /** Restore the stock of a cancelled order's package lines, exactly once. */
    public function releaseStock(Order $order): void
    {
        $items = OrderItem::query()->where('order_id', $order->id)->whereNotNull('store_package_id')
            ->where('package_stock_deducted', '>', 0)->whereNull('package_stock_released_at')->lockForUpdate()->get();
        foreach ($items as $item) {
            $released = OrderItem::query()->whereKey($item->id)->whereNull('package_stock_released_at')->update(['package_stock_released_at' => now()]);
            if ($released === 1) {
                StorePackageBranch::query()->where('store_package_id', $item->store_package_id)->where('branch_id', $order->branch_id)
                    ->whereNotNull('stock_quantity')->increment('stock_quantity', $item->package_stock_deducted);
            }
        }
    }

    /** Packages offered at a branch (active, listed there), in display order. */
    public function forBranch(Branch $branch): Collection
    {
        $packages = StorePackage::query()->where('store_id', $branch->store_id)->where('is_active', true)
            ->whereHas('branches', fn ($q) => $q->where('branch_id', $branch->id)->where('is_available', true))
            ->with($this->packageRelations($branch))
            ->orderBy('sort_order')->orderBy('id')->get();
        // Phase 5: every component and option of every listed package, in bulk.
        $this->prime($branch, $packages);

        return $packages;
    }
}
