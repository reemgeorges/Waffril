<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\Store;
use App\Services\Media\ImageOptimizer;
use Illuminate\Support\Facades\Storage;

/**
 * 2026-12-24 (phase 5) — ~400 px WebP list-card thumbnails, generated after
 * the image is saved (never on API requests), cleaned up with the image,
 * reused for images already small enough, and back-filled by an idempotent,
 * resumable maintenance command.
 */
class ImageThumbnailTest extends AdminPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        if (! ImageOptimizer::supported()) {
            $this->markTestSkipped('GD without WebP.');
        }
    }

    /** A photo-like JPEG (gradient + noise) so sizes are representative. */
    protected function photo(int $w, int $h): string
    {
        $img = imagecreatetruecolor($w, $h);
        mt_srand(42);
        for ($y = 0; $y < $h; $y += 4) {
            for ($x = 0; $x < $w; $x += 4) {
                $c = imagecolorallocate($img, ($x * 255 / $w + mt_rand(0, 40)) % 256, ($y * 255 / $h + mt_rand(0, 40)) % 256, mt_rand(60, 200));
                imagefilledrectangle($img, $x, $y, $x + 3, $y + 3, $c);
            }
        }
        ob_start();
        imagejpeg($img, null, 90);

        return (string) ob_get_clean();
    }

    protected function webp(int $w, int $h, bool $transparent = false): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, $transparent ? imagecolorallocatealpha($img, 255, 0, 0, 127) : imagecolorallocate($img, 20, 120, 60));
        if ($transparent) {
            imagefilledrectangle($img, 0, 0, (int) ($w / 2), $h, imagecolorallocatealpha($img, 0, 128, 0, 0));
        }
        ob_start();
        imagewebp($img, null, 82);

        return (string) ob_get_clean();
    }

    protected function product(?string $image): Product
    {
        $store = Store::query()->create(['name' => ['en' => 'S', 'ar' => 'م'], 'slug' => 'thumb-'.uniqid()]);

        return Product::query()->create(['store_id' => $store->id, 'name' => ['en' => 'P', 'ar' => 'م'], 'image' => $image, 'is_active' => true]);
    }

    protected function dimensions(string $path): array
    {
        $info = getimagesizefromstring(Storage::disk('public')->get($path));

        return [$info[0], $info[1], $info['mime']];
    }

    public function test_a_large_image_gets_a_400px_webp_thumbnail_and_the_original_is_kept(): void
    {
        Storage::disk('public')->put('products/big.webp', app(ImageOptimizer::class)->convert($this->photo(1600, 1200), 'product')['bytes']);
        $product = $this->product('products/big.webp')->fresh();

        $this->assertSame('products/thumbs/big-400.webp', $product->image_thumb);
        $this->assertSame([400, 300, 'image/webp'], $this->dimensions($product->image_thumb));
        $this->assertSame([1600, 1200, 'image/webp'], $this->dimensions('products/big.webp'), 'The full image is unchanged.');
        $this->assertLessThan(strlen(Storage::disk('public')->get('products/big.webp')) / 4, strlen(Storage::disk('public')->get($product->image_thumb)));
    }

    public function test_small_images_and_svgs_are_reused_and_transparency_is_kept(): void
    {
        Storage::disk('public')->put('products/small.webp', $this->webp(300, 200));
        $this->assertSame('products/small.webp', $this->product('products/small.webp')->fresh()->image_thumb, 'Never upscaled or re-encoded.');

        Storage::disk('public')->put('stores/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');
        $store = Store::query()->create(['name' => ['en' => 'S', 'ar' => 'م'], 'slug' => 'svg-store', 'logo' => 'stores/logo.svg']);
        $this->assertSame('stores/logo.svg', $store->fresh()->logo_thumb);

        Storage::disk('public')->put('products/alpha.webp', $this->webp(1200, 600, true));
        $thumb = $this->product('products/alpha.webp')->fresh()->image_thumb;
        $image = imagecreatefromstring(Storage::disk('public')->get($thumb));
        $this->assertSame(0, imagecolorsforindex($image, imagecolorat($image, 20, 100))['alpha']);
        $this->assertGreaterThan(120, imagecolorsforindex($image, imagecolorat($image, 380, 100))['alpha']);
    }

    public function test_replacing_and_removing_an_image_clean_up_the_thumbnail(): void
    {
        $disk = Storage::disk('public');
        $disk->put('products/a.webp', $this->webp(1000, 1000));
        $product = $this->product('products/a.webp')->fresh();
        $this->assertTrue($disk->exists('products/thumbs/a-400.webp'));

        $disk->put('products/b.webp', $this->webp(1000, 500));
        $product->update(['image' => 'products/b.webp']);
        $product->refresh();
        $this->assertSame('products/thumbs/b-400.webp', $product->image_thumb);
        $this->assertFalse($disk->exists('products/thumbs/a-400.webp'), 'The old thumbnail is removed.');
        // The original image keeps its existing lifecycle (order items may still show it).
        $this->assertTrue($disk->exists('products/a.webp'));

        $product->update(['image' => null]);
        $this->assertNull($product->fresh()->image_thumb);
        $this->assertFalse($disk->exists('products/thumbs/b-400.webp'));
    }

    public function test_a_failed_thumbnail_leaves_null_and_never_blocks_the_save(): void
    {
        Storage::disk('public')->put('products/broken.jpg', "\xFF\xD8\xFF\xE0broken");
        $product = $this->product('products/broken.jpg')->fresh();
        $this->assertSame('products/broken.jpg', $product->image);
        $this->assertNull($product->image_thumb);
        $this->assertNull($this->product('products/missing.webp')->fresh()->image_thumb);
    }

    public function test_the_maintenance_command_is_a_resumable_dry_run_by_default(): void
    {
        $disk = Storage::disk('public');
        $ids = [];
        foreach (range(1, 5) as $i) {
            $disk->put("products/legacy-{$i}.webp", $this->webp(900, 900));
            $p = $this->product(null);
            Product::query()->whereKey($p->id)->update(['image' => "products/legacy-{$i}.webp"]);   // as uploaded before thumbnails existed
            $ids[] = $p->id;
        }

        $this->artisan('waffrli:images-thumbnails')->expectsOutputToContain('Dry run: 5 image(s)')->assertSuccessful();
        $this->assertSame(0, Product::query()->whereIn('id', $ids)->whereNotNull('image_thumb')->count());

        $this->artisan('waffrli:images-thumbnails', ['--apply' => true, '--limit' => 2, '--chunk' => 1])->assertSuccessful();
        $this->assertSame(2, Product::query()->whereIn('id', $ids)->whereNotNull('image_thumb')->count(), 'Interrupted after 2.');
        $this->artisan('waffrli:images-thumbnails', ['--apply' => true])->assertSuccessful();
        $this->assertSame(5, Product::query()->whereIn('id', $ids)->whereNotNull('image_thumb')->count(), 'Resumed with the missing ones only.');
        $this->artisan('waffrli:images-thumbnails')->expectsOutputToContain('Dry run: 0 image(s)')->assertSuccessful();
        $this->assertSame([400, 400, 'image/webp'], $this->dimensions(Product::query()->findOrFail($ids[0])->image_thumb));
    }

    public function test_representative_sizes(): void
    {
        if (! getenv('WAFFRLI_BENCHMARK')) {
            $this->markTestSkipped('Benchmark only.');
        }
        $original = $this->photo(1600, 1600);
        $full = app(ImageOptimizer::class)->convert($original, 'product')['bytes'];
        Storage::disk('public')->put('products/m.webp', $full);
        $thumb = $this->product('products/m.webp')->fresh()->image_thumb;
        file_put_contents(getenv('WAFFRLI_BENCHMARK_OUT') ?: storage_path('logs/thumb-sizes.json'), json_encode([
            'jpeg_upload_1600' => strlen($original), 'webp_full_1600' => strlen($full), 'webp_thumb_400' => strlen(Storage::disk('public')->get($thumb)),
        ]));
        $this->assertTrue(true);
    }
}
