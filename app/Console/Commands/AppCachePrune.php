<?php

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Cache\FileStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class AppCachePrune extends Command
{
    private const EXPIRY_HEADER_LENGTH = 10;

    protected $signature = 'appcache:prune';

    protected $description = 'Delete expired entries the file cache store never reads again';

    public function handle(): int
    {
        $store = Cache::getStore();

        if (! $store instanceof FileStore) {
            $this->info('The '.config('cache.default').' cache store expires entries itself; nothing to prune.');

            return self::SUCCESS;
        }

        if (! is_dir($store->getDirectory())) {
            $this->info('The file cache directory does not exist; nothing to prune.');

            return self::SUCCESS;
        }

        $now = now()->getTimestamp();
        $deleted = 0;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($store->getDirectory(), FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->isLink()) {
                continue;
            }

            $expiry = @file_get_contents($file->getPathname(), false, null, 0, self::EXPIRY_HEADER_LENGTH);
            $isExpired = is_string($expiry) && strlen($expiry) === self::EXPIRY_HEADER_LENGTH && ctype_digit($expiry) && (int) $expiry <= $now;

            if ($isExpired && $store->getFilesystem()->delete($file->getPathname())) {
                $deleted++;
            }
        }

        $this->info("Deleted {$deleted} expired cache entries.");

        return self::SUCCESS;
    }
}
