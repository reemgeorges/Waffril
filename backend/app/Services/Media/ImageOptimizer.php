<?php

namespace App\Services\Media;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * WAFFRLI (2026-12-23) — the single image optimization pipeline for every
 * dashboard image upload (and the optional historical command).
 *
 * - JPEG, PNG and still WebP become WebP (config waffrli.images.quality,
 *   82 by default), written as a real `.webp` file next to the upload; the
 *   database keeps the optimized path and the original is removed only
 *   after the WebP was written successfully.
 * - JPEG EXIF orientation is applied before encoding (metadata is dropped:
 *   GD never copies it). Transparency is preserved (alpha channel kept).
 * - Aspect ratio kept; scaled down to the purpose's maximum box, never up.
 * - Safety: the declared size is read from the header first; images above
 *   waffrli.images.max_pixels are refused before decoding (decompression
 *   bombs); unreadable files are refused.
 * - Not converted, kept byte for byte: SVG, animated GIF / WebP, and any
 *   non-image file. A conversion failure keeps the uploaded original.
 */
class ImageOptimizer
{
    /** Max box (width × height) per purpose, in pixels. */
    public const PURPOSES = [
        'logo' => [512, 512],
        'cover' => [1920, 1080],
        'product' => [1600, 1600],
        'category' => [800, 800],
        'banner' => [1920, 1080],
        'advertisement' => [1600, 1600],
        'package' => [1600, 1600],
        'avatar' => [512, 512],
        'default' => [1920, 1920],
        // 2026-12-24 (phase 5): list-card thumbnails (~400 px wide; tall images capped).
        'thumbnail' => [400, 1200],
    ];

    public static function supported(): bool
    {
        return function_exists('imagewebp') && function_exists('imagecreatefromstring');
    }

    public static function quality(): int
    {
        return max(40, min(100, (int) config('waffrli.images.quality', 82)));
    }

    /**
     * Optimize the file stored at $path on $disk. Returns the path the
     * database must reference: the new .webp path, or $path unchanged when
     * the file is kept as is (SVG, animated, not an image, already optimal,
     * or the conversion failed).
     *
     * @throws InvalidImageException when the upload is not a safe raster image it should be
     */
    public function optimize(string $disk, string $path, string $purpose = 'default'): string
    {
        $storage = Storage::disk($disk);
        $bytes = $storage->get($path);
        if ($bytes === null || $bytes === '') {
            throw new InvalidImageException(__('admin.images.unreadable'));
        }
        $result = $this->convert($bytes, $purpose);
        if ($result === null) {
            return $path; // kept as is
        }

        $target = $this->targetPath($storage, $path);
        if (! $storage->put($target, $result['bytes'], ['ContentType' => 'image/webp', 'mimetype' => 'image/webp'])) {
            Log::warning('image.optimize_write_failed', ['path' => $path]);

            return $path;
        }
        if ($target !== $path) {
            $storage->delete($path);
        }

        return $target;
    }

