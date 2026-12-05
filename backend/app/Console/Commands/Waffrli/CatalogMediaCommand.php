<?php

namespace App\Console\Commands\Waffrli;

use App\Models\Product;
use App\Models\Store;
use App\Models\StoreCategory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * WAFFRLI (2026-12-05) — imports REAL catalogue photos whose source and
 * usage rights are recorded, into the public media disk (the disk Filament
 * and the API already read: storage/app/public, served at /storage).
 *
 *   php artisan waffrli:catalog-media /path/to/folder [--dry-run] [--replace]
 *
 * The folder holds the original photos and a sources.json:
 *
 *   {"images": [{
 *     "file": "orontes-front.jpg",
 *     "kind": "store_cover",                 // store_cover | store_gallery | product | store_category | area
 *     "store": "hama-orontes-w371239336",     // store slug (store_*, product)
 *     "product": "kibbeh-labanieh",           // product name in English, slugged (product)
 *     "category": "hama-grills",              // store category slug (store_category)
 *     "area": "bab-qibli",                    // area key (area)
 *     "source_url": "https://…",              // where the photo was published
 *     "author": "…",
 *     "license": "CC BY-SA 4.0",              // a licence, or …
 *     "permission": "Written permission from the owner, 2026-12-10",  // … a recorded permission
 *     "collected_at": "2026-12-05"
 *   }]}
 *
 * A photo without a licence or a recorded permission is refused: nothing
 * generated, stock or of unknown origin is imported. Each accepted photo is
 * re-encoded to WebP (aspect ratio kept, longest side at most 1600 px),
 * written to a stable path, and recorded in hama/manifest.json with its
 * source, author, rights, dates and checksum:
 *
 *   hama/stores/<store>/cover.webp
 *   hama/stores/<store>/gallery/<name>.webp
 *   hama/products/<store>/<product>.webp
 *   hama/categories/<category>.webp
 *   hama/areas/<area>.webp
 *
 * Database: a store cover becomes the store's logo, a category photo the
 * category image and a product photo the product image, only where none is
 * set yet (or with --replace). It never downloads anything itself.
 */
class CatalogMediaCommand extends Command
{
    protected $signature = 'waffrli:catalog-media {source : Folder with the photos and sources.json}
        {--root=hama : Folder on the media disk}
        {--dry-run : Check everything, write nothing}
        {--replace : Replace images already set in the database}';

    protected $description = 'Import real catalogue photos with recorded source and rights (WebP, manifest.json)';

    public const DISK = 'public';

    public const MAX_SIDE = 1600;

    public const QUALITY = 82;

