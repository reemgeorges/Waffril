<?php

namespace App\Console\Commands\Waffrli;

use App\Services\Media\ImageOptimizer;
use App\Services\Media\InvalidImageException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * WAFFRLI (2026-12-23) — OPTIONAL one-off conversion of images uploaded
 * before the WebP pipeline. Dry run by default: it lists what would change
 * and touches nothing. With --apply it converts one file at a time through
 * ImageOptimizer and repoints the row; a file that fails stays as it is.
 * Never run automatically.
 *
 *   php artisan waffrli:images-optimize            # dry run
 *   php artisan waffrli:images-optimize --apply    # convert
 */
class OptimizeImagesCommand extends Command
{
    /** [table, column, purpose] */
    public const TARGETS = [
        ['products', 'image', 'product'],
        ['stores', 'logo', 'logo'],
        ['stores', 'image', 'cover'],
        ['categories', 'image', 'category'],
        ['store_categories', 'image', 'category'],
        ['home_sliders', 'image', 'banner'],
        ['startup_advertisements', 'image', 'advertisement'],
        ['store_packages', 'image', 'package'],
    ];

    protected $signature = 'waffrli:images-optimize {--apply : Convert and update the rows (default: dry run)} {--limit=0 : Stop after this many files}';

    protected $description = 'Optionally convert existing dashboard images to WebP (dry run by default)';

    public function handle(ImageOptimizer $optimizer): int
    {
        $apply = (bool) $this->option('apply');
        $limit = max(0, (int) $this->option('limit'));
        $disk = Storage::disk('public');
        [$seen, $converted, $kept, $failed] = [0, 0, 0, 0];

        foreach (self::TARGETS as [$table, $column, $purpose]) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->whereNotNull($column)->where($column, 'not like', '%.webp')->orderBy('id')->get(['id', $column]) as $row) {
                if ($limit > 0 && $seen >= $limit) {
                    break 2;
                }
                $seen++;
                $path = (string) $row->{$column};
                if (! $disk->exists($path)) {
                    $this->warn("{$table}#{$row->id}: missing file {$path} (skipped)");
                    $failed++;

                    continue;
                }
                if (! $apply) {
                    $this->line("[dry-run] {$table}#{$row->id}: {$path} → WebP ({$purpose})");

                    continue;
                }
                try {
                    $new = $optimizer->optimize('public', $path, $purpose);
                } catch (InvalidImageException $e) {
                    $this->warn("{$table}#{$row->id}: {$e->getMessage()} (kept)");
                    $failed++;

                    continue;
                }
                if ($new === $path) {
                    $kept++;

                    continue;
                }
                DB::table($table)->where('id', $row->id)->update([$column => $new]);
                $converted++;
                $this->line("{$table}#{$row->id}: {$path} → {$new}");
            }
        }

        $this->info($apply
            ? "Converted {$converted}, kept {$kept}, failed {$failed} (of {$seen})."
            : "Dry run: {$seen} image(s) would be considered. Nothing was changed. Use --apply to convert.");

        return self::SUCCESS;
    }
}
