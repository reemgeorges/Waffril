<?php

namespace App\Console\Commands\Waffrli;

use App\Models\Product;
use App\Models\Store;
use App\Models\StoreCategory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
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
 *     "kind": "store_cover",                 // see "Kinds" below
 *     "depiction": "actual",                 // "actual" (this very store/product) or "illustrative"
 *     "store": "hama-orontes-w371239336",     // store slug (store_*, product)
 *     "product": "kibbeh-labanieh",           // product name in English, slugged (product)
 *     "key": "shawarma",                     // library key (illustrative_product)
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
 * Kinds. Photos of the actual store are kept apart from illustrative ones,
 * by folder and in the manifest ("depiction"), and must say which they are:
 *
 *   actual (a photo of this very store, or of this store's own product):
 *     store_cover          hama/stores/<store>/cover.webp           → the store's logo
 *     store_gallery        hama/stores/<store>/gallery/<name>.webp
 *     product              hama/products/<store>/<product>.webp     → the product's image
 *   illustrative (shows the kind of thing, not this store's):
 *     store_category       hama/illustrative/categories/<category>.webp → the category's image
 *     illustrative_product hama/illustrative/products/<key>.webp    (a library; attached to nothing)
 *     area                 hama/illustrative/areas/<area>.webp
 *
 * An illustrative photo is never set as a store's or a product's image.
 * Nothing already there is overwritten without --replace: a file already at
 * its path is kept as it is (not downloaded, not re-encoded, not rewritten),
 * and a database column already set is kept. Paths are fixed per entry, so a
 * re-import never adds a second copy; two entries for the same path are
 * refused.
 *
 * --download: an entry whose file is not in the folder may give the
 * licensed original instead, as "download_url" (https on an allowed host
 * only: upload.wikimedia.org for Wikimedia Commons, live.staticflickr.com
 * for CC-licensed Flickr photos found through Openverse) with its "sha1"
 * (from the Commons API, or of the Flickr file when it was selected). The
 * file is fetched to a temporary file, checked against the SHA-1, imported
 * like a local file and deleted. Nothing else is ever downloaded.
 * With "download_width" (a standard Commons thumbnail width: 330, 500, 960,
 * 1280 or 1920) the rendering of that same original at that width is
 * fetched instead (its path is derived from download_url, never given
 * freely); Commons renders thumbnails on demand, so their bytes have no
 * fixed SHA-1: the file is checked to be an image and the SHA-1 of what was
 * fetched is recorded (next to the original's "sha1", optional here). Use it where Commons limits
 * downloads of originals; the import keeps at most 1600 px anyway.
 */
class CatalogMediaCommand extends Command
{
    protected $signature = 'waffrli:catalog-media {source : Folder with the photos and sources.json}
        {--root=hama : Folder on the media disk}
        {--dry-run : Check everything, write nothing}
        {--replace : Overwrite files already on the disk and images already set in the database}
        {--download : Fetch missing files from their download_url (allowed hosts only, SHA-1 checked)}';

    protected $description = 'Import real catalogue photos with recorded source and rights (WebP, manifest.json)';

    public const DISK = 'public';

    public const MAX_SIDE = 1600;

    public const QUALITY = 82;

    /** Hosts --download may fetch from: Wikimedia Commons and Flickr static files, each in its own path format. */
    public const DOWNLOAD_HOSTS = ['upload.wikimedia.org', 'live.staticflickr.com'];

    /** A Flickr static photo file: /<server>/<id>_<secret>[_<size>].jpg */
    protected const FLICKR_PATH = '#^/\d+/\d+_[0-9a-f]+(?:_[a-z0-9]{1,2})?\.jpe?g$#';

    public const DOWNLOAD_MAX_BYTES = 40 * 1024 * 1024;

    /** Thumbnail widths Commons serves from its cache (https://w.wiki/GHai). */
    public const DOWNLOAD_WIDTHS = [330, 500, 960, 1280, 1920];

    /** @var array<string, string> SHA-1 of each downloaded file, by entry file name */
    protected array $downloaded = [];

    /** @var list<string> temporary downloads, deleted at the end */
    protected array $temporary = [];

    public function handle(): int
    {
        $this->downloaded = [];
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
        $replace = (bool) $this->option('replace');
        $imported = $kept = $refused = 0;
        $seen = [];
        foreach ($entries as $i => $entry) {
            $label = '#'.($i + 1).' '.($entry['file'] ?? '?');
            try {
                [$target, $model] = $this->target($root, (array) $entry);
                $this->assertRights((array) $entry);
                if (isset($seen[$target])) {
                    throw new RuntimeException("same path as {$seen[$target]} ({$target})");
                }
                $seen[$target] = $label;
                if ($disk->exists($target) && ! $replace) {
                    $kept++;
                    $this->line(($dry ? '[dry-run] ' : '')."{$label}: {$target} is already on the disk; kept (use --replace to overwrite)");
                    if (! $dry) {
                        $this->apply($model, $target);
                    }

                    continue;
                }
                $file = $source.'/'.basename((string) $entry['file']);
                if (! is_file($file) && $this->option('download') && ! empty($entry['download_url'])) {
                    $file = $this->download((array) $entry);
                }
                if (! is_file($file)) {
                    throw new RuntimeException('file not found'.($this->option('download') ? '' : ' (use --download for entries with a download_url)'));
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
                'depiction' => $entry['depiction'],
                'key' => $entry['key'] ?? null,
                'store' => $entry['store'] ?? null,
                'product' => $entry['product'] ?? null,
                'category' => $entry['category'] ?? null,
                'area' => $entry['area'] ?? null,
                'title' => $entry['title'] ?? null,
                'original_file' => basename((string) $entry['file']),
                'source_url' => $entry['source_url'] ?? null,
                'author' => $entry['author'] ?? null,
                'license' => $entry['license'] ?? null,
                'license_url' => $entry['license_url'] ?? null,
                'download_url' => $entry['download_url'] ?? null,
                'original_sha1' => $entry['sha1'] ?? null,
                'download_width' => $entry['download_width'] ?? null,
                'downloaded_sha1' => $this->downloaded[basename((string) $entry['file'])] ?? null,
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

        array_map('unlink', array_filter($this->temporary, 'is_file'));
        $this->temporary = [];

        if (! $dry) {
            $manifest['images'] = array_values($byPath);
            $manifest['updated_at'] = now()->toIso8601String();
            $disk->put($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ['visibility' => 'public']);
        }
        $this->info("Imported {$imported}, kept {$kept} already on the disk, refused {$refused}.".($dry ? ' Dry run: nothing written.' : " Manifest: {$manifestPath}"));

        return $refused > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0: string, 1: array{0: string, 1: ?object}} [path on the disk, [image column, model or null]] */
    protected function target(string $root, array $e): array
    {
        $slug = fn (?string $v, string $what) => preg_match('/^[a-z0-9][a-z0-9-]{0,119}$/', (string) $v)
            ? (string) $v : throw new RuntimeException("invalid {$what}");

        switch ($e['kind'] ?? null) {
            case 'store_cover':
                $this->assertDepiction($e, 'actual');
                $store = Store::query()->where('slug', $slug($e['store'] ?? null, 'store'))->first() ?? throw new RuntimeException('unknown store');

                return ["{$root}/stores/{$store->slug}/cover.webp", ['logo', $store]];
            case 'store_gallery':
                $this->assertDepiction($e, 'actual');
                $store = Store::query()->where('slug', $slug($e['store'] ?? null, 'store'))->first() ?? throw new RuntimeException('unknown store');
                $name = Str::slug(pathinfo((string) ($e['file'] ?? ''), PATHINFO_FILENAME)) ?: throw new RuntimeException('invalid file name');

                return ["{$root}/stores/{$store->slug}/gallery/{$name}.webp", ['', null]];
            case 'product':
                $this->assertDepiction($e, 'actual');
                $store = Store::query()->where('slug', $slug($e['store'] ?? null, 'store'))->first() ?? throw new RuntimeException('unknown store');
                $key = $slug($e['product'] ?? null, 'product');
                $product = Product::query()->where('store_id', $store->id)->get()
                    ->first(fn (Product $p) => Str::slug((string) $p->getTranslation('name', 'en', false)) === $key)
                    ?? throw new RuntimeException('unknown product (add the real product first)');

                return ["{$root}/products/{$store->slug}/{$key}.webp", ['image', $product]];
            case 'store_category':
                $this->assertDepiction($e, 'illustrative');
                $category = StoreCategory::query()->where('slug', $slug($e['category'] ?? null, 'category'))->first() ?? throw new RuntimeException('unknown store category');

                return ["{$root}/illustrative/categories/{$category->slug}.webp", ['image', $category]];
            case 'illustrative_product':
                $this->assertDepiction($e, 'illustrative');

                return ["{$root}/illustrative/products/".$slug($e['key'] ?? null, 'key').'.webp', ['', null]];
            case 'area':
                $this->assertDepiction($e, 'illustrative');

                return ["{$root}/illustrative/areas/".$slug($e['area'] ?? null, 'area').'.webp', ['', null]];
            default:
                throw new RuntimeException('kind must be store_cover, store_gallery, product, store_category, illustrative_product or area');
        }
    }

    protected function assertDepiction(array $e, string $expected): void
    {
        $depiction = $e['depiction'] ?? null;
        if ($depiction !== $expected) {
            throw new RuntimeException($expected === 'actual'
                ? 'a '.$e['kind'].' must be a photo of this very store or product ("depiction": "actual"); illustrative photos go to illustrative_product'
                : 'a '.$e['kind'].' photo is illustrative: set "depiction": "illustrative"');
        }
    }

    /**
     * Fetches a licensed original, or its standard-width rendering, to a
     * temporary file; refuses other hosts, other files and any SHA-1 mismatch.
     */
    protected function download(array $e): string
    {
        $url = (string) $e['download_url'];
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || ! in_array($parts['host'] ?? '', self::DOWNLOAD_HOSTS, true)
            || isset($parts['query']) || isset($parts['user']) || isset($parts['port'])) {
            throw new RuntimeException('download_url must be an https file URL on '.implode(', ', self::DOWNLOAD_HOSTS));
        }
        if ($parts['host'] === 'live.staticflickr.com' && ! preg_match(self::FLICKR_PATH, $parts['path'] ?? '')) {
            throw new RuntimeException('a live.staticflickr.com download_url must be a photo file (/<server>/<id>_<secret>_b.jpg)');
        }
        $sha1 = strtolower((string) ($e['sha1'] ?? ''));
        $width = $e['download_width'] ?? null;
        if ($width !== null && $parts['host'] !== 'upload.wikimedia.org') {
            throw new RuntimeException('download_width is for Wikimedia Commons only');
        }
        if (($width === null || $sha1 !== '') && ! preg_match('/^[0-9a-f]{40}$/', $sha1)) {
            throw new RuntimeException('a download of an original needs the file\'s "sha1" (from the Commons API) to check it');
        }
        if ($width !== null) {
            if (! in_array($width, self::DOWNLOAD_WIDTHS, true)) {
                throw new RuntimeException('download_width must be one of '.implode(', ', self::DOWNLOAD_WIDTHS));
            }
            if (! preg_match('#^/wikipedia/commons/([0-9a-f])/(\1[0-9a-f])/([^/]+\.(?:jpe?g|png|webp))$#i', $parts['path'] ?? '', $m)) {
                throw new RuntimeException('download_width needs download_url to be a Commons original (/wikipedia/commons/x/xy/Name.jpg)');
            }
            $url = "https://{$parts['host']}/wikipedia/commons/thumb/{$m[1]}/{$m[2]}/{$m[3]}/{$width}px-{$m[3]}";
        }
        $response = Http::withHeaders(['User-Agent' => 'waffrli-catalog-media/1.0'])
            ->timeout(120)->retry(3, 5000, throw: false)->get($url);
        if (! $response->successful()) {
            throw new RuntimeException("download failed (HTTP {$response->status()})");
        }
        $body = $response->body();
        if (strlen($body) > self::DOWNLOAD_MAX_BYTES) {
            throw new RuntimeException('download larger than '.(self::DOWNLOAD_MAX_BYTES / 1048576).' MB');
        }
        if ($width === null && sha1($body) !== $sha1) {
            throw new RuntimeException('downloaded file does not match its sha1');
        }
        if ($width !== null && @getimagesizefromstring($body) === false) {
            throw new RuntimeException('downloaded rendering is not an image');
        }
        $path = tempnam(sys_get_temp_dir(), 'waffrli-media-');
        file_put_contents($path, $body);
        $this->temporary[] = $path;
        $this->downloaded[basename((string) $e['file'])] = sha1($body);

        return $path;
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
