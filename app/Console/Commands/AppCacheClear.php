<?php

namespace App\Console\Commands;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Illuminate\Console\Command;

class AppCacheClear extends Command
{
    protected $signature = 'appcache:clear
        {group? : One of the cache groups}
        {--warm : Rebuild the hot storefront entries right after clearing}';

    protected $description = 'Clear one AppCache group, or every group, without flushing the whole cache';

    public function handle(): int
    {
        $group = $this->argument('group');

        if ($group !== null && ! in_array($group, CacheGroup::ALL, true)) {
            $this->error("Unknown group [{$group}]. Valid groups: ".implode(', ', CacheGroup::ALL).'.');

            return self::FAILURE;
        }

        if ($group === null) {
            AppCache::forgetAll();
            AppCache::forgetLatest(...CacheGroup::ALL);
            $this->info('Cleared all AppCache groups: '.implode(', ', CacheGroup::ALL).'.');
        } else {
            AppCache::forgetGroup($group, ...(CacheGroup::SCOPED_FAMILIES_CLEARED_WITH[$group] ?? []));
            AppCache::forgetLatest($group, ...(CacheGroup::SCOPED_FAMILIES_CLEARED_WITH[$group] ?? []));
            $this->info("Cleared AppCache group [{$group}].");
        }

        if (! $this->option('warm')) {
            return self::SUCCESS;
        }

        return $this->call('appcache:warm', ['--force' => true]);
    }
}
