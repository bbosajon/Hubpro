<?php

namespace App\Console\Commands;

use App\Services\Cache\AppCache;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\AdvancedSearch\PageScanner;
use App\Services\New\AdvancedSearch\RecordIndexer;
use App\Services\New\BusinessSettingService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class RebuildAdvancedSearchRecords extends Command
{
    protected $signature = 'advanced-search:rebuild {type? : Rebuild one record type only, e.g. products or admin_pages} {--missing : Only record types that have no rows yet} {--pages : Only the admin and vendor page index} {--chunk=500 : Rows per batch}';

    protected $description = 'Rebuild the advanced search index from every searchable admin and vendor source and page';

    private const SOURCE_LOCALE = 'en';

    private const MEMORY_LIMIT = '512M';

    private const UNLIMITED_MEMORY = -1;

    public const FULL_REBUILD_LOCK_KEY = 'advanced-search:full-rebuild';

    private const FULL_REBUILD_LOCK_SECONDS = 21600;

    public function handle(
        AdvancedSearchService $advancedSearchService,
        AdvancedSearchRecordService $advancedSearchRecordService,
        RecordIndexer $recordIndexer,
        BusinessSettingService $businessSettingService,
    ): int {
        set_time_limit(0);
        $this->raiseMemoryLimit();

        $requestedType = $this->argument('type');
        $chunk = max(1, (int) $this->option('chunk'));
        $definitions = $advancedSearchService->getRecordDefinitionsOfEveryPanel();
        $servicesByModel = $advancedSearchService->getRecordServicesOfEveryPanel();
        $pageRecordTypes = array_map(fn (string $panel): string => $advancedSearchService->forPanel(panel: $panel)->getPageRecordType(), AdvancedSearchService::PANELS);

        if ($requestedType !== null && ! in_array($requestedType, [...array_column($definitions, 'type'), ...$pageRecordTypes], true)) {
            $this->components->error('Unknown record type: '.$requestedType);

            return self::FAILURE;
        }

        $isMissingOnly = (bool) $this->option('missing');
        $isFullRebuild = $requestedType === null && ! $this->option('pages') && ! $isMissingOnly;

        $rebuild = function () use ($advancedSearchService, $advancedSearchRecordService, $recordIndexer, $businessSettingService, $definitions, $servicesByModel, $requestedType, $chunk, $isMissingOnly, $isFullRebuild): bool {
            $isIndexUpgrade = $isFullRebuild && ! $advancedSearchRecordService->isCurrentIndexVersion(
                storedVersion: $businessSettingService->getValueByType(type: BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION),
            );
            $this->rebuildModelRecords(
                definitions: $definitions,
                servicesByModel: $servicesByModel,
                requestedType: $requestedType,
                chunk: $chunk,
                isMissingOnly: $isMissingOnly,
                recordService: $advancedSearchRecordService,
                recordIndexer: $recordIndexer,
            );
            $this->rebuildPageRecords(advancedSearchService: $advancedSearchService, recordService: $advancedSearchRecordService, requestedType: $requestedType, isMissingOnly: $isMissingOnly);

            if ($isIndexUpgrade && $advancedSearchRecordService->optimizeFulltextIndex()) {
                $this->components->info('Optimized the advanced search FULLTEXT index after the index upgrade.');
            }

            if ($isFullRebuild) {
                $businessSettingService->updateOrInsert(
                    params: ['type' => BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION],
                    data: ['value' => AdvancedSearchRecordService::INDEX_VERSION],
                );
            }

            return true;
        };

        if (! $isFullRebuild) {
            $rebuild();

            return self::SUCCESS;
        }

        if (AppCache::lock(key: self::FULL_REBUILD_LOCK_KEY, seconds: self::FULL_REBUILD_LOCK_SECONDS, callback: $rebuild) !== true) {
            $this->components->error('A full advanced search rebuild is already running.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function rebuildModelRecords(
        array $definitions,
        array $servicesByModel,
        ?string $requestedType,
        int $chunk,
        bool $isMissingOnly,
        AdvancedSearchRecordService $recordService,
        RecordIndexer $recordIndexer,
    ): void {
        foreach ($definitions as $modelClass => $definition) {
            if ($this->option('pages') || ($requestedType !== null && $definition['type'] !== $requestedType)) {
                continue;
            }

            if ($isMissingOnly && $recordService->exists(params: ['record_type' => $definition['type']])) {
                continue;
            }

            $indexedSince = now()->subSecond();
            $count = 0;

            foreach ($servicesByModel[$modelClass] ?? [] as $serviceClass) {
                app($serviceClass)->eachChunkById(
                    chunkSize: $chunk,
                    callback: function (Collection $models) use ($definition, $recordIndexer, &$count): void {
                        $count += $recordIndexer->indexModels(models: $models, definition: $definition);
                    },
                    relations: (array) ($definition['relations'] ?? []),
                );
            }

            $recordService->deleteStaleRecords(recordType: $definition['type'], indexedSince: $indexedSince);
            $this->components->twoColumnDetail($definition['type'], number_format($count).' rows');
        }
    }

    private function rebuildPageRecords(AdvancedSearchService $advancedSearchService, AdvancedSearchRecordService $recordService, ?string $requestedType, bool $isMissingOnly): void
    {
        foreach (AdvancedSearchService::PANELS as $panel) {
            $panelSearchService = $advancedSearchService->forPanel(panel: $panel);
            $recordType = $panelSearchService->getPageRecordType();

            if (($requestedType !== null && $requestedType !== $recordType)
                || ($isMissingOnly && $recordService->exists(params: ['record_type' => $recordType]))) {
                continue;
            }

            $indexedSince = now()->subSecond();
            $records = $this->makePageRecords(panelSearchService: $panelSearchService, recordService: $recordService, pageScanner: app(PageScanner::class), recordType: $recordType);
            $recordCount = count($records);

            $recordService->upsertRecords(records: $records);
            $recordService->deleteStaleRecords(recordType: $recordType, indexedSince: $indexedSince);
            $this->components->twoColumnDetail($recordType, number_format($recordCount).' rows');

            unset($records, $panelSearchService);
            gc_collect_cycles();
        }
    }

    private function raiseMemoryLimit(): void
    {
        $currentLimit = ini_parse_quantity((string) ini_get('memory_limit'));

        if ($currentLimit !== self::UNLIMITED_MEMORY && $currentLimit < ini_parse_quantity(self::MEMORY_LIMIT)) {
            ini_set('memory_limit', self::MEMORY_LIMIT);
        }
    }

    private function makePageRecords(AdvancedSearchService $panelSearchService, AdvancedSearchRecordService $recordService, PageScanner $pageScanner, string $recordType): array
    {
        $locales = array_values(array_unique([self::SOURCE_LOCALE, ...getActiveLanguageCodes()]));
        $knownUris = array_values(array_unique(array_column($panelSearchService->getNavigation(searcherId: null), 'uri')));
        $scan = $pageScanner->scanPanel(panel: $panelSearchService->getPanel(), knownUris: $knownUris, excludedUris: $panelSearchService->getPageExclusions());
        $records = [];

        foreach ($scan['pages'] as $page) {
            foreach ([null, ...$page['headings']] as $heading) {
                $text = $heading ?? $page['title'];

                if ($text === '') {
                    continue;
                }

                $record = $recordService->makePageRecord(
                    recordType: $recordType,
                    uri: $page['uri'],
                    title: $page['title'],
                    heading: $heading,
                    businessModule: $page['business_module'],
                    searchValues: array_map(fn (string $locale): string => $panelSearchService->getTranslatedText(key: $text, locale: $locale), $locales),
                );
                $records[$record['record_id']] ??= $record;
            }
        }

        return array_values($records);
    }
}
