<?php

namespace App\Console\Commands\Waffrli;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Category;
use App\Models\Currency;
use App\Models\Product;
use App\Models\Store;
use App\Services\Currency\OperationalMoney;
use App\Support\Money\Denomination;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * WAFFRLI (2026-12-05) — imports REAL products and prices into stores that
 * already exist (for example the Hama catalogue), from a JSON file in which
 * every price has a recorded source.
 *
 *   php artisan waffrli:catalog-products /path/to/products.json [--dry-run] [--update-prices]
 *
 *   {
 *     "currency": "SYP",          // the operational currency customers pay in
 *     "denomination": "new",      // the pound the prices are written in: "new" or "old"
 *     "collected_at": "2026-12-10",
 *     "products": [{
 *       "store": "hama-orontes-w371239336",      // existing store slug (never created here)
 *       "name_ar": "شاورما دجاج", "name_en": "Chicken shawarma",
 *       "description_ar": "…", "description_en": "…",            // optional
 *       "price": "25",                           // in the file's denomination
 *       "categories": [{"slug": "shawarma", "ar": "شاورما", "en": "Shawarma"}],  // optional
 *       "branches": [12],                         // optional; default: all the store's branches
 *       "available": true,                        // optional, default true
 *       "source": {"type": "menu_photo", "reference": "Menu photographed at the store", "url": null,
 *                  "collected_at": "2026-12-10"}
 *     }]
 *   }
 *
 * Rules:
 *  - The whole file is checked first. One invalid row refuses the file and
 *    nothing is written; a valid file is written in one transaction.
 *  - Every row needs a source: a "url" or a "reference", and a collection
 *    date. Nothing is generated, estimated or copied from another store.
 *  - Prices are typed as on the menu, in Syrian pounds, and stored the way
 *    the admin panel stores a typed price (OperationalMoney::toBase): in the
 *    accounting base currency, only when converting back gives exactly the
 *    menu price. The exchange rate is the one stored in the database
 *    (currencies table) at the time of the import. It must be approved:
 *    either it equals WAFFRLI_APPROVED_OPERATIONAL_RATE, or the operator
 *    confirms the same value with --rate (the command shows it). A rate that
 *    changed since then refuses the file. 1 new SYP = 100 old SYP
 *    (App\Support\Money\Denomination).
 *  - Stores and branches are never created or modified, and branches are not
 *    opened for orders: an admin turns on "Accepting orders" after review.
 *  - A product already in the store (same English or Arabic name) is kept
 *    as it is. Only a missing branch price is added. An existing price
 *    changes only with --update-prices.
 *  - Each run that writes is logged, with the file checksum, every source
 *    and every change, on the private disk: catalog/products-imports/.
 *
 * CSV (one product per line, UTF-8, header row) is read into the same
 * structure; --currency and --denomination give the file-level values:
 *
 *   store,name_ar,name_en,price,description_ar,description_en,category_slug,category_ar,category_en,
 *   branches,available,source_type,source_url,source_reference,collected_at
 *
 * "branches" is a list of branch ids separated by "|", "available" is 1/0.
 * Other columns are ignored, and a line without name and price is skipped,
 * so the collection sheets (docs/catalog/collection/) import as they are.
 * See docs/catalog/products-template.csv.
 *
 * Product photos are imported afterwards with waffrli:catalog-media
 * (kind "product"), which needs the product to exist.
 */
class CatalogProductsCommand extends Command
{
    protected $signature = 'waffrli:catalog-products {file : JSON or CSV file with the products and their sources}
        {--currency= : CSV only: the currency of the prices (e.g. SYP)}
        {--denomination= : CSV only: the pound the prices are written in (new or old)}
        {--dry-run : Check everything and show what would change, write nothing}
        {--update-prices : Also change the price of existing branch products when it differs}
        {--rate= : Confirms the exchange rate stored in the database (displayed pounds per base unit, as the admin panel shows it), when no approved rate is configured}';

    protected $description = 'Import real products and prices (with recorded sources) into existing stores';

    public const LOG_DISK = 'local';

    public const LOG_DIR = 'catalog/products-imports';

    /** @var array<string, int> */
    protected array $counts = [
        'products_created' => 0, 'products_kept' => 0, 'branch_prices_created' => 0,
        'branch_prices_updated' => 0, 'branch_prices_kept' => 0, 'categories_created' => 0,
    ];

