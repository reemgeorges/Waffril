<?php

namespace App\Services\Catalog;

use App\Exceptions\BusinessRuleException;
use App\Models\Admin;
use App\Models\BranchProduct;
use App\Models\BranchProductOption;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionGroup;
use App\Services\Audit\AdminAudit;
use App\Support\Auth\AdminPermissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * WAFFRLI (2027-01-06) — the option groups of one product as its form shows
 * and saves them: optional add-ons from the store's library
 * (ProductAddonService), sizes and choices.
 *
 * One row per group:
 *   id, kind, name {ar, en}, min_select, max_select, is_active,
 *   addons  [product_addons.id …]                       (add-on groups)
 *   options [{id, name {ar, en}, max_quantity, is_active}]  (sizes, choices, and add-ons typed for this product only)
 *
 * Option ids, branch prices, carts, packages and orders stay as they are for
 * everything that is kept.
 */
class ProductOptionService
{
    public function __construct(protected ProductAddonService $addons) {}

    private function authorize(Admin $admin): void
    {
        if (! AdminPermissions::allows($admin, 'catalog.manage')) {
            throw new BusinessRuleException(__('admin.errors.forbidden'), 403);
        }
    }

    /** @return Collection<int, ProductOptionGroup> by id, in their order */
    private function groups(Product $product): Collection
    {
        return ProductOptionGroup::query()->where('product_id', $product->id)
            ->with(['options' => fn ($q) => $q->orderBy('id')])->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');
    }

    /** @return array<string, array<string, mixed>> */
    public function rows(Product $product): array
    {
        return $this->groups($product)->mapWithKeys(fn (ProductOptionGroup $group) => ['group-'.$group->id => $this->row($group)])->all();
    }

    /** @return array<string, mixed> */
    private function row(ProductOptionGroup $group): array
    {
        [$linked, $own] = $group->options->partition(fn (ProductOption $option) => $group->isAddon() && $option->addon_id !== null);

        return [
            'id' => $group->id, 'kind' => $group->kind, 'name' => $group->getTranslations('name'), 'is_active' => $group->is_active,
            'min_select' => $group->min_select, 'max_select' => $group->max_select,
            'addons' => $linked->pluck('addon_id')->map(fn ($id) => (int) $id)->values()->all(),
            'options' => $own->mapWithKeys(fn (ProductOption $option) => ['option-'.$option->id => [
                'id' => $option->id, 'addon_id' => $option->addon_id, 'name' => $option->getTranslations('name'),
                'max_quantity' => $option->max_quantity, 'is_active' => $option->is_active,
            ]])->all(),
        ];
    }

    /** The groups and options a form was opened with: only these can be removed by saving it. @return array{groups: list<int>, options: list<int>} */
    public function seen(Product $product): array
    {
        $groups = $this->groups($product);

        return ['groups' => $groups->keys()->all(), 'options' => $groups->flatMap(fn ($group) => $group->options->pluck('id'))->values()->all()];
    }

    /**
     * A group of another product of the store as a new row. Options get new
     * ids and no price; library add-ons stay the same library entries.
     *
     * @return array<string, mixed>
     */
    public function copyRow(int $storeId, int $groupId): array
    {
        $group = ProductOptionGroup::query()->whereHas('product', fn ($q) => $q->where('store_id', $storeId))->with('options.addon')->find($groupId);
        if ($group === null) {
            throw new BusinessRuleException(__('admin.option_groups.errors.not_available'), 422);
        }
        $row = ['id' => null, 'is_active' => true] + $this->row($group);
        $usable = $group->options->filter(fn (ProductOption $option) => $option->addon?->is_active && ! $option->addon->trashed())->pluck('addon_id')->all();
        $row['addons'] = array_values(array_intersect($row['addons'], $usable));
        $row['options'] = array_map(fn (array $option) => ['id' => null, 'addon_id' => null] + $option, $row['options']);

        return $row;
    }

