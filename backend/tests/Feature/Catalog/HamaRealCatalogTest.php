<?php

namespace Tests\Feature\Catalog;

use App\Models\Branch;
use App\Models\City;
use App\Models\DeliveryArea;
use App\Models\Order;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\User;
use App\Models\UserAddress;
use Database\Seeders\HamaRealCatalogSeeder;
use Database\Seeders\WaffrliDemoSeeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Customer\CustomerTestCase;

/**
 * WAFFRLI (2026-12-05) — the real Hama catalogue: data integrity, geography,
 * idempotent seeding that never deletes or rewrites, the customer API, and
 * the rights-checked media import.
 */
class HamaRealCatalogTest extends CustomerTestCase
{
    protected bool $seedDemo = false;

    /** @var array<string, mixed> */
    protected array $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->catalog = HamaRealCatalogSeeder::catalog();
    }

    protected static function inside(float $lng, float $lat, array $ring): bool
    {
        $in = false;
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            [$x1, $y1] = $ring[$i];
            [$x2, $y2] = $ring[$i + 1];
            if (($y1 > $lat) !== ($y2 > $lat) && $lng < ($x2 - $x1) * ($lat - $y1) / ($y2 - $y1) + $x1) {
                $in = ! $in;
            }
        }

        return $in;
    }

    public function test_catalog_data_is_consistent_and_invents_nothing(): void
    {
        $stores = $this->catalog['stores'];
        $boundary = $this->catalog['geography']['boundary'];
        $categories = array_column($this->catalog['store_categories'], 'slug');

        $this->assertGreaterThan(300, count($stores));
        $this->assertStringContainsString('OpenStreetMap', $this->catalog['source']['licence']);
        $this->assertSame(count($stores), count(array_unique(array_column($stores, 'slug'))), 'Slugs are unique.');
        $this->assertSame(count($stores), count(array_unique(array_column($stores, 'osm'))), 'One store per OSM object.');

        $seen = [];
        foreach ($stores as $s) {
            $this->assertMatchesRegularExpression('/^hama-[a-z0-9-]+-[nwr]\d+$/', $s['slug']);
            $this->assertMatchesRegularExpression('#^(node|way|relation)/\d+$#', $s['osm']);
            $this->assertMatchesRegularExpression('/[\x{0600}-\x{06FF}A-Za-z]{2}/u', $s['name_ar']);
            $this->assertNotSame('', trim($s['name_en']));
            $this->assertContains($s['name_en_source'], ['osm', 'transliteration']);
            $this->assertTrue(self::inside($s['lng'], $s['lat'], $boundary), "{$s['slug']} lies inside the Hama boundary.");
            $this->assertEmpty(array_diff($s['categories'], $categories));
            $this->assertSame([], $s['products'], 'No product is invented.');
            $this->assertSame([], $s['images'], 'No image is invented.');
            if ($s['phone'] !== null) {
                $this->assertMatchesRegularExpression('/^\+963\d{8,9}$/', $s['phone']);
            }
            // Same name at the same place twice = duplicate.
            $key = $s['name_ar'].'@'.round($s['lat'], 4).','.round($s['lng'], 4);
            $this->assertArrayNotHasKey($key, $seen, "Duplicate store {$key}");
            $seen[$key] = true;
        }

        // Opening hours only where OSM has them, and never different from OSM.
        foreach (array_filter($stores, fn ($s) => $s['opening_hours'] !== null) as $s) {
            $this->assertNotNull($s['opening_hours_osm']);
        }
    }

    public function test_areas_tile_the_city_without_gaps_or_overlaps(): void
    {
        $geo = $this->catalog['geography'];
        $rings = HamaRealCatalogSeeder::areaRings($geo);
        $this->assertCount(count($geo['centres']), $rings);
        foreach ($geo['centres'] as $centre) {
            $this->assertEqualsWithDelta(35.13, $centre['lat'], 0.1);
            $this->assertEqualsWithDelta(36.75, $centre['lng'], 0.1);
            $this->assertMatchesRegularExpression('#^(node|way|relation)/\d+$#', $centre['osm']);
        }

        // Sample the city on a grid: every point in the boundary is in exactly one area.
        $boundary = $geo['boundary'];
        $lngs = array_column($boundary, 0);
        $lats = array_column($boundary, 1);
        $checked = 0;
        for ($lat = min($lats); $lat <= max($lats); $lat += 0.004) {
            for ($lng = min($lngs); $lng <= max($lngs); $lng += 0.004) {
                if (! self::inside($lng, $lat, $boundary)) {
                    continue;
                }
                $hits = count(array_filter($rings, fn ($ring) => self::inside($lng, $lat, $ring)));
                $this->assertSame(1, $hits, "Point {$lat},{$lng} is in {$hits} areas.");
                $checked++;
            }
        }
        $this->assertGreaterThan(200, $checked);
    }

    public function test_seeding_twice_adds_nothing_and_keeps_existing_data(): void
    {
        // Existing data: a Hama area an admin drew, a store an admin edited, an unrelated store.
        $first = $this->catalog['stores'][0];
        $city = City::create(['name' => ['ar' => 'حماة', 'en' => 'Hama'], 'center_lat' => 35.13, 'center_lng' => 36.75, 'radius_km' => 8, 'is_active' => true]);
        $centre = array_values($this->catalog['geography']['centres'])[0];
        $adminArea = DeliveryArea::create(['city_id' => $city->id, 'name' => ['ar' => $centre['ar'], 'en' => $centre['en']],
            'boundary' => ['type' => 'Polygon', 'coordinates' => [[[36.74, 35.13], [36.75, 35.13], [36.75, 35.14], [36.74, 35.13]]]], 'is_active' => true, 'sort_order' => 1]);
        $edited = Store::create(['name' => ['ar' => 'اسم عدّله الأدمن', 'en' => 'Admin name'], 'slug' => $first['slug'], 'is_active' => false]);
        $other = Store::create(['name' => ['ar' => 'متجر آخر', 'en' => 'Other store'], 'slug' => 'other-store', 'is_active' => true]);
        $users = User::count();

        $this->seed(HamaRealCatalogSeeder::class);
        $counts = [Store::count(), Branch::count(), DeliveryArea::count(), StoreCategory::count(), City::count()];
        $this->seed(HamaRealCatalogSeeder::class);
        $this->assertSame($counts, [Store::count(), Branch::count(), DeliveryArea::count(), StoreCategory::count(), City::count()], 'The second run adds nothing.');

        $this->assertSame(count($this->catalog['stores']) + 1, Store::count());
        $this->assertSame(1, City::count(), 'The existing city is reused.');
        $this->assertSame('Admin name', $edited->fresh()->getTranslation('name', 'en'), 'Admin edits are kept.');
        $this->assertFalse($edited->fresh()->is_active);
        $this->assertSame(0, Branch::where('store_id', $edited->id)->count(), 'An existing store is not given a branch.');
        $this->assertNotNull($other->fresh());
        $this->assertSame([[36.74, 35.13], [36.75, 35.13], [36.75, 35.14], [36.74, 35.13]], $adminArea->fresh()->boundary['coordinates'][0], 'An existing area is not redrawn.');
        $this->assertSame(1, DeliveryArea::where('name->en', $centre['en'])->count());
        $this->assertSame(count($this->catalog['geography']['centres']) + 1, DeliveryArea::where('city_id', $city->id)->count());

        $this->assertSame(0, Product::count(), 'No product is invented.');
        $this->assertSame(0, Order::count(), 'No order is created.');
        $this->assertSame($users, User::count(), 'No account is created.');
        $this->assertSame(0, Branch::where('is_accepting_orders', true)->count(), 'Without a menu no branch accepts orders.');

        $store = Store::where('slug', $this->catalog['stores'][1]['slug'])->with('categories', 'branches')->firstOrFail();
        $this->assertSame($this->catalog['stores'][1]['name_ar'], $store->getTranslation('name', 'ar'));
        $this->assertEqualsWithDelta($this->catalog['stores'][1]['lat'], (float) $store->branches->first()->lat, 0.0000001);
        $this->assertSame($this->catalog['stores'][1]['categories'], $store->categories->pluck('slug')->sortBy(fn ($s) => array_search($s, $this->catalog['stores'][1]['categories']))->values()->all());
    }

    public function test_running_after_the_demo_seeder_duplicates_no_area(): void
    {
        // The local QA seeder no longer adds Hama data (2026-12-12); the real
        // catalogue must still sit next to it and re-run without duplicating areas.
        $this->seed(WaffrliDemoSeeder::class);
        $demoStores = Store::where('slug', 'like', 'demo-%')->count();
        $this->seed(HamaRealCatalogSeeder::class);
        $areas = DeliveryArea::count();
        $this->seed(HamaRealCatalogSeeder::class);
        $this->assertSame($areas, DeliveryArea::count(), 'Same OSM areas: reused, not duplicated.');
        $this->assertSame($demoStores, Store::where('slug', 'like', 'demo-%')->count(), 'Demo stores untouched.');
        $this->assertSame(1, City::where('name->en', 'Hama')->count());
        $this->assertSame(count($this->catalog['stores']), Store::where('slug', 'like', 'hama-%')->count());
    }

    public function test_opening_hours_come_only_from_osm(): void
    {
        $this->seed(HamaRealCatalogSeeder::class);
        $withHours = array_filter($this->catalog['stores'], fn ($s) => $s['opening_hours'] !== null);
        $this->assertNotEmpty($withHours);
        foreach ($withHours as $s) {
            $branch = Store::where('slug', $s['slug'])->firstOrFail()->branches()->firstOrFail();
            $this->assertSame(array_sum(array_map(fn ($h) => count($h[0]), $s['opening_hours'])), $branch->openingHours()->count());
        }
        $without = collect($this->catalog['stores'])->first(fn ($s) => $s['opening_hours'] === null);
        $this->assertSame(0, Store::where('slug', $without['slug'])->firstOrFail()->branches()->firstOrFail()->openingHours()->count());
    }

    public function test_customer_api_lists_the_hama_stores(): void
    {
        $this->seed(HamaRealCatalogSeeder::class);
        $city = City::where('name->en', 'Hama')->firstOrFail();
        $user = User::factory()->create(['is_active' => true, 'phone' => '+963944123456']);
        UserAddress::create(['user_id' => $user->id, 'city_id' => $city->id, 'address_line' => 'Hama', 'lat' => 35.135, 'lng' => 36.75, 'is_default' => true]);
        $token = $this->loginCustomer($user);

        $names = collect($this->api($token)->getJson('/api/v1/customer/store-categories')->assertOk()->json('data'))->toJson(JSON_UNESCAPED_UNICODE);
        foreach ($this->catalog['store_categories'] as $category) {
            $this->assertStringContainsString($category['en'] === 'Cafés & juices' ? 'Caf' : $category['en'], $names);
        }

        $page = $this->api($token)->getJson('/api/v1/customer/branches?per_page=50')->assertOk();
        $this->assertSame(count($this->catalog['stores']), $page->json('data.pagination.total'));
        $grills = StoreCategory::where('slug', 'hama-grills')->value('id');
        $filtered = $this->api($token)->getJson("/api/v1/customer/branches?store_category_id={$grills}&per_page=50")->assertOk();
        $this->assertSame(count(array_filter($this->catalog['stores'], fn ($s) => in_array('hama-grills', $s['categories'], true))), $filtered->json('data.pagination.total'));

        $entry = collect($this->catalog['stores'])->first(fn ($s) => $s['phone'] !== null && $s['opening_hours'] !== null)
            ?? collect($this->catalog['stores'])->first(fn ($s) => $s['phone'] !== null);
        $branch = Store::where('slug', $entry['slug'])->firstOrFail()->branches()->firstOrFail();
        $this->api($token)->getJson("/api/v1/customer/branches/{$branch->id}")->assertOk()
            ->assertJsonPath('data.branch.store.name', $entry['name_en'])
            ->assertJsonPath('data.branch.address', $entry['address_en'])
            ->assertJsonPath('data.branch.phone', $entry['phone'])
            ->assertJsonPath('data.branch.lat', $entry['lat'])
            ->assertJsonPath('data.branch.is_accepting_orders', false)
            ->assertJsonPath('data.branch.store.logo_url', null);
        $this->api($token)->withHeader('Accept-Language', 'ar')->getJson("/api/v1/customer/branches/{$branch->id}")->assertOk()
            ->assertJsonPath('data.branch.store.name', $entry['name_ar']);
        $this->api($token)->getJson("/api/v1/customer/branches/{$branch->id}/products")->assertOk();
        $this->assertSame(0, Product::where('store_id', $branch->store_id)->count());
    }

    public function test_media_import_requires_rights_and_serves_webp_through_storage(): void
    {
        // Fake the disk with its real configuration (Storage::fake drops "visibility", which
        // decides the file and folder modes checked below).
        Storage::fake('public', Arr::except(config('filesystems.disks.public'), ['root']));
        $this->seed(HamaRealCatalogSeeder::class);
        $entry = $this->catalog['stores'][0];
        $category = $this->catalog['store_categories'][0]['slug'];

        $dir = sys_get_temp_dir().'/hama-media-'.uniqid();
        mkdir($dir);
        $jpeg = imagecreatetruecolor(2400, 1200);
        imagefill($jpeg, 0, 0, imagecolorallocate($jpeg, 200, 120, 40));
        imagejpeg($jpeg, "{$dir}/front.jpg", 90);
        imagejpeg($jpeg, "{$dir}/category.jpg", 90);
        imagejpeg($jpeg, "{$dir}/unknown.jpg", 90);
        imagedestroy($jpeg);
        file_put_contents("{$dir}/sources.json", json_encode(['images' => [
            ['file' => 'front.jpg', 'kind' => 'store_cover', 'depiction' => 'actual', 'store' => $entry['slug'], 'source_url' => 'https://example.org/front',
                'author' => 'Owner', 'permission' => 'Written permission from the owner (test)', 'collected_at' => '2026-12-05'],
            ['file' => 'category.jpg', 'kind' => 'store_category', 'depiction' => 'illustrative', 'category' => $category, 'source_url' => 'https://example.org/cat',
                'author' => 'Photographer', 'license' => 'CC BY 4.0', 'collected_at' => '2026-12-05'],
            ['file' => 'unknown.jpg', 'kind' => 'store_cover', 'depiction' => 'actual', 'store' => $this->catalog['stores'][1]['slug'], 'source_url' => 'https://example.org/x', 'collected_at' => '2026-12-05'],
        ]]));

        // Dry run writes nothing.
        $this->artisan('waffrli:catalog-media', ['source' => $dir, '--dry-run' => true])->assertFailed();
        Storage::disk('public')->assertMissing('hama/manifest.json');

        $this->artisan('waffrli:catalog-media', ['source' => $dir])
            ->expectsOutputToContain('Refused #3 unknown.jpg: no licence and no recorded permission')->assertFailed();

        $cover = "hama/stores/{$entry['slug']}/cover.webp";
        Storage::disk('public')->assertExists($cover);
        Storage::disk('public')->assertExists("hama/illustrative/categories/{$category}.webp");
        Storage::disk('public')->assertMissing("hama/stores/{$this->catalog['stores'][1]['slug']}/cover.webp");
        $size = getimagesizefromstring(Storage::disk('public')->get($cover));
        $this->assertSame(IMAGETYPE_WEBP, $size[2]);
        $this->assertSame([1600, 800], [$size[0], $size[1]], 'Longest side 1600 px, aspect ratio kept.');
        // backend-web (nginx, another uid) serves these read-only from the shared volume:
        // files must be world-readable and folders world-traversable.
        if (PHP_OS_FAMILY !== 'Windows') {
            $mode = fn (string $path) => fileperms(Storage::disk('public')->path($path)) & 0777;
            $this->assertSame(0644, $mode($cover));
            foreach (['hama', 'hama/stores', "hama/stores/{$entry['slug']}"] as $folder) {
                $this->assertSame(0755, $mode($folder), $folder);
            }
        }

        $manifest = json_decode(Storage::disk('public')->get('hama/manifest.json'), true);
        $this->assertCount(2, $manifest['images']);
        $record = collect($manifest['images'])->firstWhere('path', $cover);
        foreach (['source_url', 'author', 'permission', 'collected_at', 'imported_at', 'sha256'] as $field) {
            $this->assertNotEmpty($record[$field], $field);
        }

        $store = Store::where('slug', $entry['slug'])->firstOrFail();
        $this->assertSame($cover, $store->logo);
        $this->assertSame("hama/illustrative/categories/{$category}.webp", StoreCategory::where('slug', $category)->value('image'));

        // The API returns a public /storage URL for it.
        $city = City::where('name->en', 'Hama')->firstOrFail();
        $user = User::factory()->create(['is_active' => true, 'phone' => '+963944123457']);
        UserAddress::create(['user_id' => $user->id, 'city_id' => $city->id, 'address_line' => 'Hama', 'lat' => 35.135, 'lng' => 36.75, 'is_default' => true]);
        $token = $this->loginCustomer($user);
        $branch = $store->branches()->firstOrFail();
        $logoUrl = $this->api($token)->getJson("/api/v1/customer/branches/{$branch->id}")->assertOk()->json('data.branch.store.logo_url');
        $this->assertSame(Storage::disk('public')->url($cover), $logoUrl);
        $this->assertStringEndsWith("/storage/{$cover}", $logoUrl);

        // A re-run of the seeder keeps the imported logo; it is not replaced without --replace.
        $this->seed(HamaRealCatalogSeeder::class);
        $this->assertSame($cover, $store->fresh()->logo);

        array_map('unlink', glob("{$dir}/*"));
        rmdir($dir);
    }
}