    /** @var list<array<string, mixed>> */
    protected array $changes = [];

    /** The exchange rate used (displayed pounds per base unit), null when base and operational are the same. */
    protected ?string $rate = null;

    /** @var array<string, array{ar: string, en: string}> new categories named anywhere in the file, by slug */
    protected array $namedCategories = [];

    public function handle(): int
    {
        // Laravel may reuse one command instance for several calls in a process.
        $this->counts = array_map(fn () => 0, $this->counts);
        $this->changes = [];
        $this->namedCategories = [];
        OperationalMoney::flush();

        $file = (string) $this->argument('file');
        if (! is_file($file)) {
            $this->error("File not found: {$file}");

            return self::FAILURE;
        }
        $raw = (string) file_get_contents($file);
        try {
            $data = strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'csv' ? $this->fromCsv($raw) : json_decode($raw, true);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if (! is_array($data) || ! is_array($data['products'] ?? null) || $data['products'] === []) {
            $this->error('The file must be a JSON object with a non-empty "products" list.');

            return self::FAILURE;
        }

        try {
            $currency = $this->currency($data);
            $denomination = $this->denomination($data, $currency);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($data['products'] as $row) {
            foreach ((array) (((array) $row)['categories'] ?? []) as $c) {
                if (is_array($c) && trim((string) ($c['ar'] ?? '')) !== '' && trim((string) ($c['en'] ?? '')) !== '') {
                    $this->namedCategories[(string) ($c['slug'] ?? '')] ??= ['ar' => trim($c['ar']), 'en' => trim($c['en'])];
                }
            }
        }

        $rows = [];
        $errors = [];
        $seen = [];
        foreach ($data['products'] as $i => $row) {
            $label = '#'.($i + 1).' '.($row['name_en'] ?? $row['name_ar'] ?? '?');
            try {
                $checked = $this->check((array) $row, $data, $currency, $denomination);
                $key = $checked['store']->id.'|'.Str::slug($checked['name_en']);
                if (isset($seen[$key])) {
                    throw new RuntimeException("same product as row {$seen[$key]}");
                }
                $seen[$key] = $i + 1;
                $rows[] = $checked + ['label' => $label];
            } catch (RuntimeException $e) {
                $errors[] = "{$label}: {$e->getMessage()}";
            }
        }
        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->warn("Refused {$error}");
            }
            $this->error(count($errors).' invalid row(s). Nothing was written: fix the file and run again.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $apply = function () use ($rows) {
            foreach ($rows as $row) {
                $this->import($row);
            }
        };
        if ($dry) {
            // Same code path, rolled back: the dry run shows exactly what a real run would do.
            DB::beginTransaction();
            try {
                $apply();
            } finally {
                DB::rollBack();
            }
        } else {
            DB::transaction($apply);
        }

        foreach ($this->changes as $change) {
            $this->line(($dry ? '[dry-run] ' : '').$change['action'].': '.$change['store'].' / '.$change['product']
                .(isset($change['price']) ? ' = '.$change['price'].' '.$currency->code.' ('.$denomination.')' : ''));
        }
        $summary = collect($this->counts)->map(fn ($n, $k) => "{$k}={$n}")->implode(', ');
        $this->info(($dry ? 'Dry run, nothing written. ' : '').$summary);

        if (! $dry) {
            $log = self::LOG_DIR.'/'.now()->format('Ymd-His').'-'.substr(hash('sha256', $raw), 0, 12).'.json';
            Storage::disk(self::LOG_DISK)->put($log, json_encode([
                'file' => basename($file), 'sha256' => hash('sha256', $raw), 'imported_at' => now()->toIso8601String(),
                'currency' => $currency->code, 'denomination' => $denomination,
                'base_currency' => OperationalMoney::base()->code, 'exchange_rate' => $this->rate,
                'update_prices' => (bool) $this->option('update-prices'), 'counts' => $this->counts, 'changes' => $this->changes,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->line("Log: storage/app/private/{$log}");
        }

        $closed = collect($rows)->pluck('branches')->flatten()->filter(fn (Branch $b) => ! $b->is_accepting_orders)->unique('id');
        if ($closed->isNotEmpty()) {
            $this->warn($closed->count().' branch(es) with imported products do not accept orders yet. Review their menus, then turn on "Accepting orders" in the admin panel.');
        }

        return self::SUCCESS;
    }

    /** @return array<string, mixed> the JSON structure */
    protected function fromCsv(string $raw): array
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw); // spreadsheet BOM
        $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', (string) $raw), fn ($l) => trim($l) !== ''));
        if (count($lines) < 2) {
            throw new RuntimeException('The CSV needs a header row and at least one product.');
        }
        $header = array_map(fn ($h) => strtolower(trim($h)), str_getcsv(array_shift($lines)));
        foreach (['store', 'name_ar', 'name_en', 'price'] as $required) {
            if (! in_array($required, $header, true)) {
                throw new RuntimeException("The CSV header has no \"{$required}\" column.");
            }
        }
        $products = [];
        foreach ($lines as $n => $line) {
            $cells = str_getcsv($line);
            if (count($cells) !== count($header)) {
                throw new RuntimeException('CSV line '.($n + 2).' has '.count($cells).' cells, the header has '.count($header).'.');
            }
            $c = array_map(fn ($v) => trim((string) $v), array_combine($header, $cells));
            if (($c['name_ar'] ?? '') === '' && ($c['name_en'] ?? '') === '' && ($c['price'] ?? '') === '') {
                continue; // a store line of a collection sheet with no product filled in yet
            }
            $category = ($c['category_slug'] ?? '') === '' ? [] : [array_filter(['slug' => $c['category_slug'], 'ar' => $c['category_ar'] ?? '', 'en' => $c['category_en'] ?? ''])];
            $products[] = array_filter([
                'store' => $c['store'], 'name_ar' => $c['name_ar'], 'name_en' => $c['name_en'], 'price' => $c['price'],
                'description_ar' => $c['description_ar'] ?? null, 'description_en' => $c['description_en'] ?? null,
                'categories' => $category,
                'branches' => ($c['branches'] ?? '') === '' ? null : explode('|', $c['branches']),
                'available' => ($c['available'] ?? '') === '' ? null : in_array(strtolower($c['available']), ['1', 'yes', 'true'], true),
                'source' => array_filter(['type' => $c['source_type'] ?? null, 'url' => $c['source_url'] ?? null,
                    'reference' => $c['source_reference'] ?? null, 'collected_at' => $c['collected_at'] ?? null], fn ($v) => $v !== null && $v !== ''),
            ], fn ($v) => $v !== null && $v !== '' && $v !== []);
        }

        return ['currency' => $this->option('currency'), 'denomination' => $this->option('denomination'), 'products' => $products];
    }

    protected function currency(array $data): Currency
    {
        $operational = OperationalMoney::currency();
        if (OperationalMoney::base() === null || $operational === null) {
            throw new RuntimeException('No default currency or no operational currency is configured.');
        }
        $code = strtoupper(trim((string) ($data['currency'] ?? '')));
        if ($code !== $operational->code) {
            throw new RuntimeException("\"currency\" must be the operational currency customers pay in ({$operational->code}).");
        }
        if (OperationalMoney::rate() === null) {
            throw new RuntimeException("No exchange rate between {$operational->code} and ".OperationalMoney::base()->code.' is stored.');
        }
        $this->rate = OperationalMoney::sameAsBase() ? null : (string) Denomination::presentRate(OperationalMoney::rate(), $operational);
        if ($this->rate !== null) {
            $base = OperationalMoney::base()->code;
            $this->line("Exchange rate stored in the database: 1 {$base} = {$this->rate} {$operational->code}"
                .(Denomination::displayName($operational) ? ' ('.Denomination::displayName($operational).')' : ''));
            $confirmed = $this->option('rate');
            if ($confirmed !== null && $confirmed !== '') {
                if (! is_numeric($confirmed) || BigDecimal::of((string) $confirmed)->compareTo(BigDecimal::of($this->rate)) !== 0) {
                    throw new RuntimeException("--rate={$confirmed} is not the rate stored in the database ({$this->rate}). Nothing was written.");
                }
            } elseif (! OperationalMoney::rateApproved()) {
                throw new RuntimeException("The stored rate is not the approved one (WAFFRLI_APPROVED_OPERATIONAL_RATE). Check it in the admin panel, then confirm it with --rate={$this->rate}.");
            }
        }

        return $operational;
    }

    /** The denomination the file's prices are written in ("new"/"old" for SYP; the code itself otherwise). */
    protected function denomination(array $data, Currency $currency): string
    {
        $stored = Denomination::storedName($currency);
        if ($stored === null) {
            return $currency->code;
        }
        $allowed = array_unique([Denomination::displayName($currency), $stored]);
        $value = (string) ($data['denomination'] ?? '');
        if (! in_array($value, $allowed, true)) {
            throw new RuntimeException('"denomination" is required: the pound the prices are written in, '.implode(' or ', $allowed)
                .' (1 '.Denomination::displayName($currency).' = '.Denomination::factor($currency).' '.$stored.').');
        }

        return $value;
    }

    /** @return array<string, mixed> */
    protected function check(array $row, array $file, Currency $currency, string $denomination): array
    {
        $text = fn (string $key, int $max) => ($v = trim((string) ($row[$key] ?? ''))) !== '' && mb_strlen($v) <= $max
            ? $v : throw new RuntimeException("\"{$key}\" is required (at most {$max} characters)");

        $store = Store::query()->where('slug', (string) ($row['store'] ?? ''))->first()
            ?? throw new RuntimeException('unknown store "'.($row['store'] ?? '').'" (stores are never created here)');
        $nameAr = $text('name_ar', 255);
        $nameEn = $text('name_en', 255);
        if (Str::slug($nameEn) === '') {
            throw new RuntimeException('"name_en" must contain letters or digits');
        }

        $source = (array) ($row['source'] ?? []);
        if (trim((string) ($source['url'] ?? '')) === '' && trim((string) ($source['reference'] ?? '')) === '') {
            throw new RuntimeException('no source: give source.url or source.reference');
        }
        if (isset($source['url']) && $source['url'] !== null && ! filter_var($source['url'], FILTER_VALIDATE_URL)) {
            throw new RuntimeException('source.url is not a URL');
        }
        $collected = (string) ($source['collected_at'] ?? $file['collected_at'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $collected) || $collected > now()->toDateString()) {
            throw new RuntimeException('no valid collection date (source.collected_at or collected_at, YYYY-MM-DD, not in the future)');
        }

        $price = $this->storedPrice($row['price'] ?? null, $currency, $denomination);

        $all = $store->branches()->get();
        $ids = $row['branches'] ?? null;
        if ($ids === null) {
            $branches = $all;
        } else {
            $branches = $all->whereIn('id', array_map('intval', (array) $ids))->values();
            if ($branches->count() !== count(array_unique((array) $ids))) {
                throw new RuntimeException('"branches" lists a branch that is not one of this store\'s branches');
            }
        }
        if ($branches->isEmpty()) {
            throw new RuntimeException('the store has no branch to price the product in');
        }

        $categories = [];
        foreach ((array) ($row['categories'] ?? []) as $c) {
            $c = is_string($c) ? ['slug' => $c] : (array) $c;
            $slug = (string) ($c['slug'] ?? '');
            if (! preg_match('/^[a-z0-9][a-z0-9-]{0,119}$/', $slug)) {
                throw new RuntimeException("invalid category slug \"{$slug}\"");
            }
            if (! isset($this->namedCategories[$slug]) && ! Category::query()->where('slug', $slug)->exists()) {
                throw new RuntimeException("category \"{$slug}\" does not exist: give its \"ar\" and \"en\" names (in this row or another) to create it");
            }
            $categories[] = $slug;
        }

        return [
            'store' => $store, 'branches' => $branches, 'name_ar' => $nameAr, 'name_en' => $nameEn,
            'description_ar' => trim((string) ($row['description_ar'] ?? '')) ?: null,
            'description_en' => trim((string) ($row['description_en'] ?? '')) ?: null,
            'price' => $price, 'typed_price' => (string) $row['price'], 'available' => (bool) ($row['available'] ?? true),
            'categories' => $categories,
            'source' => ['type' => $source['type'] ?? null, 'url' => $source['url'] ?? null, 'reference' => $source['reference'] ?? null, 'collected_at' => $collected],
        ];
    }

    /** The menu price as a storable base amount (what the admin panel stores for the same typed price). */
    protected function storedPrice(mixed $value, Currency $currency, string $denomination): BigDecimal
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new RuntimeException('"price" is required');
        }
        try {
            $typed = Money::of((string) $value);
        } catch (MathException) {
            throw new RuntimeException('"price" is not a number');
        }
        if ($typed->isNegativeOrZero()) {
            throw new RuntimeException('"price" must be greater than zero');
        }

        $stored = Denomination::storedName($currency);
        if ($stored !== null && $denomination === $stored) {
            // Written in old pounds: the same amount in new pounds, exactly (1 new = 100 old).
            $decimals = (int) (config("waffrli.currency.denominations.{$currency->code}.decimals.{$stored}") ?? 0);
            if (! $typed->toScale($decimals, RoundingMode::DOWN)->isEqualTo($typed)) {
                throw new RuntimeException("\"price\" has more decimals than the {$denomination} pound allows");
            }
            $typed = $typed->dividedBy(Denomination::factor($currency), 12, RoundingMode::UNNECESSARY);
        }

        $result = OperationalMoney::toBase($typed);
        if ($result['exact'] === null) {
            $near = collect([$result['lower'], $result['upper']])->filter()
                ->map(fn (BigDecimal $v) => (string) Denomination::present($v, $currency))->implode(' or ');
            throw new RuntimeException("\"price\" {$typed} cannot be stored exactly at the current exchange rate".($near !== '' ? " (nearest: {$near})" : ''));
        }

        return BigDecimal::of($result['exact']);
    }