    /**
     * Makes the rows the option groups of the product, in this order.
     * Something added elsewhere since the form was opened (not in $seen) stays.
     *
     * @param  array<array<string, mixed>>  $rows
     * @param  array{groups?: array<int>, options?: array<int>}  $seen
     */
    public function save(Product $product, array $rows, array $seen, Admin $admin): void
    {
        $this->authorize($admin);

        DB::transaction(function () use ($product, $rows, $seen, $admin) {
            $product = Product::withTrashed()->lockForUpdate()->findOrFail($product->getKey());
            $groups = $this->groups($product);
            $before = $this->summary($product);
            $keptGroups = [];
            $keptOptions = [];
            $addonsUsed = [];
            $place = -1;

            foreach ($rows as $row) {
                $group = filled($row['id'] ?? null) ? $groups->get((int) $row['id']) ?? throw $this->changedElsewhere() : null;
                $kind = (string) ($row['kind'] ?? '');
                $addonIds = array_values(array_unique(array_map('intval', $kind === ProductOptionGroup::KIND_ADDON || $group !== null ? (array) ($row['addons'] ?? []) : [])));
                // New add-ons come from the library; rows typed before another kind was chosen are not meant.
                $options = array_filter((array) ($row['options'] ?? []), fn ($option) => $kind !== ProductOptionGroup::KIND_ADDON || filled($option['id'] ?? null));
                if ($group === null && $addonIds === [] && $options === []) {
                    continue;   // the empty group a form starts with
                }
                if (array_intersect($addonIds, $addonsUsed) !== []) {
                    throw new BusinessRuleException(__('admin.option_groups.errors.addon_twice'), 422, errorCode: 'addon_twice');
                }
                $addonsUsed = [...$addonsUsed, ...$addonIds];

                $group = $this->saveGroup($product, $group, $kind, $row, $place);
                $keptGroups[] = $group->id;
                $position = -1;
                foreach ($this->addons->assign($product, $group, $addonIds) as $option) {
                    $this->place($option, $position);
                    $option->save();
                    $keptOptions[] = $option->id;
                }
                foreach ($options as $typed) {
                    $keptOptions[] = $this->saveOption($product, $group, $groups, $typed, $position)->id;
                }
            }

            $this->remove($groups, $keptGroups, $keptOptions, array_map('intval', $seen['groups'] ?? []), array_map('intval', $seen['options'] ?? []));
            $this->addons->priceEverywhere($product);
            $after = $this->summary($product);
            if ($after !== $before) {
                AdminAudit::log('catalog.product_options', $product, ['before' => $before, 'after' => $after], $admin);
            }
        });
    }

    private function saveGroup(Product $product, ?ProductOptionGroup $group, string $kind, array $row, int &$place): ProductOptionGroup
    {
        if (! in_array($kind, [ProductOptionGroup::KIND_SIZE, ProductOptionGroup::KIND_CHOICE, ProductOptionGroup::KIND_ADDON], true)) {
            throw new BusinessRuleException(__('admin.option_groups.errors.not_available'), 422);
        }
        $group ??= new ProductOptionGroup(['product_id' => $product->id]);
        $minimum = max(0, min(50, (int) ($row['min_select'] ?? 0)));
        [$min, $max] = match ($kind) {
            // An optional size of before does not become required by saving the product.
            ProductOptionGroup::KIND_SIZE => $group->exists && $group->kind === $kind ? [$group->min_select, $group->max_select] : [1, 1],
            ProductOptionGroup::KIND_ADDON => [0, ProductOptionGroup::NO_LIMIT],
            default => [$minimum, max(1, $minimum, min(50, (int) ($row['max_select'] ?? 1)))],
        };
        $group->fill(['kind' => $kind, 'min_select' => $min, 'max_select' => $max, 'is_active' => (bool) ($row['is_active'] ?? true)]);
        $this->name($group, (array) ($row['name'] ?? []));
        $this->place($group, $place);
        $group->save();

        return $group;
    }

    /** @param Collection<int, ProductOptionGroup> $groups */
    private function saveOption(Product $product, ProductOptionGroup $group, Collection $groups, array $typed, int &$position): ProductOption
    {
        if (filled($typed['id'] ?? null)) {
            $option = $groups->get($group->id)?->options->firstWhere('id', (int) $typed['id']) ?? throw $this->changedElsewhere();
        } else {
            $option = (new ProductOption)->forceFill(['product_id' => $product->id, 'option_group_id' => $group->id, 'max_quantity' => 1]);
        }
        $option->is_active = (bool) ($typed['is_active'] ?? true);
        if (filled($typed['max_quantity'] ?? null)) {
            $option->max_quantity = max(1, min(ProductOption::MAX_QUANTITY, (int) $typed['max_quantity']));
        }
        // The name of a library add-on is changed in the library.
        if ($option->addon_id === null) {
            $this->name($option, (array) ($typed['name'] ?? []));
        }
        $this->place($option, $position);
        $option->save();

        return $option;
    }

    /** Only written when it changed, so saving an untouched form touches no row. */
    private function name(ProductOptionGroup|ProductOption $model, array $name): void
    {
        $name = array_filter(array_map(fn ($text) => trim((string) $text), $name), 'filled');
        if ($name === []) {
            throw new BusinessRuleException(__('validation.required', ['attribute' => __('admin.fields.name')]), 422);
        }
        if ($model->getTranslations('name') !== $name) {
            $model->setTranslations('name', $name);
        }
    }

