<?php

namespace App\Console\Commands;

use App\Services\New\OrderDetailService;
use App\Services\New\ProductRetailService;
use App\Services\New\StorageService;
use App\Utils\DigitalFileStorage;
use Illuminate\Console\Command;

class MoveDigitalFilesToPrivateStorage extends Command
{
    protected $signature = 'digital-files:move-to-private {--chunk=500 : Order lines per batch} {--dry-run : Report what would move without writing}';

    protected $description = 'Move digital product files from the public disk (or public S3 objects) to private storage and record the new storage on every row; safe to run again';

    public function handle(ProductRetailService $productRetailService, StorageService $storageService, OrderDetailService $orderDetailService): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $chunkSize = max(1, (int) $this->option('chunk'));
        $hasFailure = false;

        foreach (DigitalFileStorage::sourceTypesToMove() as $sourceType) {
            $hasFailure = ! $this->moveFiles(sourceType: $sourceType, isDryRun: $isDryRun) || $hasFailure;

            if ($isDryRun) {
                continue;
            }

            $privateType = DigitalFileStorage::privateTypeFor(type: $sourceType);
            $products = $productRetailService->markDigitalFilesPrivate(publicType: $sourceType, privateType: $privateType);
            $storages = $storageService->markDigitalFilesPrivate(publicType: $sourceType, privateType: $privateType);
            $snapshots = $orderDetailService->markDigitalSnapshotsPrivate(publicType: $sourceType, privateType: $privateType, chunkSize: $chunkSize);

            $this->info("[{$sourceType}] Rows now on {$privateType}: products {$products}, variation and after-sell files {$storages}, order snapshots {$snapshots}.");
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }

    private function moveFiles(string $sourceType, bool $isDryRun): bool
    {
        $files = DigitalFileStorage::publicFiles(sourceType: $sourceType);

        if ($isDryRun) {
            $this->info("[{$sourceType}] Would move ".count($files).' digital files to private storage.');

            return true;
        }

        $outcomes = [];

        foreach ($files as $path) {
            $outcome = DigitalFileStorage::moveToPrivate(path: $path, sourceType: $sourceType);
            $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;

            if ($outcome === DigitalFileStorage::MOVE_FAILED) {
                $this->error("[{$sourceType}] Kept {$path} on the public disk: the private copy could not be verified.");
            }
        }

        $moved = $outcomes[DigitalFileStorage::MOVE_MOVED] ?? 0;
        $failed = $outcomes[DigitalFileStorage::MOVE_FAILED] ?? 0;
        $this->info("[{$sourceType}] Moved {$moved} digital files to private storage, {$failed} kept for a retry.");

        return $failed === 0;
    }
}