    protected function import(array $row): void
    {
        $store = $row['store'];
        $slug = Str::slug($row['name_en']);
        $product = Product::withTrashed()->where('store_id', $store->id)->get()->first(fn (Product $p) => Str::slug((string) $p->getTranslation('name', 'en', false)) === $slug
            || trim((string) $p->getTranslation('name', 'ar', false)) === $row['name_ar']);

        $base = ['store' => $store->slug, 'product' => $row['name_en'], 'source' => $row['source']];
        if ($product === null) {
            $product = Product::create([
                'store_id' => $store->id,
                'name' => ['ar' => $row['name_ar'], 'en' => $row['name_en']],
                'description' => array_filter(['ar' => $row['description_ar'], 'en' => $row['description_en']]),
                'is_active' => true,
            ]);
            $product->categories()->syncWithoutDetaching($this->categoryIds($row['categories']));
            $this->counts['products_created']++;
            $this->changes[] = $base + ['action' => 'product created', 'product_id' => $product->id];
        } else {
            // Kept as it is: names, description, photo, categories and status may have been edited by an admin.
            $this->counts['products_kept']++;
        }
        if ($product->trashed()) {
            $this->changes[] = $base + ['action' => 'skipped (product deleted in the admin panel)', 'product_id' => $product->id];

            return;
        }

        foreach ($row['branches'] as $branch) {
            $existing = BranchProduct::query()->where('branch_id', $branch->id)->where('product_id', $product->id)->first();
            $price = (string) $row['price'];
            $change = $base + ['branch_id' => $branch->id, 'product_id' => $product->id, 'price' => $row['typed_price'], 'stored_price' => $price];
            if ($existing === null) {
                BranchProduct::create([
                    'branch_id' => $branch->id, 'product_id' => $product->id, 'store_id' => $store->id,
                    'price' => $price, 'is_available' => $row['available'],
                ]);
                $this->counts['branch_prices_created']++;
                $this->changes[] = $change + ['action' => 'price added'];
            } elseif (! BigDecimal::of((string) $existing->price)->isEqualTo($row['price']) && $this->option('update-prices')) {
                $old = (string) $existing->price;
                $existing->forceFill(['price' => $price])->save();
                $this->counts['branch_prices_updated']++;
                $this->changes[] = $change + ['action' => 'price updated', 'previous_stored_price' => $old];
            } else {
                $this->counts['branch_prices_kept']++;
            }
        }
    }

    /**
     * @param  list<string>  $categories  slugs
     * @return list<int>
     */
    protected function categoryIds(array $categories): array
    {
        $ids = [];
        foreach ($categories as $slug) {
            $category = Category::query()->where('slug', $slug)->first();
            if ($category === null) {
                $category = Category::create(['name' => $this->namedCategories[$slug], 'slug' => $slug, 'is_active' => true]);
                $this->counts['categories_created']++;
            }
            $ids[] = $category->id;
        }

        return $ids;
    }
}
