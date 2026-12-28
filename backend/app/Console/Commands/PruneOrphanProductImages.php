<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Remove product image files that are no longer referenced by any product.
 *
 * Soft-deleted products still reserve their image path so audit/history can
 * restore them safely. Only files under `products/` are considered; other
 * public-disk assets (future logos, proofs, etc.) are never touched.
 */
class PruneOrphanProductImages extends Command
{
    protected $signature = 'catalog:prune-orphan-images
        {--dry-run : Report orphan files without deleting them}';

    protected $description = 'Delete unreferenced product images from the catalog media disk';

    public function handle(): int
    {
        $disk = Storage::disk((string) config('catalog.media_disk', 'public'));
        $dryRun = (bool) $this->option('dry-run');

        $referenced = Product::withTrashed()
            ->whereNotNull('image_path')
            ->pluck('image_path')
            ->map(static fn (mixed $path): string => ltrim((string) $path, '/'))
            ->filter(static fn (string $path): bool => $path !== '')
            ->values()
            ->all();

        $orphans = collect($disk->allFiles('products'))
            ->map(static fn (string $path): string => ltrim($path, '/'))
            ->reject(static fn (string $path): bool => in_array($path, $referenced, true))
            ->values();

        if ($orphans->isEmpty()) {
            $this->info('No orphan product images found.');

            return self::SUCCESS;
        }

        foreach ($orphans as $path) {
            if ($dryRun) {
                $this->line("[dry-run] Would delete: {$path}");

                continue;
            }

            if ($disk->delete($path)) {
                $this->line("Deleted: {$path}");
            } else {
                $this->warn("Failed to delete: {$path}");
            }
        }

        $count = $orphans->count();

        $this->info($dryRun
            ? "Found {$count} orphan product image(s) (dry run, nothing deleted)."
            : "Deleted {$count} orphan product image(s).");

        return self::SUCCESS;
    }
}
