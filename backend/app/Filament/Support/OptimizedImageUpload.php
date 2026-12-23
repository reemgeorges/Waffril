<?php

namespace App\Filament\Support;

use App\Services\Media\ImageOptimizer;
use App\Services\Media\InvalidImageException;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * WAFFRLI (2026-12-23) — every dashboard image upload goes through the
 * central ImageOptimizer: stored on the field's own disk and directory as
 * usual, then converted to WebP (orientation, transparency, max size per
 * purpose, never upscaled). The path saved in the database is the WebP
 * file; SVG and animated images are kept as uploaded. A file that is not a
 * safe image is refused with a validation error, nothing is stored.
 */
final class OptimizedImageUpload
{
    public static function apply(FileUpload $upload, string $purpose): FileUpload
    {
        return $upload
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/svg+xml'])
            ->saveUploadedFileUsing(function (TemporaryUploadedFile $file, FileUpload $component) use ($purpose): ?string {
                $disk = $component->getDiskName();
                $stored = $file->storePubliclyAs(
                    $component->getDirectory() ?? '',
                    $component->getUploadedFileNameForStorage($file),
                    $disk,
                );
                if (! is_string($stored)) {
                    return null;
                }
                try {
                    return app(ImageOptimizer::class)->optimize($disk, $stored, $purpose);
                } catch (InvalidImageException $e) {
                    Storage::disk($disk)->delete($stored);
                    throw ValidationException::withMessages([$component->getStatePath() => $e->getMessage()]);
                }
            });
    }
}
