<?php

namespace App\Support\Media;

use Illuminate\Support\Facades\Storage;

/** WAFFRLI (2026-12-31) — absolute link of a file on the public disk; null without a file. */
final class PublicFile
{
    public static function url(?string $path): ?string
    {
        return $path ? Storage::disk('public')->url($path) : null;
    }
}
