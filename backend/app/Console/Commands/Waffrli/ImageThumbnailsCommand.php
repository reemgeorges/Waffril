<?php

namespace App\Console\Commands\Waffrli;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\StoreCategory;
use App\Models\StorePackage;
use App\Services\Media\ImageOptimizer;
use Illuminate\Console\Command;

/**
 * WAFFRLI (2026-12-24, phase 5) — thumbnails for images uploaded before the
 * thumbnail pipeline. Idempotent and resumable: it only processes rows whose
 * thumbnail column is still empty, in id-ordered chunks with bounded memory,
 * so an interrupted run continues where it stopped. Dry run by default;
 * never run automatically.
 *
 *   php artisan waffrli:images-thumbnails                    # dry run (counts only)
 *   php artisan waffrli:images-thumbnails --apply            # generate missing thumbnails
 *   php artisan waffrli:images-thumbnails --apply --limit=500 --chunk=50
 */
class ImageThumbnailsCommand extends Command
{
    /** @var list<class-string> */
    public const MODELS = [Product::class, StorePackage::class, Store::class, Category::class, StoreCategory::class];

    protected $signature = 'waffrli:images-thumbnails {--apply : Generate and save the missing thumbnails (default: dry run)} {--limit=0 : Stop after this many images} {--chunk=100 : Rows per batch}';

    protected $description = 'Generate missing list-card thumbnails for existing images (dry run by default)';

    public function handle(ImageOptimizer $optimizer): int
    {
        $apply = (bool) $this->option('apply');
        $limit = max(0, (int) $this->option('limit'));
        $chunk = max(1, min(1000, (int) $this->option('chunk')));
        [$seen, $made, $reused, $failed] = [0, 0, 0, 0];

        foreach (self::MODELS as $class) {
            $model = new $class;
            foreach ($model->thumbnailColumns() as $source => $thumb) {
                $query = $class::query()->withoutGlobalScopes()->whereNotNull($source)->where($source, '!=', '')->whereNull($thumb);
                $pending = (clone $query)->count();
                $this->line(sprintf('%s.%s: %d image(s) without a thumbnail', class_basename($class), $source, $pending));
                if (! $apply || $pending === 0) {
                    $seen += $pending;

                    continue;
                }
                $query->select([$model->getKeyName(), $source])->chunkById($chunk, function ($rows) use (&$seen, &$made, &$reused, &$failed, $limit, $class, $source, $thumb, $optimizer) {
                    foreach ($rows as $row) {
                        if ($limit > 0 && $seen >= $limit) {
                            return false;
                        }
                        $seen++;
                        $path = $optimizer->thumbnail('public', (string) $row->{$source});
                        if ($path === null) {
                            $failed++;

                            continue;
                        }
                        // Only if nothing changed meanwhile (same source, still no thumbnail).
                        $class::query()->withoutGlobalScopes()->whereKey($row->getKey())->where($source, $row->{$source})->whereNull($thumb)->update([$thumb => $path]);
                        $path === $row->{$source} ? $reused++ : $made++;
                    }
                    $this->output->write('.');
                    gc_collect_cycles();
                });
                $this->newLine();
                if ($limit > 0 && $seen >= $limit) {
                    break 2;
                }
            }
        }

        $this->info($apply
            ? "Thumbnails created {$made}, reused (already small or SVG) {$reused}, not possible {$failed} (of {$seen} processed). Run again to continue."
            : "Dry run: {$seen} image(s) without a thumbnail. Nothing was changed. Use --apply to generate them.");

        return self::SUCCESS;
    }
}