    /**
     * 2026-12-24 (phase 5) — a ~400 px wide WebP thumbnail of a stored image,
     * written next to it as `{dir}/thumbs/{name}-400.webp`. Returns the path
     * to serve as the thumbnail:
     *  - the new thumbnail file;
     *  - the image itself when it is already small enough (WebP within the
     *    thumbnail box) or a vector SVG — never re-encoded or upscaled;
     *  - null when no thumbnail can be made (animated / non-image / missing
     *    file / unsupported encoder / decode failure). Never throws.
     */
    public function thumbnail(string $disk, string $path): ?string
    {
        try {
            $storage = Storage::disk($disk);
            if (! $storage->exists($path)) {
                return null;
            }
            $bytes = (string) $storage->get($path);
            $kind = $this->detect($bytes);
            if ($kind === 'svg') {
                return $path;
            }
            if (in_array($kind, ['animated', 'other'], true)) {
                return null;
            }
            [$maxW, $maxH] = self::PURPOSES['thumbnail'];
            $info = @getimagesizefromstring($bytes);
            if ($info !== false && $kind !== 'jpeg' && (int) $info[0] <= $maxW && (int) $info[1] <= $maxH) {
                return $path;   // already thumbnail-sized: served as is
            }
            $result = $this->convert($bytes, 'thumbnail');
            if ($result === null) {
                return $kind === 'webp' ? $path : null;
            }
            $dir = trim(dirname($path), '.');
            $target = ($dir !== '' ? $dir.'/' : '').'thumbs/'.pathinfo($path, PATHINFO_FILENAME).'-'.$maxW.'.webp';
            if (! $storage->put($target, $result['bytes'], ['ContentType' => 'image/webp', 'mimetype' => 'image/webp'])) {
                Log::warning('image.thumbnail_write_failed', ['path' => $path]);

                return null;
            }

            return $target;
        } catch (\Throwable $e) {
            Log::warning('image.thumbnail_failed', ['path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Convert raw bytes. Returns null when the image must be kept unchanged.
     *
     * @return array{bytes: string, width: int, height: int}|null
     */
    public function convert(string $bytes, string $purpose = 'default'): ?array
    {
        $kind = $this->detect($bytes);
        if (in_array($kind, ['svg', 'animated', 'other'], true)) {
            return null;
        }
        if (! self::supported()) {
            Log::warning('image.optimize_unsupported');

            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            throw new InvalidImageException(__('admin.images.unreadable'));
        }
        [$width, $height] = [(int) $info[0], (int) $info[1]];
        if ($width * $height > (int) config('waffrli.images.max_pixels', 40_000_000)) {
            throw new InvalidImageException(__('admin.images.too_large'));
        }
        [$maxW, $maxH] = self::PURPOSES[$purpose] ?? self::PURPOSES['default'];
        $orientation = $kind === 'jpeg' ? $this->orientation($bytes) : 1;
        $rotated = in_array($orientation, [5, 6, 7, 8], true);
        // An already-WebP image that fits its box and needs no rotation is kept as uploaded.
        if ($kind === 'webp' && $width <= $maxW && $height <= $maxH) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new InvalidImageException(__('admin.images.unreadable'));
        }
        try {
            $image = $this->orient($image, $orientation);
            [$width, $height] = $rotated ? [$height, $width] : [$width, $height];
            $scale = min(1.0, $maxW / $width, $maxH / $height); // never upscale
            $newW = max(1, (int) round($width * $scale));
            $newH = max(1, (int) round($height * $scale));
            $canvas = imagecreatetruecolor($newW, $newH);
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
            if (! imageistruecolor($image)) {
                imagepalettetotruecolor($image);
            }
            imagealphablending($image, true);
            imagesavealpha($image, true);
            imagecopyresampled($canvas, $image, 0, 0, 0, 0, $newW, $newH, $width, $height);

            ob_start();
            $ok = imagewebp($canvas, null, self::quality());
            $webp = (string) ob_get_clean();
            imagedestroy($canvas);
            if (! $ok || $webp === '') {
                Log::warning('image.optimize_encode_failed');

                return null;
            }

            return ['bytes' => $webp, 'width' => $newW, 'height' => $newH];
        } finally {
            imagedestroy($image);
        }
    }

    /** jpeg | png | webp | gif | svg | animated | other */
    public function detect(string $bytes): string
    {
        $head = substr($bytes, 0, 64);
        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return 'jpeg';
        }
        if (str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            // APNG (animated PNG) carries an acTL chunk before the image data.
            return str_contains(substr($bytes, 0, 4096), 'acTL') ? 'animated' : 'png';
        }
        if (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
            return (str_contains(substr($bytes, 0, 4096), 'ANIM') || str_contains(substr($bytes, 0, 4096), 'ANMF')) ? 'animated' : 'webp';
        }
        if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) {
            // More than one image descriptor / graphic control block: animated, kept as is.
            return substr_count($bytes, "\x21\xF9\x04") > 1 ? 'animated' : 'gif';
        }
        $text = ltrim(substr($bytes, 0, 1024));
        if (str_starts_with($text, '<?xml') || str_starts_with($text, '<svg') || str_contains($text, '<svg')) {
            return 'svg';
        }

        return 'other';
    }

    protected function orientation(string $bytes): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));

        return is_array($exif) ? max(1, min(8, (int) ($exif['Orientation'] ?? 1))) : 1;
    }

    /** @param \GdImage $image */
    protected function orient($image, int $orientation)
    {
        $rotate = fn ($img, int $angle) => imagerotate($img, $angle, imagecolorallocatealpha($img, 0, 0, 0, 127)) ?: $img;
        switch ($orientation) {
            case 2: imageflip($image, IMG_FLIP_HORIZONTAL);

                return $image;
            case 3: return $rotate($image, 180);
            case 4: imageflip($image, IMG_FLIP_VERTICAL);

                return $image;
            case 5: imageflip($image, IMG_FLIP_HORIZONTAL);

                return $rotate($image, 90);
            case 6: return $rotate($image, -90);
            case 7: imageflip($image, IMG_FLIP_HORIZONTAL);

                return $rotate($image, -90);
            case 8: return $rotate($image, 90);
            default: return $image;
        }
    }

    protected function targetPath($storage, string $path): string
    {
        $dir = trim(str_replace('\\', '/', dirname($path)), './');
        $base = Str::slug(pathinfo($path, PATHINFO_FILENAME)) ?: Str::random(16);
        $candidate = ($dir !== '' ? $dir.'/' : '').$base.'.webp';
        if ($candidate !== $path && $storage->exists($candidate)) {
            $candidate = ($dir !== '' ? $dir.'/' : '').$base.'-'.Str::lower(Str::random(6)).'.webp';
        }

        return $candidate;
    }
}
