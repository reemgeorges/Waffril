<?php

namespace Tests\Feature\Catalog;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Category;
use App\Models\City;
use App\Models\Currency;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\User;
use App\Models\UserAddress;
use App\Services\Currency\OperationalMoney;
use Database\Seeders\HamaRealCatalogSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * WAFFRLI (2026-12-05) — waffrli:catalog-products: real products and prices
 * into existing stores. Every price needs a source, prices are converted
 * once into the stored denomination (old SYP), a file with one bad row
 * writes nothing, and existing data is never rewritten without a flag.
 */
class CatalogProductsImportTest extends CustomerTestCase
{
    protected bool $seedDemo = false;

    protected Store $store;

    protected Branch $branch;

    protected string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        // As in production: USD is the accounting base, customers pay in SYP
        // (stored rate 13000 old SYP per USD = the approved 130 new SYP).
        Currency::query()->create(['code' => 'USD', 'name' => ['ar' => 'دولار', 'en' => 'US Dollar'], 'symbol' => '$', 'decimals' => 2, 'exchange_rate' => '1', 'is_active' => true])
            ->forceFill(['is_default' => true])->save();
        Currency::query()->create(['code' => 'SYP', 'name' => ['ar' => 'ليرة سورية', 'en' => 'Syrian Pound'], 'symbol' => 'ل.س', 'decimals' => 0, 'exchange_rate' => '13000', 'is_active' => true]);
        config(['waffrli.currency.customer_currencies' => ['SYP'], 'waffrli.currency.operational_default' => 'SYP', 'waffrli.currency.approved_operational_rate' => '130']);
        $this->seed(HamaRealCatalogSeeder::class);
        $this->store = Store::where('slug', HamaRealCatalogSeeder::catalog()['stores'][0]['slug'])->firstOrFail();
        $this->branch = $this->store->branches()->firstOrFail();
        $this->dir = sys_get_temp_dir().'/waffrli-products-'.uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->dir}/*"));
        rmdir($this->dir);
        parent::tearDown();
    }

    protected function row(array $overrides = []): array
    {
        return array_merge([
            'store' => $this->store->slug,
            'name_ar' => 'شاورما دجاج', 'name_en' => 'Chicken shawarma',
            'price' => '25',
            'categories' => [['slug' => 'shawarma', 'ar' => 'شاورما', 'en' => 'Shawarma']],
            'source' => ['type' => 'menu_photo', 'reference' => 'Menu photographed at the store', 'collected_at' => '2026-12-01'],
        ], $overrides);
    }

    protected function file(array $rows, array $top = []): string
    {
        $path = "{$this->dir}/products-".uniqid().'.json';
        file_put_contents($path, json_encode(array_merge(['currency' => 'SYP', 'denomination' => 'new', 'products' => $rows], $top), JSON_UNESCAPED_UNICODE));

        return $path;
    }

    protected function price(Product $product): string
    {
        return (string) BranchProduct::where('branch_id', $this->branch->id)->where('product_id', $product->id)->value('price');
    }

    public function test_imports_menu_prices_in_new_pounds_exactly_like_the_admin_panel(): void
    {
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([
            $this->row(),
            $this->row(['name_ar' => 'فلافل', 'name_en' => 'Falafel sandwich', 'price' => '7.50', 'categories' => ['shawarma'],
                'source' => ['type' => 'website', 'url' => 'https://example.org/menu', 'collected_at' => '2026-12-02']]),
        ])])->assertSuccessful()->expectsOutputToContain('do not accept orders yet');

        $shawarma = Product::where('store_id', $this->store->id)->where('name->en', 'Chicken shawarma')->firstOrFail();
        $falafel = Product::where('store_id', $this->store->id)->where('name->en', 'Falafel sandwich')->firstOrFail();
        // Stored in the base currency, the amount that converts back to the menu price exactly.
        $this->assertSame('0.1923', $this->price($shawarma), '25 new SYP = 2500 old SYP = 0.1923 USD (back: 2499.9 → 2500).');
        $this->assertSame('0.0577', $this->price($falafel), '7.50 new SYP = 750 old SYP = 0.0577 USD.');
        $this->assertSame('25.00', OperationalMoney::fromBase($this->price($shawarma))->dividedBy(100, 2)->__toString());
        $this->assertSame('شاورما دجاج', $shawarma->getTranslation('name', 'ar'));
        $this->assertSame(['shawarma'], $shawarma->categories()->pluck('slug')->all());
        $this->assertSame(1, Category::where('slug', 'shawarma')->count());

        // Stores and branches are not modified: ordering stays off until an admin reviews the menu.
        $this->assertFalse($this->branch->fresh()->is_accepting_orders);
        $this->assertSame(411, Store::count());

        // Every written run is logged with its sources on the private disk.
        $logs = Storage::disk('local')->files('catalog/products-imports');
        $this->assertCount(1, $logs);
        $log = json_decode(Storage::disk('local')->get($logs[0]), true);
        $this->assertSame(['products_created' => 2, 'products_kept' => 0, 'branch_prices_created' => 2, 'branch_prices_updated' => 0, 'branch_prices_kept' => 0, 'categories_created' => 1], $log['counts']);
        $this->assertSame('https://example.org/menu', collect($log['changes'])->firstWhere('product', 'Falafel sandwich')['source']['url']);

        // The customer API shows the price in new pounds.
        $city = City::where('name->en', 'Hama')->firstOrFail();
        $user = User::factory()->create(['is_active' => true, 'phone' => '+963944123457']);
        UserAddress::create(['user_id' => $user->id, 'city_id' => $city->id, 'address_line' => 'Hama', 'lat' => 35.135, 'lng' => 36.75, 'is_default' => true]);
        $json = $this->api($this->loginCustomer($user))->getJson("/api/v1/customer/branches/{$this->branch->id}/products/{$shawarma->id}")->assertOk()->json();
        $this->assertStringContainsString('"25.00"', json_encode($json));
        $this->assertStringNotContainsString('0.1923', json_encode($json));
    }

    public function test_base_currency_syp_and_unapproved_rates(): void
    {
        // Rate no longer the approved one: refused, like typed prices in the admin panel.
        config(['waffrli.currency.approved_operational_rate' => '140']);
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()])])->assertFailed()
            ->expectsOutputToContain('not the approved one');
        $this->assertSame(0, Product::count());

        // SYP as the accounting base: stored in old pounds, no exchange rate involved.
        Currency::query()->update(['is_default' => false]);
        Currency::where('code', 'SYP')->firstOrFail()->forceFill(['is_default' => true, 'exchange_rate' => '1'])->save();
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()])])->assertSuccessful();
        $this->assertSame('2500.0000', $this->price(Product::firstOrFail()));
    }

    public function test_the_exchange_rate_is_read_from_the_database_and_confirmed(): void
    {
        // No approved rate configured: the operator confirms the rate the database holds.
        config(['waffrli.currency.approved_operational_rate' => null]);
        Currency::where('code', 'SYP')->update(['exchange_rate' => '14000']); // 140 new SYP per USD
        OperationalMoney::flush();

        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()])])->assertFailed()
            ->expectsOutputToContain('1 USD = 140 SYP (new)')->expectsOutputToContain('--rate=140');
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()]), '--rate' => '130'])->assertFailed()
            ->expectsOutputToContain('not the rate stored in the database (140)');
        $this->assertSame(0, Product::count());

        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()]), '--rate' => '140'])->assertSuccessful();
        $product = Product::firstOrFail();
        $this->assertSame('0.1786', $this->price($product), '25 new SYP at 140 per USD (back: 2500.4 → 2500).');
        $this->assertSame('25', (string) OperationalMoney::fromBase($this->price($product))->dividedBy(100, 0));
        $log = json_decode(Storage::disk('local')->get(Storage::disk('local')->files('catalog/products-imports')[0]), true);
        $this->assertSame(['USD', '140'], [$log['base_currency'], $log['exchange_rate']]);
    }

    public function test_old_pound_prices_are_converted_once(): void
    {
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row(['price' => '2500'])], ['denomination' => 'old'])])->assertSuccessful();
        $this->assertSame('0.1923', $this->price(Product::where('name->en', 'Chicken shawarma')->firstOrFail()), '2500 old SYP = 25 new SYP.');

        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row(['name_en' => 'Kebab', 'name_ar' => 'كباب', 'price' => '2500.5'])], ['denomination' => 'old'])])->assertFailed();
    }

    public function test_one_invalid_row_refuses_the_whole_file(): void
    {
        $cases = [
            'no source' => [$this->row(['source' => ['collected_at' => '2026-12-01']])],
            'unknown store' => [$this->row(['store' => 'hama-not-a-store'])],
            'future date' => [$this->row(['source' => ['reference' => 'x', 'collected_at' => '2099-01-01']])],
            'zero price' => [$this->row(['price' => '0'])],
            'too many decimals' => [$this->row(['price' => '25.005'])],
            'new category without names' => [$this->row(['categories' => ['brand-new-category']])],
            'other store branch' => [$this->row(['branches' => [Branch::where('store_id', '!=', $this->store->id)->value('id')]])],
            'duplicate row' => [$this->row(), $this->row()],
        ];
        foreach ($cases as $case => $rows) {
            // The valid first row must not be written either.
            $file = $this->file(array_merge([$this->row(['name_en' => 'Valid row', 'name_ar' => 'صف صحيح'])], $rows));
            $this->artisan('waffrli:catalog-products', ['file' => $file])->assertFailed();
            $this->assertSame(0, Product::count(), $case);
        }

        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()], ['denomination' => null])])->assertFailed();
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()], ['currency' => 'USD'])])->assertFailed();
        $this->assertSame(0, Product::count());
        $this->assertSame([], Storage::disk('local')->files('catalog/products-imports'));
    }

    public function test_csv_with_file_level_currency_options(): void
    {
        $csv = "{$this->dir}/menu.csv";
        $header = trim((string) file_get_contents(base_path('docs/catalog/products-template.csv')));
        file_put_contents($csv, "\u{FEFF}{$header}\n"
            ."{$this->store->slug},شاورما دجاج,Chicken shawarma,25,,,shawarma,شاورما,Shawarma,,1,menu_photo,,\"Menu photo, counter\",2026-12-01\n"
            ."{$this->store->slug},فلافل,Falafel sandwich,7.50,,,shawarma,,,{$this->branch->id},0,owner,,Price list sent by the owner,2026-12-02\n");

        $this->artisan('waffrli:catalog-products', ['file' => $csv])->assertFailed()->expectsOutputToContain('must be the operational currency');
        $this->artisan('waffrli:catalog-products', ['file' => $csv, '--currency' => 'SYP'])->assertFailed()->expectsOutputToContain('"denomination" is required');
        $this->artisan('waffrli:catalog-products', ['file' => $csv, '--currency' => 'SYP', '--denomination' => 'new'])->assertSuccessful();

        $falafel = Product::where('name->en', 'Falafel sandwich')->firstOrFail();
        $this->assertSame('0.0577', $this->price($falafel));
        $this->assertFalse(BranchProduct::where('product_id', $falafel->id)->value('is_available'));
        $this->assertSame(['shawarma'], $falafel->categories()->pluck('slug')->all());
        $this->assertSame(2, Product::count());
    }

    public function test_a_collection_sheet_imports_only_the_filled_lines(): void
    {
        $sheet = base_path('docs/catalog/collection/hama-grills.csv');
        $rows = array_map('str_getcsv', file($sheet, FILE_IGNORE_NEW_LINES));
        $header = array_map(fn ($h) => preg_replace('/^\xEF\xBB\xBF/', '', $h), $rows[0]);
        $line = array_combine($header, $rows[1]);
        $this->assertSame($this->store->slug, $line['store'], 'The sheet lists the catalogue stores.');
        $filled = array_merge($line, ['name_ar' => 'شاورما دجاج', 'name_en' => 'Chicken shawarma', 'price' => '25',
            'source_type' => 'menu_photo', 'source_reference' => 'Menu photo IMG_2041', 'collected_at' => '2026-12-01']);

        $csv = "{$this->dir}/sheet.csv";
        $fh = fopen($csv, 'w');
        foreach ([$header, ...array_slice($rows, 1), array_values($filled)] as $row) {
            fputcsv($fh, $row);
        }
        fclose($fh);

        $this->artisan('waffrli:catalog-products', ['file' => $csv, '--currency' => 'SYP', '--denomination' => 'new'])->assertSuccessful();
        $this->assertSame(1, Product::count());
        $this->assertSame('0.1923', $this->price(Product::firstOrFail()));
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()]), '--dry-run' => true])
            ->assertSuccessful()->expectsOutputToContain('[dry-run] product created');
        $this->assertSame(0, Product::count());
        $this->assertSame(0, Category::count());
        $this->assertSame([], Storage::disk('local')->files('catalog/products-imports'));
    }

    public function test_reruns_keep_existing_data_and_prices_change_only_with_the_flag(): void
    {
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()])])->assertSuccessful();
        $product = Product::firstOrFail();

        // An admin edits the product: the import never rewrites it.
        $product->forceFill(['name' => ['ar' => 'شاورما دجاج', 'en' => 'Chicken shawarma (large)'], 'is_active' => false])->save();

        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row(['price' => '30'])])])->assertSuccessful()
            ->expectsOutputToContain('products_created=0, products_kept=1, branch_prices_created=0, branch_prices_updated=0, branch_prices_kept=1');
        $this->assertSame(1, Product::count(), 'Matched by its Arabic name after the English one was edited.');
        $this->assertSame('0.1923', $this->price($product));
        $this->assertSame('Chicken shawarma (large)', $product->fresh()->getTranslation('name', 'en'));
        $this->assertFalse($product->fresh()->is_active);

        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row(['price' => '30'])]), '--update-prices' => true])->assertSuccessful();
        $this->assertSame('0.2308', $this->price($product), '30 new SYP.');
        $logs = Storage::disk('local')->files('catalog/products-imports');
        $last = json_decode(Storage::disk('local')->get(end($logs)), true);
        $this->assertSame('0.1923', $last['changes'][0]['previous_stored_price']);

        // A deleted product is not brought back.
        $product->delete();
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()])])->assertSuccessful();
        $this->assertSame(0, Product::count());
        $this->assertSame(1, Product::withTrashed()->count());
    }

    public function test_product_photos_attach_after_the_product_exists(): void
    {
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()])])->assertSuccessful();
        $image = imagecreatetruecolor(800, 600);
        imagejpeg($image, "{$this->dir}/shawarma.jpg");
        file_put_contents("{$this->dir}/sources.json", json_encode(['images' => [[
            'file' => 'shawarma.jpg', 'kind' => 'product', 'depiction' => 'actual', 'store' => $this->store->slug, 'product' => 'chicken-shawarma',
            'source_url' => 'https://commons.wikimedia.org/wiki/File:Example.jpg', 'author' => 'Example', 'license' => 'CC BY-SA 4.0', 'collected_at' => '2026-12-05',
        ]]]));
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir])->assertSuccessful();
        $this->assertSame("hama/products/{$this->store->slug}/chicken-shawarma.webp", Product::firstOrFail()->image);
    }

    public function test_actual_and_illustrative_photos_are_kept_apart(): void
    {
        $this->artisan('waffrli:catalog-products', ['file' => $this->file([$this->row()])])->assertSuccessful();
        foreach (['a', 'b', 'c', 'd'] as $name) {
            imagejpeg(imagecreatetruecolor(400, 300), "{$this->dir}/{$name}.jpg");
        }
        $rights = ['source_url' => 'https://commons.wikimedia.org/wiki/File:Example.jpg', 'author' => 'Example', 'license' => 'CC BY-SA 4.0', 'collected_at' => '2026-12-05'];
        $write = fn (array $images) => file_put_contents("{$this->dir}/sources.json", json_encode(['images' => array_map(fn ($i) => $i + $rights, $images)]));

        // An illustrative photo can never become a store's or a product's own photo.
        $write([
            ['file' => 'a.jpg', 'kind' => 'store_cover', 'depiction' => 'illustrative', 'store' => $this->store->slug],
            ['file' => 'b.jpg', 'kind' => 'product', 'store' => $this->store->slug, 'product' => 'chicken-shawarma'],
            ['file' => 'c.jpg', 'kind' => 'store_category', 'depiction' => 'actual', 'category' => 'hama-grills'],
        ]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir])->assertFailed()->expectsOutputToContain('Imported 0, kept 0 already on the disk, refused 3');
        $this->assertNull($this->store->fresh()->logo);
        $this->assertNull(Product::firstOrFail()->image);

        // The illustrative library is stored apart and attached to nothing.
        $write([['file' => 'd.jpg', 'kind' => 'illustrative_product', 'depiction' => 'illustrative', 'key' => 'shawarma']]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir])->assertSuccessful();
        Storage::disk('public')->assertExists('hama/illustrative/products/shawarma.webp');
        $this->assertNull(Product::firstOrFail()->image);
        $entry = json_decode(Storage::disk('public')->get('hama/manifest.json'), true)['images'][0];
        $this->assertSame(['illustrative_product', 'illustrative', 'shawarma'], [$entry['kind'], $entry['depiction'], $entry['key']]);
    }

    public function test_media_download_is_limited_to_commons_and_checked_by_sha1(): void
    {
        $image = imagecreatetruecolor(2000, 1000);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        Http::fake([
            'upload.wikimedia.org/*' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']),
            '*' => Http::response('not allowed', 500),
        ]);
        $category = 'hama-sweets-bakeries';
        $base = ['kind' => 'store_category', 'depiction' => 'illustrative', 'category' => $category, 'author' => 'Example', 'license' => 'CC BY-SA 4.0',
            'license_url' => 'https://creativecommons.org/licenses/by-sa/4.0', 'collected_at' => '2026-12-05',
            'source_url' => 'https://commons.wikimedia.org/wiki/File:Example.jpg'];
        $write = fn (array $entry) => file_put_contents("{$this->dir}/sources.json", json_encode(['images' => [$base + $entry]]));

        $write(['file' => 'a.jpg', 'download_url' => 'https://example.org/a.jpg', 'sha1' => sha1($jpeg)]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertFailed()->expectsOutputToContain('upload.wikimedia.org');

        $write(['file' => 'a.jpg', 'download_url' => 'https://upload.wikimedia.org/wikipedia/commons/a/a0/Example.jpg', 'sha1' => str_repeat('0', 40)]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertFailed()->expectsOutputToContain('does not match');

        $write(['file' => 'a.jpg', 'download_url' => 'https://upload.wikimedia.org/wikipedia/commons/a/a0/Example.jpg', 'sha1' => sha1($jpeg)]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir])->assertFailed()->expectsOutputToContain('--download');
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertSuccessful();

        $path = "hama/illustrative/categories/{$category}.webp";
        Storage::disk('public')->assertExists($path);
        $this->assertSame([1600, 800], array_slice(getimagesizefromstring(Storage::disk('public')->get($path)), 0, 2));
        $this->assertSame($path, StoreCategory::where('slug', $category)->value('image'));
        $entry = json_decode(Storage::disk('public')->get('hama/manifest.json'), true)['images'][0];
        $this->assertSame(sha1($jpeg), $entry['original_sha1']);
        $this->assertSame('https://creativecommons.org/licenses/by-sa/4.0', $entry['license_url']);
        $this->assertSame([], glob(sys_get_temp_dir().'/waffrli-media-*') ?: [], 'Temporary downloads are deleted.');
    }

    public function test_media_download_of_a_standard_width_rendering_of_the_same_original(): void
    {
        $image = imagecreatetruecolor(1280, 640);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        Http::fake([
            'upload.wikimedia.org/wikipedia/commons/thumb/a/a0/Example.jpg/1280px-Example.jpg' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']),
            '*' => Http::response('not found', 404),
        ]);
        $base = ['kind' => 'store_category', 'depiction' => 'illustrative', 'category' => 'hama-sweets-bakeries', 'author' => 'Example',
            'license' => 'CC BY-SA 4.0', 'collected_at' => '2026-12-05', 'source_url' => 'https://commons.wikimedia.org/wiki/File:Example.jpg',
            'file' => 'a.jpg', 'download_url' => 'https://upload.wikimedia.org/wikipedia/commons/a/a0/Example.jpg', 'sha1' => str_repeat('a', 40)];
        $write = fn (array $entry) => file_put_contents("{$this->dir}/sources.json", json_encode(['images' => [$entry + $base]]));

        $write(['download_width' => 1000]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertFailed()->expectsOutputToContain('download_width must be one of');

        $write(['download_width' => 1280, 'download_url' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/a/a0/Example.jpg/1280px-Example.jpg']);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertFailed()->expectsOutputToContain('Commons original');

        $write(['download_width' => 1280, 'sha1' => 'not-a-sha1']);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertFailed()->expectsOutputToContain('sha1');

        $write(['download_width' => 1280]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertSuccessful();
        Http::assertSent(fn ($request) => $request->url() === 'https://upload.wikimedia.org/wikipedia/commons/thumb/a/a0/Example.jpg/1280px-Example.jpg');
        $entry = json_decode(Storage::disk('public')->get('hama/manifest.json'), true)['images'][0];
        $this->assertSame([str_repeat('a', 40), sha1($jpeg), 1280], [$entry['original_sha1'], $entry['downloaded_sha1'], $entry['download_width']]);
        Storage::disk('public')->assertExists('hama/illustrative/categories/hama-sweets-bakeries.webp');
    }

    public function test_the_committed_photo_set_is_illustrative_licensed_and_covers_every_category(): void
    {
        $image = imagecreatetruecolor(1280, 960);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        $folder = database_path('seeders/Real/data/hama/media');
        $entries = json_decode((string) file_get_contents("{$folder}/sources.json"), true)['images'];
        // Commons renderings get an image; fixed files (Commons originals, Flickr) get bytes that do not
        // match their SHA-1, so those are refused: this checks every entry up to the download.
        Http::fake(function ($request) use ($jpeg) {
            return str_starts_with($request->url(), 'https://upload.wikimedia.org/wikipedia/commons/thumb/')
                ? Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg'])
                : Http::response('not the photo', 200);
        });
        $this->assertSame([], glob("{$folder}/*.{jpg,jpeg,png,webp}", GLOB_BRACE), 'No image files are committed: only their sources.');

        $withWidth = array_filter($entries, fn ($e) => isset($e['download_width']));
        $this->artisan('waffrli:catalog-media', ['source' => $folder, '--download' => true])
            ->expectsOutputToContain('Imported '.count($withWidth).', kept 0 already on the disk, refused '.(count($entries) - count($withWidth)))
            ->doesntExpectOutputToContain('must be')
            ->doesntExpectOutputToContain('unknown');

        $manifest = json_decode(Storage::disk('public')->get('hama/manifest.json'), true)['images'];
        $this->assertCount(count($withWidth), $manifest);
        foreach ($manifest as $entry) {
            $this->assertSame('illustrative', $entry['depiction']);
            $this->assertStringStartsWith('hama/illustrative/', $entry['path']);
        }

        $paths = [];
        foreach ($entries as $e) {
            $this->assertSame('illustrative', $e['depiction']);
            $this->assertContains($e['kind'], ['store_category', 'illustrative_product']);
            $this->assertNotEmpty($e['author']);
            $this->assertNotEmpty($e['title']);
            $this->assertMatchesRegularExpression('#^https://creativecommons.org/(licenses|publicdomain)/#', $e['license_url']);
            $this->assertMatchesRegularExpression('#^CC (BY|BY-SA) \d\.\d$#', $e['license']);
            $host = parse_url($e['download_url'], PHP_URL_HOST);
            $this->assertContains($host, ['upload.wikimedia.org', 'live.staticflickr.com']);
            if ($host === 'live.staticflickr.com') {
                $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $e['sha1'] ?? '', 'A Flickr file is checked by its SHA-1.');
                $this->assertStringStartsWith('https://www.flickr.com/photos/', $e['source_url']);
            } else {
                $this->assertTrue(isset($e['download_width']) || preg_match('/^[0-9a-f]{40}$/', $e['sha1'] ?? '') === 1);
                $this->assertStringStartsWith('https://commons.wikimedia.org/wiki/File:', $e['source_url']);
            }
            $paths[] = $e['kind'].':'.($e['category'] ?? $e['key']);
        }
        $this->assertSame($paths, array_values(array_unique($paths)), 'Each target appears once.');
        $categories = collect($entries)->where('kind', 'store_category')->pluck('category')->sort()->values()->all();
        $this->assertSame(StoreCategory::where('slug', 'like', 'hama-%')->orderBy('slug')->pluck('slug')->all(), $categories, 'Every Hama category has a photo.');
        $this->assertSame(0, Store::whereNotNull('logo')->count(), 'No store gets an illustrative photo as its logo.');
    }

    public function test_media_reimport_keeps_existing_files_and_adds_no_copies(): void
    {
        $image = imagecreatetruecolor(1280, 640);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        Http::fake(['upload.wikimedia.org/*' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg'])]);
        $base = ['depiction' => 'illustrative', 'author' => 'Example', 'license' => 'CC BY-SA 4.0', 'collected_at' => '2026-12-05',
            'source_url' => 'https://commons.wikimedia.org/wiki/File:Example.jpg', 'download_width' => 1280,
            'download_url' => 'https://upload.wikimedia.org/wikipedia/commons/a/a0/Example.jpg'];
        $entries = [
            $base + ['file' => 'a.jpg', 'kind' => 'store_category', 'category' => 'hama-grills'],
            $base + ['file' => 'b.jpg', 'kind' => 'illustrative_product', 'key' => 'shawarma'],
        ];
        file_put_contents("{$this->dir}/sources.json", json_encode(['images' => $entries]));
        $category = 'hama/illustrative/categories/hama-grills.webp';
        $product = 'hama/illustrative/products/shawarma.webp';

        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])
            ->assertSuccessful()->expectsOutputToContain('Imported 2, kept 0 already on the disk, refused 0');
        Http::assertSentCount(2);

        // An edited file (e.g. replaced in FileBrowser) and a cleared database column.
        Storage::disk('public')->put($product, 'edited by hand');
        StoreCategory::where('slug', 'hama-grills')->update(['image' => null]);
        $files = Storage::disk('public')->allFiles('hama');

        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])
            ->assertSuccessful()->expectsOutputToContain('Imported 0, kept 2 already on the disk, refused 0');
        Http::assertSentCount(2); // nothing downloaded again
        $this->assertSame('edited by hand', Storage::disk('public')->get($product), 'An existing file is not overwritten without --replace.');
        $this->assertSame($category, StoreCategory::where('slug', 'hama-grills')->value('image'), 'An empty column is still filled from the kept file.');
        $this->assertSame($files, Storage::disk('public')->allFiles('hama'), 'A re-import adds no file.');
        $this->assertCount(2, json_decode(Storage::disk('public')->get('hama/manifest.json'), true)['images'], 'A re-import adds no manifest entry.');

        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true, '--replace' => true])
            ->assertSuccessful()->expectsOutputToContain('Imported 2, kept 0 already on the disk, refused 0');
        $this->assertNotSame('edited by hand', Storage::disk('public')->get($product));
        $this->assertSame($files, Storage::disk('public')->allFiles('hama'));
        $this->assertCount(2, json_decode(Storage::disk('public')->get('hama/manifest.json'), true)['images']);

        // Two entries for one path in the same file: the second is refused.
        file_put_contents("{$this->dir}/sources.json", json_encode(['images' => [$entries[1], ['file' => 'c.jpg'] + $entries[1]]]));
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])
            ->assertFailed()->expectsOutputToContain('same path as #1');
    }

    public function test_photo_credits_are_public_and_list_only_files_on_the_disk(): void
    {
        $image = imagecreatetruecolor(1280, 640);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        Http::fake(['upload.wikimedia.org/*' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg'])]);
        $base = ['depiction' => 'illustrative', 'author' => 'Jane Example', 'license' => 'CC BY-SA 4.0',
            'license_url' => 'https://creativecommons.org/licenses/by-sa/4.0/', 'collected_at' => '2026-12-05', 'download_width' => 1280,
            'download_url' => 'https://upload.wikimedia.org/wikipedia/commons/a/a0/Example.jpg'];
        file_put_contents("{$this->dir}/sources.json", json_encode(['images' => [
            $base + ['file' => 'a.jpg', 'kind' => 'store_category', 'category' => 'hama-grills', 'title' => 'Grill.jpg',
                'source_url' => 'https://commons.wikimedia.org/wiki/File:Grill.jpg'],
            $base + ['file' => 'b.jpg', 'kind' => 'illustrative_product', 'key' => 'shawarma', 'title' => 'Shawarma.jpg',
                'source_url' => 'https://commons.wikimedia.org/wiki/File:Shawarma.jpg'],
        ]]));
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertSuccessful();
        Storage::disk('public')->delete('hama/illustrative/products/shawarma.webp');

        $this->app['auth']->forgetGuards();
        $credits = $this->getJson('/api/v1/customer/content/media-credits')->assertOk()->json('data.credits');

        $this->assertCount(1, $credits, 'A photo whose file is gone is not listed.');
        $this->assertSame([
            'image_url' => Storage::disk('public')->url('hama/illustrative/categories/hama-grills.webp'),
            'kind' => 'store_category', 'depiction' => 'illustrative', 'subject' => 'hama-grills', 'title' => 'Grill.jpg',
            'author' => 'Jane Example', 'license' => 'CC BY-SA 4.0', 'license_url' => 'https://creativecommons.org/licenses/by-sa/4.0/',
            'source_url' => 'https://commons.wikimedia.org/wiki/File:Grill.jpg', 'permission' => null,
        ], $credits[0]);
    }

    public function test_media_download_from_flickr_is_a_photo_file_checked_by_sha1(): void
    {
        $image = imagecreatetruecolor(1024, 768);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        Http::fake(['live.staticflickr.com/*' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg'])]);
        $base = ['file' => 'a.jpg', 'kind' => 'illustrative_product', 'depiction' => 'illustrative', 'key' => 'shawarma', 'author' => 'Example',
            'license' => 'CC BY-SA 2.0', 'collected_at' => '2026-12-05', 'source_url' => 'https://www.flickr.com/photos/example/2223426004'];
        $write = fn (array $entry) => file_put_contents("{$this->dir}/sources.json", json_encode(['images' => [$entry + $base]]));
        $photo = 'https://live.staticflickr.com/2307/2223426004_4ab5353495_b.jpg';

        $write(['download_url' => 'https://live.staticflickr.com/anything/else.jpg', 'sha1' => sha1($jpeg)]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertFailed()->expectsOutputToContain('must be a photo file');

        $write(['download_url' => $photo, 'sha1' => sha1($jpeg), 'download_width' => 1280]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertFailed()->expectsOutputToContain('Wikimedia Commons only');

        $write(['download_url' => $photo]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertFailed()->expectsOutputToContain('sha1');

        $write(['download_url' => $photo, 'sha1' => str_repeat('0', 40)]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertFailed()->expectsOutputToContain('does not match');

        $write(['download_url' => $photo, 'sha1' => sha1($jpeg)]);
        $this->artisan('waffrli:catalog-media', ['source' => $this->dir, '--download' => true])->assertSuccessful();
        Storage::disk('public')->assertExists('hama/illustrative/products/shawarma.webp');
    }
}
