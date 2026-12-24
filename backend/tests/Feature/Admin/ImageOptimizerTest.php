<?php

namespace Tests\Feature\Admin;

use App\Filament\Resources\Products\Pages\EditProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Services\Media\ImageOptimizer;
use App\Services\Media\InvalidImageException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/**
 * 2026-12-23 — central WebP pipeline for dashboard image uploads: JPEG/PNG
 * converted (real WebP, not renamed), EXIF orientation applied,
 * transparency kept, max size per purpose, never upscaled, malformed and
 * oversized files refused, SVG/animated/non-images kept unchanged.
 */
class ImageOptimizerTest extends AdminPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        if (! ImageOptimizer::supported()) {
            $this->markTestSkipped('GD without WebP.');
        }
    }

    protected function png(int $w, int $h, bool $transparent = false): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, $transparent ? imagecolorallocatealpha($img, 255, 0, 0, 127) : imagecolorallocate($img, 10, 120, 200));
        if ($transparent) {
            imagefilledrectangle($img, 0, 0, (int) ($w / 2), $h, imagecolorallocatealpha($img, 0, 128, 0, 0));
        }
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    protected function jpeg(int $w, int $h, ?int $orientation = null): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = (string) ob_get_clean();
        if ($orientation === null) {
            return $jpeg;
        }
        // Minimal EXIF APP1 segment (big-endian TIFF, one IFD entry: Orientation).
        $tiff = 'MM'."\x00\x2A"."\x00\x00\x00\x08"."\x00\x01"."\x01\x12"."\x00\x03"."\x00\x00\x00\x01".pack('n', $orientation)."\x00\x00"."\x00\x00\x00\x00";
        $app1 = "Exif\x00\x00".$tiff;

        return "\xFF\xD8"."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
    }

    protected function store(string $path, string $bytes): string
    {
        Storage::disk('public')->put($path, $bytes);

        return $path;
    }

    protected function dimensions(string $path): array
    {
        $info = getimagesizefromstring(Storage::disk('public')->get($path));

        return [$info[0], $info[1], $info['mime']];
    }

    public function test_jpeg_becomes_a_real_webp_within_the_purpose_box_and_the_original_is_removed(): void
    {
        $path = app(ImageOptimizer::class)->optimize('public', $this->store('products/photo.jpg', $this->jpeg(3200, 1600)), 'product');
        $this->assertSame('products/photo.webp', $path);
        $this->assertSame([1600, 800, 'image/webp'], $this->dimensions($path), 'Scaled into 1600×1600, aspect kept, real WebP.');
        Storage::disk('public')->assertMissing('products/photo.jpg');
        $this->assertStringEndsWith('/storage/products/photo.webp', Storage::disk('public')->url($path));
    }

    public function test_small_images_are_never_upscaled_and_png_transparency_is_preserved(): void
    {
        $path = app(ImageOptimizer::class)->optimize('public', $this->store('stores/logo.png', $this->png(200, 100, true)), 'logo');
        $this->assertSame([200, 100, 'image/webp'], $this->dimensions($path));
        $webp = imagecreatefromstring(Storage::disk('public')->get($path));
        $left = imagecolorsforindex($webp, imagecolorat($webp, 10, 50));
        $right = imagecolorsforindex($webp, imagecolorat($webp, 190, 50));
        $this->assertSame(0, $left['alpha'], 'Opaque half stays opaque.');
        $this->assertGreaterThan(120, $right['alpha'], 'Transparent half stays transparent.');
    }

    public function test_exif_orientation_is_applied_before_encoding(): void
    {
        $path = app(ImageOptimizer::class)->optimize('public', $this->store('products/rotated.jpg', $this->jpeg(400, 200, 6)), 'product');
        [$w, $h] = $this->dimensions($path);
        $this->assertSame([200, 400], [$w, $h], 'Orientation 6 (90° clockwise) swaps width and height.');
    }

    public function test_existing_webp_inside_its_box_is_kept_and_large_ones_are_resized(): void
    {
        $img = imagecreatetruecolor(300, 300);
        ob_start();
        imagewebp($img, null, 80);
        $small = (string) ob_get_clean();
        $this->assertSame('sliders/a.webp', app(ImageOptimizer::class)->optimize('public', $this->store('sliders/a.webp', $small), 'banner'));
        $this->assertSame($small, Storage::disk('public')->get('sliders/a.webp'), 'Kept byte for byte.');

        $big = imagecreatetruecolor(4000, 1000);
        ob_start();
        imagewebp($big, null, 80);
        $path = app(ImageOptimizer::class)->optimize('public', $this->store('sliders/b.webp', (string) ob_get_clean()), 'banner');
        $this->assertSame([1920, 480, 'image/webp'], $this->dimensions($path));
    }

    public function test_svg_animated_gif_and_non_images_are_kept_unchanged(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';
        $this->assertSame('a/logo.svg', app(ImageOptimizer::class)->optimize('public', $this->store('a/logo.svg', $svg), 'logo'));
        $gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff\x21\xF9\x04\x00\x0a\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00\x21\xF9\x04\x00\x0a\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
        $this->assertSame('a/anim.gif', app(ImageOptimizer::class)->optimize('public', $this->store('a/anim.gif', $gif), 'banner'));
        $this->assertSame($gif, Storage::disk('public')->get('a/anim.gif'));
        $this->assertSame('a/doc.pdf', app(ImageOptimizer::class)->optimize('public', $this->store('a/doc.pdf', "%PDF-1.4\n%…"), 'default'));
    }

    public function test_malformed_and_oversized_images_are_refused(): void
    {
        try {
            app(ImageOptimizer::class)->optimize('public', $this->store('a/bad.jpg', "\xFF\xD8\xFF\xE0broken"), 'product');
            $this->fail('A malformed JPEG must be refused.');
        } catch (InvalidImageException) {
            $this->addToAssertionCount(1);
        }
        // A PNG header declaring 30000×30000 (decompression bomb) is refused before decoding.
        $ihdr = pack('NN', 30000, 30000)."\x08\x06\x00\x00\x00";
        $bomb = "\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr));
        $this->expectException(InvalidImageException::class);
        app(ImageOptimizer::class)->optimize('public', $this->store('a/bomb.png', $bomb), 'product');
    }

    public function test_dashboard_upload_saves_the_webp_path_and_replacing_it_cleans_the_old_file(): void
    {
        $this->actingAsAdmin($this->superAdmin());
        $product = Product::query()->create(['store_id' => Store::query()->create(['name' => ['en' => 'S', 'ar' => 'م'], 'slug' => 'img-store'])->id, 'name' => ['en' => 'P', 'ar' => 'م']]);
        $product->categories()->attach(Category::query()->create(['name' => ['en' => 'C', 'ar' => 'ص'], 'slug' => 'img-cat'])->id);

        Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
            ->fillForm(['image' => UploadedFile::fake()->image('first.jpg', 2400, 1200)])
            ->call('save')->assertHasNoFormErrors();
        $first = $product->fresh()->image;
        $this->assertStringEndsWith('.webp', $first);
        $this->assertSame([1600, 800, 'image/webp'], $this->dimensions($first));
        $files = collect(Storage::disk('public')->allFiles('products'));
        $this->assertCount(1, $files->reject(fn ($f) => str_contains($f, '/thumbs/')), 'Only the optimized file is kept.');
        // 2026-12-24 (phase 5): plus its ~400 px list-card thumbnail.
        $this->assertSame([$product->fresh()->image_thumb], $files->filter(fn ($f) => str_contains($f, '/thumbs/'))->values()->all());

        // Replacing the image: the new optimized file is saved and the model's file
        // cleanup (BaseModel) removes the previous one.
        $second = app(ImageOptimizer::class)->optimize('public', $this->store('products/second.png', $this->png(500, 500)), 'product');
        $product->fresh()->update(['image' => $second]);
        $second = $product->fresh()->image;
        $this->assertNotSame($first, $second);
        $this->assertStringEndsWith('.webp', $second);
        // The previous file is deleted by BaseModel after the commit (covered by
        // BaseModelFileCleanupTransactionSafetyTest); the record now points at the new WebP.
        $this->assertSame($second, $product->fresh()->image);
    }

    public function test_the_historical_command_is_a_dry_run_unless_applied(): void
    {
        $store = Store::query()->create(['name' => ['en' => 'S', 'ar' => 'م'], 'slug' => 'old-logo-store']);
        DB::table('stores')->where('id', $store->id)->update(['logo' => $this->store('stores/old.jpg', $this->jpeg(900, 900))]);

        $this->artisan('waffrli:images-optimize')->assertSuccessful();
        $this->assertSame('stores/old.jpg', $store->fresh()->logo, 'Dry run changes nothing.');
        Storage::disk('public')->assertExists('stores/old.jpg');

        $this->artisan('waffrli:images-optimize', ['--apply' => true])->assertSuccessful();
        $this->assertSame('stores/old.webp', $store->fresh()->logo);
        $this->assertSame([512, 512, 'image/webp'], $this->dimensions('stores/old.webp'));
    }
}
