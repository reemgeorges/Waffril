<?php

namespace App\Console\Commands\Waffrli;

use App\Models\BranchProduct;
use App\Models\Currency;
use App\Models\StorePackage;
use App\Services\Functional\Currency\CurrencyConverter;
use App\Support\Catalog\CatalogPrice;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Console\Command;

/**
 * WAFFRLI (2026-12-29) — READ-ONLY report of package prices that look wrong:
 * a price typed in old pounds (100 × too high), a USD number saved as SYP, a
 * price of zero, a USD price without a store rate, or every product marked
 * free. It compares each package with its products bought separately at one of
 * its branches (without option extras). It never writes: a flagged price is
 * corrected by staff on the package page (docs/waffrli/package-prices.md).
 */
class PackagePriceCheckCommand extends Command
{
    /** Outside this range (package price / its products' prices) the price is flagged. */
    private const LOW = '0.1';

    private const HIGH = '10';

    protected $signature = 'waffrli:package-price-check {--all : List every package, not only the flagged ones}';

    protected $description = 'Read-only: list store packages whose price or free items look wrong';

    public function handle(CurrencyConverter $converter): int
    {
        $syp = Currency::query()->where('code', CatalogPrice::SYP)->first();
        $base = Currency::query()->default()->first();
        if ($syp === null || $base === null) {
            $this->error('The SYP or the base currency is missing.');

            return self::FAILURE;
        }
        $rows = [];
        $checked = $flagged = 0;
        foreach (StorePackage::query()->with(['store', 'items', 'branches'])->orderBy('id')->lazyById(200) as $package) {
            $checked++;
            $price = CatalogPrice::sypStored($package->price_currency, $package->price_amount, $package->store);
            $separate = $this->separately($package, $syp, $base, $converter);
            $ratio = $price !== null && $separate !== null && $separate->isPositive() ? $price->dividedBy($separate, 3, RoundingMode::HALF_UP) : null;
            $flags = array_keys(array_filter([
                'usd_without_store_rate' => $price === null,
                'zero_price' => $price !== null && $price->isZero(),
                'too_high' => $ratio !== null && $ratio->isGreaterThan(self::HIGH),
                'too_low' => $ratio !== null && ! $price->isZero() && $ratio->isLessThan(self::LOW),
                'all_items_free' => $package->items->isNotEmpty() && $package->items->every(fn ($i) => (bool) $i->is_free),
            ]));
            $flagged += $flags === [] ? 0 : 1;
            if ($flags === [] && ! $this->option('all')) {
                continue;
            }
            $shown = fn (?BigDecimal $v) => $v === null ? '—' : Denomination::presentString(Money::roundTo($v, (int) $syp->decimals), $syp);
            $rows[] = [$package->id, $package->store_id, $package->is_active ? 'yes' : 'no', $package->price_currency, (string) $package->price_amount,
                $shown($price), $shown($separate), $ratio === null ? '—' : (string) $ratio, implode(', ', $flags) ?: 'ok'];
        }
        if ($rows !== []) {
            $this->table(['Package', 'Store', 'Active', 'Currency', 'Stored amount', 'Customer price (SYP shown)', 'Products separately (SYP shown)', 'Ratio', 'Check'], $rows);
        }
        $this->info("Packages checked: {$checked}. To review: {$flagged}. Nothing was changed.");

        return self::SUCCESS;
    }

    /** The package's products at their own prices (stored SYP) at the first branch that prices them all, or null. */
    private function separately(StorePackage $package, Currency $syp, Currency $base, CurrencyConverter $converter): ?BigDecimal
    {
        foreach ($package->branches as $row) {
            $prices = BranchProduct::query()->where('branch_id', $row->branch_id)->whereIn('product_id', $package->items->pluck('product_id'))->get()->keyBy('product_id');
            $total = BigDecimal::zero();
            foreach ($package->items as $item) {
                $bp = $prices->get($item->product_id);
                $unit = match (true) {
                    $bp === null => null,
                    $bp->price_currency !== null => CatalogPrice::sypStored($bp->price_currency, $bp->price_amount, $package->store),
                    default => $converter->convert((string) $bp->price, $base, $syp),
                };
                if ($unit === null) {
                    continue 2;
                }
                $total = $total->plus($unit->multipliedBy($item->quantity));
            }

            return $total;
        }

        return null;
    }
}
