<?php

namespace App\Services\Catalog;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Product;
use App\Models\ProductAddon;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Models\StorePackage;
use App\Services\Audit\AdminAudit;
use App\Support\Auth\AdminPermissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2027-01-05) — the store's add-on library and its use in products.
 *
 * A product uses an add-on through an ordinary option of an add-on group
 * (product_options.addon_id), priced per branch in branch_product_options
 * like every option. So nothing changes for carts, packages, orders or the
 * API.
 *
 *  - The name belongs to the library: a change reaches every product that
 *    uses it. Orders keep the name they were placed with.
 *  - The price is a starting value: a product begins with it, and each
 *    product and branch is then priced on its own.
 *  - 2027-01-06: an add-on is taken or not, never several times; new options
 *    have max_quantity 1. product_addons.max_quantity is not used any more.
 *  - Removing an add-on from a product removes that product's option only;
 *    adding it again brings back the same option with its branch prices.
 *  - An add-on in use cannot be deleted, only deactivated.
 */
class ProductAddonService
{
    private function authorize(Admin $admin): void
    {
        if (! AdminPermissions::allows($admin, 'catalog.manage')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
    }

    /* ------------------------------------------------------------------ library */

    /** @param array{name: array<string, string>, price_currency: string, price_amount: string|int|float, is_active?: bool} $data */
    public function create(int $storeId, array $data, Admin $admin): ProductAddon
    {
        $this->authorize($admin);

        return DB::transaction(function () use ($storeId, $data, $admin) {
            $addon = new ProductAddon;
            $addon->fill($this->values($data) + ['is_active' => true]);
            $addon->store_id = $storeId;
            $addon->save();
            AdminAudit::log('catalog.addon_created', $addon, ['store_id' => $storeId, 'name' => $addon->getTranslations('name')], $admin);

            return $addon;
        });
    }

    /** The store never changes. A new name reaches the products; a new price only those that start using it later. */
    public function update(ProductAddon $addon, array $data, Admin $admin): ProductAddon
    {
        $this->authorize($admin);

        return DB::transaction(function () use ($addon, $data, $admin) {
            $addon = ProductAddon::query()->lockForUpdate()->findOrFail($addon->getKey());
            $before = $addon->getTranslations('name');
            $addon->fill($this->values($data))->save();
            if ($addon->getTranslations('name') !== $before) {
                ProductOption::withTrashed()->where('addon_id', $addon->id)->get()
                    ->each(fn (ProductOption $option) => $option->setTranslations('name', $addon->getTranslations('name'))->save());
            }
            AdminAudit::log('catalog.addon_updated', $addon, ['name' => $addon->getTranslations('name'), 'price_currency' => $addon->price_currency, 'price_amount' => (string) $addon->price_amount], $admin);

            return $addon;
        });
    }

    /** @return array<string, mixed> */
    private function values(array $data): array
    {
        return array_intersect_key($data, array_flip(['name', 'price_currency', 'price_amount', 'is_active']));
    }

    /**
     * An inactive add-on cannot be chosen for further products. With
     * $inProducts its options are switched too, so customers stop (or start)
     * seeing it at once.
     */
    public function setActive(ProductAddon $addon, bool $active, bool $inProducts, Admin $admin): ProductAddon
    {
        $this->authorize($admin);

        return DB::transaction(function () use ($addon, $active, $inProducts, $admin) {
            $addon = ProductAddon::query()->lockForUpdate()->findOrFail($addon->getKey());
            $addon->forceFill(['is_active' => $active])->save();
            $products = [];
            if ($inProducts) {
                foreach ($addon->options()->where('is_active', ! $active)->get() as $option) {
                    $option->forceFill(['is_active' => $active])->save();
                    $products[] = (int) $option->product_id;
                }
            }
            AdminAudit::log($active ? 'catalog.addon_activated' : 'catalog.addon_deactivated', $addon, ['products' => $products], $admin);

            return $addon;
        });
    }

    public function delete(ProductAddon $addon, Admin $admin): void
    {
        $this->authorize($admin);
        DB::transaction(function () use ($addon, $admin) {
            $addon = ProductAddon::query()->lockForUpdate()->findOrFail($addon->getKey());
            $used = $addon->options()->count();
            if ($used > 0) {
                throw new BusinessRuleException(__('admin.addons.errors.in_use', ['count' => $used]), 422, errorCode: 'addon_in_use');
            }
            $addon->delete();
            AdminAudit::log('catalog.addon_deleted', $addon, [], $admin);
        });
    }

    /** Names of the products that use it, for the confirmation dialogs. @return Collection<int, string> */
    public function productNames(ProductAddon $addon): Collection
    {
        return Product::query()->whereIn('id', $addon->options()->select('product_id'))->orderBy('id')->get()->map(fn (Product $product) => (string) $product->name)->values();
    }

    /* ------------------------------------------------------------------ products */

    /** The library add-ons of a product. @return list<int> */
    public function selected(Product $product): array
    {
        return $product->options()->whereNotNull('addon_id')->orderBy('sort_order')->orderBy('id')->pluck('addon_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Makes $addonIds the library add-ons of the product. Only active add-ons
     * of the product's own store can be added; those already there may stay
     * whatever their state.
     *
     * @param  array<int|string>  $addonIds
     */
    public function sync(Product $product, array $addonIds, Admin $admin): void
    {
        $this->authorize($admin);
        $wanted = array_values(array_unique(array_map('intval', $addonIds)));

        DB::transaction(function () use ($product, $wanted, $admin) {
            $product = Product::withTrashed()->lockForUpdate()->findOrFail($product->getKey());
            $current = $this->selected($product);
            $added = array_values(array_diff($wanted, $current));
            $removed = array_values(array_diff($current, $wanted));
            if ($added === [] && $removed === []) {
                return;
            }

            foreach ($product->options()->whereIn('addon_id', $removed)->get() as $option) {
                $this->assertNotInPackage($option);
                $option->delete();
            }
            if ($added !== []) {
                $this->assign($product, $this->group($product), $added);
                $this->priceEverywhere($product);
            }
            AdminAudit::log('catalog.product_addons', $product, ['added' => $added, 'removed' => $removed], $admin);
        });
    }

    /** Removes the add-on from one product; the library keeps it. */
    public function detach(ProductOption $option, Admin $admin): void
    {
        $product = Product::withTrashed()->findOrFail($option->product_id);
        $this->sync($product, array_diff($this->selected($product), [(int) $option->addon_id]), $admin);
    }

    /**
     * Puts an option a product already has into the library. The option keeps
     * its id, its prices and its place; nothing is merged by name.
     */
    public function adopt(ProductOption $option, string $priceCurrency, mixed $priceAmount, Admin $admin): ProductAddon
    {
        $this->authorize($admin);

        return DB::transaction(function () use ($option, $priceCurrency, $priceAmount, $admin) {
            $option = ProductOption::query()->with('group')->lockForUpdate()->findOrFail($option->getKey());
            if ($option->addon_id !== null || $option->group?->kind !== ProductOptionGroup::KIND_ADDON) {
                throw new BusinessRuleException(__('admin.addons.errors.not_an_addon'), 422);
            }
            $addon = $this->create((int) $option->product()->withTrashed()->value('store_id'), [
                'name' => $option->getTranslations('name'), 'price_currency' => $priceCurrency, 'price_amount' => $priceAmount,
            ], $admin);
            $option->forceFill(['addon_id' => $addon->id])->save();

            return $addon;
        });
    }

    /** A package that fixes this option would stop being orderable: it is changed first. */
    public function assertNotInPackage(ProductOption $option): void
    {
        $package = StorePackage::query()->where('is_active', true)
            ->whereHas('items', fn ($q) => $q->where('product_id', $option->product_id))
            ->with(['items' => fn ($q) => $q->where('product_id', $option->product_id)])->get()
            ->first(fn (StorePackage $package) => $package->items->contains(fn ($item) => array_key_exists((int) $option->id, $item->optionMap())));
        if ($package !== null) {
            throw new BusinessRuleException(__('admin.addons.errors.in_package', ['addon' => $option->name, 'package' => $package->name]), 422, errorCode: 'addon_in_package');
        }
    }

    /**
     * The options of these add-ons in the group, in this order. Add-ons the
     * product already uses move with their option; others start to be used
     * and must be active add-ons of the product's store.
     *
     * @param  list<int>  $addonIds
     * @return list<ProductOption>
     */
    public function assign(Product $product, ProductOptionGroup $group, array $addonIds): array
    {
        $current = ProductOption::withTrashed()->where('product_id', $product->id)->whereIn('addon_id', $addonIds)->get()->keyBy('addon_id');
        $new = array_values(array_filter($addonIds, fn (int $id) => ! $current->has($id) || $current[$id]->trashed()));
        $addons = ProductAddon::query()->whereIn('id', $new)->where('store_id', $product->store_id)->where('is_active', true)->lockForUpdate()->get()->keyBy('id');
        if ($addons->count() !== count($new)) {
            throw new BusinessRuleException(__('admin.addons.errors.not_available'), 422, errorCode: 'addon_not_available');
        }
        $options = [];
        foreach ($addonIds as $id) {
            $option = $current->get($id) ?? (new ProductOption)->forceFill(['product_id' => $product->id, 'addon_id' => $id, 'max_quantity' => 1]);
            if ($addons->has($id)) {
                // Chosen (again): the option with its branch prices, as the library names it now.
                $option->forceFill(['is_active' => true, 'deleted_at' => null, 'sort_order' => 1 + (int) $group->options()->max('sort_order')]);
                $option->setTranslations('name', $addons[$id]->getTranslations('name'));
            }
            $option->forceFill(['option_group_id' => $group->id])->save();
            $options[] = $option;
        }

        return $options;
    }

    /** The product's first add-on group, or a new one. */
    private function group(Product $product): ProductOptionGroup
    {
        $groups = ProductOptionGroup::query()->where('product_id', $product->id)->where('kind', ProductOptionGroup::KIND_ADDON)
            ->where('is_active', true)->orderBy('sort_order')->orderBy('id')
            ->withCount(['options as library_count' => fn ($q) => $q->whereNotNull('addon_id')])->get();

        return $groups->firstWhere('library_count', '>', 0) ?? $groups->first() ?? ProductOptionGroup::query()->create([
            'product_id' => $product->id, 'kind' => ProductOptionGroup::KIND_ADDON, 'min_select' => 0, 'max_select' => ProductOptionGroup::NO_LIMIT, 'is_active' => true,
            'name' => ['ar' => __('admin.addons.group_name', [], 'ar'), 'en' => __('admin.addons.group_name', [], 'en')],
            'sort_order' => 1 + (int) ProductOptionGroup::query()->where('product_id', $product->id)->max('sort_order'),
        ]);
    }

    public function priceEverywhere(Product $product): void
    {
        foreach ($product->branchProducts()->get() as $row) {
            $this->price($row);
        }
    }

    /**
     * Gives the product's library add-ons their starting price in a branch
     * that sells the product. Prices already set there are never touched.
     */
    public function price(BranchProduct $row): void
    {
        $options = ProductOption::query()->where('product_id', $row->product_id)->whereNotNull('addon_id')
            ->whereNotIn('id', BranchProductOption::query()->where('branch_product_id', $row->id)->select('product_option_id'))->orderBy('id')->get();
        if ($options->isEmpty()) {
            return;
        }
        $addons = ProductAddon::withTrashed()->whereIn('id', $options->pluck('addon_id'))->get()->keyBy('id');
        foreach ($options as $option) {
            BranchProductOption::query()->create([
                'branch_product_id' => $row->id, 'product_id' => $row->product_id, 'product_option_id' => $option->id, 'is_available' => true,
                'price_delta_currency' => $addons[$option->addon_id]->price_currency, 'price_delta_amount' => $addons[$option->addon_id]->price_amount,
            ]);
        }
    }
}