    /** Keeps a position that already follows the one before it; otherwise moves the row behind it. */
    private function place(ProductOptionGroup|ProductOption $model, int &$previous): void
    {
        if (! $model->exists || (int) $model->sort_order <= $previous) {
            $model->sort_order = $previous + 1;
        }
        $previous = (int) $model->sort_order;
    }

    /** @param Collection<int, ProductOptionGroup> $groups */
    private function remove(Collection $groups, array $keptGroups, array $keptOptions, array $seenGroups, array $seenOptions): void
    {
        foreach ($groups as $group) {
            $removeGroup = ! in_array($group->id, $keptGroups, true) && in_array($group->id, $seenGroups, true);
            foreach ($group->options as $option) {
                if (in_array($option->id, $keptOptions, true) || ! ($removeGroup || in_array($option->id, $seenOptions, true))) {
                    continue;
                }
                $this->addons->assertNotInPackage($option);
                $option->delete();
            }
            if ($removeGroup) {
                $group->delete();
            }
        }
    }

    /** What the audit log shows: each group with its options. @return array<string, list<string>> */
    private function summary(Product $product): array
    {
        return $this->groups($product)->mapWithKeys(fn (ProductOptionGroup $group) => ["#{$group->id} {$group->getTranslation('name', 'ar')} ({$group->kind} {$group->min_select}-{$group->max_select})".($group->is_active ? '' : ' ✕') => $group->options->map(fn (ProductOption $option) => $option->getTranslation('name', 'ar').($option->is_active ? '' : ' ✕'))->all()])->all();
    }

    private function changedElsewhere(): BusinessRuleException
    {
        return new BusinessRuleException(__('admin.option_groups.errors.changed_elsewhere'), 409, errorCode: 'options_changed');
    }

    /* ------------------------------------------------------------------ prices */

    /**
     * Every option of a group in every branch that sells the product, with
     * the price it has there (null: not offered there yet).
     *
     * @return list<array{row: BranchProduct, option: ProductOption, price: ?BranchProductOption}>
     */
    public function prices(Product $product, int $groupId): array
    {
        $rows = BranchProduct::query()->where('product_id', $product->id)->with(['branch', 'options'])->orderBy('branch_id')->get();
        $options = ProductOption::query()->where('product_id', $product->id)->where('option_group_id', $groupId)->orderBy('sort_order')->orderBy('id')->get();
        $list = [];
        foreach ($rows as $row) {
            foreach ($options as $option) {
                $list[] = ['row' => $row, 'option' => $option, 'price' => $row->options->firstWhere('product_option_id', $option->id)];
            }
        }

        return $list;
    }

    /**
     * Prices and availability of this product's options in its branches.
     * Lines without a currency keep what they have.
     *
     * @param  array<array{branch_product_id: int, product_option_id: int, currency: ?string, amount: mixed, is_available: bool}>  $lines
     */
    public function savePrices(Product $product, array $lines, Admin $admin): void
    {
        $this->authorize($admin);

        DB::transaction(function () use ($product, $lines, $admin) {
            $rows = BranchProduct::query()->where('product_id', $product->id)->pluck('id')->all();
            $options = ProductOption::query()->where('product_id', $product->id)->pluck('id')->all();
            $changed = [];
            foreach ($lines as $line) {
                if (! in_array((int) $line['branch_product_id'], $rows, true) || ! in_array((int) $line['product_option_id'], $options, true)) {
                    throw $this->changedElsewhere();
                }
                $price = BranchProductOption::query()->firstOrNew(['branch_product_id' => (int) $line['branch_product_id'], 'product_option_id' => (int) $line['product_option_id']]);
                $priced = filled($line['currency'] ?? null) && filled($line['amount'] ?? null);
                if (! $price->exists && ! $priced) {
                    continue;
                }
                $price->is_available = (bool) $line['is_available'];
                if ($priced) {
                    $price->fill(['price_delta_currency' => strtoupper((string) $line['currency'])]);
                    if (! is_numeric($price->price_delta_amount) || (float) $price->price_delta_amount !== (float) $line['amount']) {
                        $price->price_delta_amount = $line['amount'];
                    }
                }
                if ($price->isDirty()) {
                    $price->save();
                    $changed[] = ['branch_product' => $price->branch_product_id, 'option' => $price->product_option_id, 'currency' => $price->price_delta_currency, 'amount' => (string) $price->price_delta_amount, 'is_available' => $price->is_available];
                }
            }
            if ($changed !== []) {
                AdminAudit::log('catalog.product_option_prices', $product, ['changed' => $changed], $admin);
            }
        });
    }
}
