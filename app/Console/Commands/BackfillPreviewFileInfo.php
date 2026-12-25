<?php

namespace App\Console\Commands;

use App\Models\ProductRetail;
use App\Services\New\ProductRetailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class BackfillPreviewFileInfo extends Command
{
    protected $signature = 'products:backfill-preview-file-info {--chunk=500 : Rows per batch} {--dry-run : Report what would change without writing}';

    protected $description = 'Record the size and MIME type of product preview files so the product page never makes a network call';

    private const PREVIEW_DIRECTORY = 'product/preview/';

    public function handle(ProductRetailService $productService): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $isDryRun = (bool) $this->option('dry-run');
        $updatedRows = 0;

        $productService->chunkWithoutPreviewFileInfo(chunk: $chunk, callback: function ($rows) use ($productService, $isDryRun, &$updatedRows): void {
            foreach ($rows as $row) {
                $updatedRows += $this->fillRow(productService: $productService, row: $row, isDryRun: $isDryRun) ? 1 : 0;
            }
        });

        $this->info(($isDryRun ? 'Would fill ' : 'Filled ')."{$updatedRows} preview files.");

        return self::SUCCESS;
    }

    private function fillRow(ProductRetailService $productService, ProductRetail $row, bool $isDryRun): bool
    {
        $disk = Storage::disk($row->preview_file_storage_type === 's3' && config('filesystems.storage_default') === 's3' ? 's3' : 'public');
        $path = self::PREVIEW_DIRECTORY.$row->preview_file;

        if (! $disk->exists($path)) {
            return false;
        }

        if (! $isDryRun) {
            $productService->updatePreviewFileInfo(id: (int) $row->getKey(), size: (int) $disk->size($path), mimeType: (string) $disk->mimeType($path));
        }

        return true;
    }
}