    public function handle(): int
    {
        $source = rtrim((string) $this->argument('source'), '/');
        $root = trim((string) $this->option('root'), '/');
        if (! preg_match('/^[a-z0-9-]+$/', $root)) {
            $this->error('--root must be a simple folder name.');

            return self::FAILURE;
        }
        if (! is_file($source.'/sources.json')) {
            $this->error("No sources.json in {$source}.");

            return self::FAILURE;
        }
        if (! function_exists('imagewebp')) {
            $this->error('The PHP GD extension with WebP support is required.');

            return self::FAILURE;
        }

        $entries = json_decode((string) file_get_contents($source.'/sources.json'), true)['images'] ?? null;
        if (! is_array($entries)) {
            $this->error('sources.json must contain an "images" list.');

            return self::FAILURE;
        }

        $disk = Storage::disk(self::DISK);
        $manifestPath = $root.'/manifest.json';
        $manifest = $disk->exists($manifestPath) ? (json_decode((string) $disk->get($manifestPath), true) ?: []) : [];
        $manifest += ['generated_by' => 'waffrli:catalog-media', 'disk' => self::DISK, 'images' => []];
        $byPath = collect($manifest['images'])->keyBy('path')->all();

        $dry = (bool) $this->option('dry-run');
        $imported = $refused = 0;
        foreach ($entries as $i => $entry) {
            $label = '#'.($i + 1).' '.($entry['file'] ?? '?');
            try {
                [$target, $model] = $this->target($root, (array) $entry);
                $this->assertRights((array) $entry);
                $file = $source.'/'.basename((string) $entry['file']);
                if (! is_file($file)) {
                    throw new RuntimeException('file not found');
                }
                [$webp, $width, $height] = $this->webp($file);
            } catch (RuntimeException $e) {
                $refused++;
                $this->warn("Refused {$label}: {$e->getMessage()}");

                continue;
            }

            $record = [
                'path' => $target,
                'kind' => $entry['kind'],
                'store' => $entry['store'] ?? null,
                'product' => $entry['product'] ?? null,
                'category' => $entry['category'] ?? null,
                'area' => $entry['area'] ?? null,
                'original_file' => basename((string) $entry['file']),
                'source_url' => $entry['source_url'] ?? null,
                'author' => $entry['author'] ?? null,
                'license' => $entry['license'] ?? null,
                'permission' => $entry['permission'] ?? null,
                'collected_at' => $entry['collected_at'] ?? null,
                'imported_at' => now()->toIso8601String(),
                'width' => $width, 'height' => $height, 'bytes' => strlen($webp),
                'sha256' => hash('sha256', $webp),
            ];
            $this->line(($dry ? '[dry-run] ' : '')."{$label} -> {$target} ({$width}x{$height}, ".round(strlen($webp) / 1024).' KB)');
            $imported++;
            if ($dry) {
                continue;
            }
            $disk->put($target, $webp, ['visibility' => 'public']);
            $byPath[$target] = $record;
            $this->apply($model, $target);
        }

        if (! $dry) {
            $manifest['images'] = array_values($byPath);
            $manifest['updated_at'] = now()->toIso8601String();
            $disk->put($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ['visibility' => 'public']);
        }
        $this->info("Imported {$imported}, refused {$refused}.".($dry ? ' Dry run: nothing written.' : " Manifest: {$manifestPath}"));

        return $refused > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0: string, 1: array{0: string, 1: ?object}} [path on the disk, [image column, model or null]] */
    protected function target(string $root, array $e): array
    {
        $slug = fn (?string $v, string $what) => preg_match('/^[a-z0-9][a-z0-9-]{0,119}$/', (string) $v)
            ? (string) $v : throw new RuntimeException("invalid {$what}");

        switch ($e['kind'] ?? null) {
            case 'store_cover':
                $store = Store::query()->where('slug', $slug($e['store'] ?? null, 'store'))->first() ?? throw new RuntimeException('unknown store');

                return ["{$root}/stores/{$store->slug}/cover.webp", ['logo', $store]];
            case 'store_gallery':
                $store = Store::query()->where('slug', $slug($e['store'] ?? null, 'store'))->first() ?? throw new RuntimeException('unknown store');
                $name = Str::slug(pathinfo((string) ($e['file'] ?? ''), PATHINFO_FILENAME)) ?: throw new RuntimeException('invalid file name');

                return ["{$root}/stores/{$store->slug}/gallery/{$name}.webp", ['', null]];
            case 'product':
                $store = Store::query()->where('slug', $slug($e['store'] ?? null, 'store'))->first() ?? throw new RuntimeException('unknown store');
                $key = $slug($e['product'] ?? null, 'product');
                $product = Product::query()->where('store_id', $store->id)->get()
                    ->first(fn (Product $p) => Str::slug((string) $p->getTranslation('name', 'en', false)) === $key)
                    ?? throw new RuntimeException('unknown product (add the real product first)');

                return ["{$root}/products/{$store->slug}/{$key}.webp", ['image', $product]];
            case 'store_category':
                $category = StoreCategory::query()->where('slug', $slug($e['category'] ?? null, 'category'))->first() ?? throw new RuntimeException('unknown store category');

                return ["{$root}/categories/{$category->slug}.webp", ['image', $category]];
            case 'area':
                return ["{$root}/areas/".$slug($e['area'] ?? null, 'area').'.webp', ['', null]];
            default:
                throw new RuntimeException('kind must be store_cover, store_gallery, product, store_category or area');
        }
    }

    protected function assertRights(array $e): void
    {
        $license = trim((string) ($e['license'] ?? ''));
        $permission = trim((string) ($e['permission'] ?? ''));
        if ($license === '' && $permission === '') {
            throw new RuntimeException('no licence and no recorded permission');
        }
        if (trim((string) ($e['source_url'] ?? '')) === '' && $permission === '') {
            throw new RuntimeException('no source_url (required unless a permission is recorded)');
        }
        if (trim((string) ($e['collected_at'] ?? '')) === '') {
            throw new RuntimeException('no collected_at date');
        }
    }

    /** @return array{0: string, 1: int, 2: int} WebP bytes, width, height */
    protected function webp(string $file): array
    {
        $info = @getimagesize($file);
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('not a JPEG, PNG or WebP image');
        }
        $image = @imagecreatefromstring((string) file_get_contents($file));
        if (! $image) {
            throw new RuntimeException('unreadable image');
        }
        [$w, $h] = [imagesx($image), imagesy($image)];
        $scale = min(1, self::MAX_SIDE / max($w, $h));
        if ($scale < 1) {
            [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
            $resized = imagecreatetruecolor($nw, $nh);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($image);
            [$image, $w, $h] = [$resized, $nw, $nh];
        }
        ob_start();
        imagewebp($image, null, self::QUALITY);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return [$bytes, $w, $h];
    }

    /** @param array{0: string, 1: ?object} $model */
    protected function apply(array $model, string $path): void
    {
        [$column, $record] = $model;
        if ($record === null || $column === '') {
            return;
        }
        if ($record->{$column} && ! $this->option('replace')) {
            return;
        }
        $record->forceFill([$column => $path])->save();
    }
}
