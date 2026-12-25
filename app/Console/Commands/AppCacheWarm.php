<?php

namespace App\Console\Commands;

use App\Enums\CacheGroup;
use App\Events\AppCacheWarmRequestedEvent;
use App\Services\Cache\AppCache;
use Illuminate\Console\Command;
use Throwable;

class AppCacheWarm extends Command
{
    public const WATCHED_GROUPS = [
        CacheGroup::SETTINGS,
        ...CacheGroup::CATALOG_GROUPS,
        CacheGroup::PRODUCTS,
        CacheGroup::SHOPS,
        CacheGroup::PROMOTIONS,
    ];

    protected $signature = 'appcache:warm
        {--force : Warm even when no watched group changed since the last warm}
        {--group= : Rebuild only the warmers of this cache group, replacing entries that are still cached}';

    protected $description = 'Pre-build the hot storefront AppCache entries so no visitor pays a cold build';

    public function handle(): int
    {
        set_time_limit(0);

        if ($this->option('group') !== null) {
            return $this->refreshGroup(group: (string) $this->option('group'));
        }

        $versions = AppCache::groupVersions(...self::WATCHED_GROUPS);

        if (! $this->option('force') && $versions === AppCache::warmedVersions()) {
            $this->info('No watched AppCache group changed since the last warm; nothing to do.');

            return self::SUCCESS;
        }

        $event = new AppCacheWarmRequestedEvent;
        event($event);

        $failedWarmers = AppCache::warm(fn (): array => $this->runWarmers(warmers: $event->getWarmersStorefrontFirst()));

        if ($failedWarmers !== []) {
            $this->error('Failed warmers: '.implode(', ', $failedWarmers).'. They are retried on the next run.');

            return self::FAILURE;
        }

        AppCache::recordWarmedVersions(versions: $versions);
        $this->info('Warmed '.count($event->warmers).' AppCache warmers.');

        return self::SUCCESS;
    }

    private function refreshGroup(string $group): int
    {
        if (! in_array($group, CacheGroup::ALL, true)) {
            $this->error("Unknown cache group [{$group}].");

            return self::FAILURE;
        }

        $event = new AppCacheWarmRequestedEvent(group: $group);
        event($event);

        $failedWarmers = AppCache::refresh(group: $group, callback: fn (): array => $this->runWarmers(warmers: $event->warmers));

        if ($failedWarmers !== []) {
            $this->error('Failed warmers: '.implode(', ', $failedWarmers).'. They are retried on the next run.');

            return self::FAILURE;
        }

        $this->info('Refreshed '.count($event->warmers)." {$group} AppCache warmers.");

        return self::SUCCESS;
    }

    /** @return array<int, string> */
    private function runWarmers(array $warmers): array
    {
        $failedWarmers = [];

        foreach ($warmers as $name => $warm) {
            $startedAt = microtime(true);

            try {
                $warm();
            } catch (Throwable $exception) {
                report($exception);
                $failedWarmers[] = $name;

                continue;
            }

            $this->line(sprintf('%s %.2fs', $name, microtime(true) - $startedAt));
        }

        return $failedWarmers;
    }
}
