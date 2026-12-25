<?php

namespace App\Http\Controllers;

use App\Contracts\AdvancedSearchLiveSource;
use App\Enums\BusinessModule;
use App\Http\Requests\Shared\AdvancedSearch\RecentRequest;
use App\Http\Requests\Shared\AdvancedSearch\SearchRequest;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\BusinessSettingService;
use App\Services\New\RecentSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

abstract class BaseAdvancedSearchController extends Controller
{
    protected const PRODUCT_SOURCE_TYPE = AdvancedSearchService::PRODUCT_SOURCE_TYPE;

    private const RECENT_SEARCH_LIMIT = 10;

    private const MODEL_RESULT_PRIORITY = 3;

    private const MENU_RESULT_PRIORITY = 1;

    private const PAGE_RESULT_PRIORITY = 2;

    private const PLACEHOLDER_IMAGE_TYPE = 'backend-basic';

    private const LIVE_SOURCE_KEYWORD_PATTERN = '/\p{N}/u';

    private const CANDIDATES_PER_RESULT = 2;

    private const RESULT_VIEW = 'layouts.back-end.partials.advanced-search._result';

    private const REFERENCE_ATTRIBUTE_PREFIX = '#';

    private const SUBTITLE_SEPARATOR = ' · ';

    private const FIRST_RESULT_PAGE = 1;

    private const ALL_ROWS = 'all';

    protected AdvancedSearchService $advancedSearchService;

    public function __construct(
        protected readonly RecentSearchService $recentSearchService,
        AdvancedSearchService $advancedSearchService,
        protected readonly AdvancedSearchRecordService $advancedSearchRecordService,
        protected readonly BusinessModuleManager $businessModuleManager,
        protected readonly BusinessSettingService $businessSettingService,
    ) {
        $this->advancedSearchService = $advancedSearchService->forPanel(panel: $this->panel());
    }

    abstract protected function panel(): string;

    abstract protected function searcherId(): ?int;

    abstract protected function searcherType(): string;

    abstract protected function recentSearchRouteName(): string;

    abstract protected function resolveSource(array $source): ?array;

    abstract protected function canSeeEntry(array $entry): bool;

    abstract protected function hasPermissionGroups(array $permissionGroups): bool;

    abstract protected function isAllowedUri(string $uri): bool;

    abstract protected function recordSellerId(): ?int;

    public function getSearch(SearchRequest $request): JsonResponse
    {
        $keyword = $request->searchKeyword();
        $businessModule = $request->resolvedBusinessModule(manager: $this->businessModuleManager);

        if ($keyword === '') {
            return $this->getRecentSearchResponse(businessModule: $businessModule);
        }

        $scope = $this->advancedSearchService->resolveKeywordScope(keyword: $keyword, moduleNames: $this->getModuleNames());
        $scopedModule = in_array($scope['business_module'], $this->getActiveBusinessModules(), true) ? $scope['business_module'] : null;
        $term = $scopedModule === null ? mb_strtolower($keyword) : $scope['keyword'];
        $currentModule = $scopedModule ?? $businessModule;
        $type = $request->resultType();
        $limit = AdvancedSearchService::GROUP_LIMIT * $request->resultPage();
        $isNavigationType = in_array($type, [AdvancedSearchService::TYPE_MENU, AdvancedSearchService::TYPE_PAGE], true);
        $isRecordSearch = mb_strlen($term) >= AdvancedSearchService::RECORD_MIN_KEYWORD_LENGTH;
        $isPageSearch = $isRecordSearch && in_array($type, [null, AdvancedSearchService::TYPE_PAGE], true);
        $sources = $isRecordSearch && ! $isNavigationType
            ? array_values(array_filter(
                $this->getSearchableSources(currentModule: $currentModule, scopedModule: $scopedModule),
                fn (array $entry): bool => $type === null || $entry['type'] === $type,
            ))
            : [];
        $candidates = $isPageSearch || $sources !== [] ? $this->getRecordCandidates(term: $term, sources: $sources, isPageSearch: $isPageSearch, limit: $limit) : [];

        $groups = [];

        if ($type === null || $isNavigationType) {
            $groups = $this->getNavigationGroups(term: $term, currentModule: $currentModule, scopedModule: $scopedModule, type: $type, limit: $limit, pageRecords: $candidates[$this->advancedSearchService->getPageRecordType()] ?? []);
        }

        if ($sources !== []) {
            $groups = [...$groups, ...$this->getRecordGroups(term: $term, sources: $sources, candidates: $candidates, limit: $limit)];
        }

        return $this->renderResult(keyword: $keyword, highlightTerm: $term, groups: $groups, isRecent: false, activeType: $type, page: $request->resultPage());
    }

    public function recentSearch(RecentRequest $request): RedirectResponse
    {
        $routeUri = ltrim((string) $request->validated('routeUri'), '/');
        $businessModule = (string) $request->validated('business_module');
        $title = (string) $request->validated('routeName');
        $type = (string) $request->validated('type');
        $keyword = $request->searchKeyword();
        $targetUrl = $keyword === '' ? url($routeUri) : $this->appendKeyword(url: url($routeUri), keyword: urlencode($keyword));

        $this->recentSearchService->saveRecent(
            owner: ['user_id' => $this->searcherId(), 'user_type' => $this->searcherType(), 'business_module' => $businessModule],
            routeUri: $routeUri,
            data: [
                'title' => $title,
                'keyword' => $keyword === '' ? null : $keyword,
                'response' => json_encode([
                    'page_title' => $title,
                    'page_title_value' => $title,
                    'uri' => $routeUri,
                    'type' => $type,
                    'priority' => $this->getResultPriority(type: $type),
                    'image' => $request->validated('image'),
                    'business_module' => $businessModule,
                ]),
                'route_full_url' => $targetUrl,
            ],
            limit: self::RECENT_SEARCH_LIMIT,
        );

        return redirect($targetUrl);
    }

    protected function getAdditionalProductMatches(array $source, array $candidates, int $limit): array
    {
        return [];
    }

    protected function additionalRecordTypes(): array
    {
        return [];
    }

    protected function getSourceRows(array $source, ?string $keyword, int|string $limit, array $filters = []): iterable
    {
        return app($source['service'])->getList(...[
            'searchValue' => $keyword,
            'dataLimit' => $limit,
            'page' => self::FIRST_RESULT_PAGE,
            'relations' => $source['relations'] ?? [],
            'filters' => [...$source['filters'], ...$filters],
            ...($source['arguments'] ?? []),
        ]);
    }

    private function getLiveSourceRows(array $source, string $keyword, int $limit): iterable
    {
        $service = app($source['service']);

        if (! $service instanceof AdvancedSearchLiveSource) {
            return [];
        }

        return $service->getKeywordMatches(keyword: $keyword, limit: $limit, relations: $source['relations'] ?? [], filters: $source['filters']);
    }

    protected function mapSourceRows(string $type, array $source, iterable $rows, string $keyword = ''): array
    {
        $items = [];

        foreach ($rows as $row) {
            $title = trim(implode(' ', array_map(fn (string $attribute): string => $this->readRowAttribute(row: $row, attribute: $attribute), $source['title'])));

            if ($title === '') {
                $title = (string) collect($source['title_fallback'] ?? [])
                    ->map(fn (string $attribute): string => $this->readRowAttribute(row: $row, attribute: $attribute))
                    ->first(fn (string $value): bool => $value !== '', '');
            }

            $rowRoute = $this->getRowRoute(source: $source, row: $row);
            $parameters = $this->getRouteParameters(rowRoute: $rowRoute, row: $row);

            if ($parameters === null) {
                continue;
            }

            if (isset($rowRoute['keyword_parameter']) && $keyword !== '') {
                $parameters[$rowRoute['keyword_parameter']] = $keyword;
            }

            $items[] = [
                'record_id' => (int) data_get($row, 'id'),
                'page_title' => $title,
                'page_title_value' => $title,
                'uri' => ltrim(route($rowRoute['route'], $parameters, false), '/'),
                'type' => $type,
                'image' => $this->getRowImage(source: $source, row: $row),
                'business_module' => $source['business_module'],
                'subtitle' => implode(self::SUBTITLE_SEPARATOR, array_filter(array_map(
                    fn (string $attribute): string => $this->readRowAttribute(row: $row, attribute: $attribute),
                    (array) ($source['subtitle'] ?? []),
                ), fn (string $value): bool => $value !== '')),
            ];
        }

        return $items;
    }

    private function getRowRoute(array $source, object $row): array
    {
        foreach ((array) ($source['row_routes'] ?? []) as $rowRoute) {
            if ($this->isMatchingRow(row: $row, conditions: (array) $rowRoute['when'])) {
                return [
                    'route' => $rowRoute['route'],
                    'route_parameters' => $rowRoute['route_parameters'] ?? [],
                    'route_parameter_values' => $rowRoute['route_parameter_values'] ?? [],
                    'route_parameter_constants' => $rowRoute['route_parameter_constants'] ?? [],
                    'keyword_parameter' => $rowRoute['keyword_parameter'] ?? null,
                ];
            }
        }

        return [
            'route' => $source['route'],
            'route_parameters' => $source['route_parameters'],
            'route_parameter_values' => $source['route_parameter_values'] ?? [],
            'route_parameter_constants' => $source['route_parameter_constants'] ?? [],
            'keyword_parameter' => $source['keyword_parameter'] ?? null,
        ];
    }

    private function isMatchingRow(object $row, array $conditions): bool
    {
        foreach ($conditions as $attribute => $expected) {
            if ((string) data_get($row, $attribute) !== (string) $expected) {
                return false;
            }
        }

        return true;
    }

    private function getRouteParameters(array $rowRoute, object $row): ?array
    {
        $parameters = [];

        foreach ($rowRoute['route_parameters'] as $parameter => $attribute) {
            $value = data_get($row, $attribute);
            $parameters[$parameter] = $rowRoute['route_parameter_values'][$parameter][$value] ?? $value;
        }

        if (in_array(null, $parameters, true)) {
            return null;
        }

        return [...$parameters, ...$rowRoute['route_parameter_constants']];
    }

    private function readRowAttribute(object $row, string $attribute): string
    {
        $isReference = str_starts_with($attribute, self::REFERENCE_ATTRIBUTE_PREFIX);
        $value = trim((string) data_get($row, $isReference ? substr($attribute, strlen(self::REFERENCE_ATTRIBUTE_PREFIX)) : $attribute));

        return $isReference && $value !== '' ? self::REFERENCE_ATTRIBUTE_PREFIX.$value : $value;
    }

    protected function recordScanRowLimit(): ?int
    {
        return null;
    }

    protected function getActiveBusinessModules(): array
    {
        return array_keys($this->businessModuleManager->availableInPanel());
    }

    private function getModuleNames(): array
    {
        $names = [];

        foreach ($this->businessModuleManager->permittedBusinessModules() as $key => $module) {
            $names[$key] = array_unique([$key, $module->label]);
        }

        return $names;
    }

    private function getModuleLabels(): array
    {
        $labels = [];

        foreach ($this->businessModuleManager->availableInPanel() as $key => $module) {
            $labels[$key] = (string) $module->label;
        }

        return $labels;
    }

    private function getNavigationGroups(string $term, string $currentModule, ?string $scopedModule, ?string $type, int $limit, array $pageRecords): array
    {
        $activeModules = $this->getActiveBusinessModules();
        $moduleLabels = $this->getModuleLabels();
        $navigation = $this->advancedSearchService->getNavigation(searcherId: $this->searcherId());
        $pageEntries = $pageRecords === [] ? [] : $this->advancedSearchService->getPageEntries(
            records: $pageRecords,
            navigation: $navigation,
            pageTitles: $this->advancedSearchRecordService->getPageTitles(
                recordType: $this->advancedSearchService->getPageRecordType(),
                uris: $this->advancedSearchService->getUncoveredPageUris(records: array_filter($pageRecords, fn (array $record): bool => ! $record['is_page_title']), navigation: $navigation),
            ),
        );
        $entries = array_filter(
            [...$navigation, ...$pageEntries],
            fn (array $entry): bool => ($type === null || $entry['type'] === $type)
                && ($entry['owner_business_module'] === null || in_array($entry['owner_business_module'], $activeModules, true))
                && ($scopedModule === null || $entry['owner_business_module'] === null || $entry['owner_business_module'] === $scopedModule),
        );

        $groups = [AdvancedSearchService::TYPE_MENU => [], AdvancedSearchService::TYPE_PAGE => []];
        $shownKeys = [];

        foreach ($this->advancedSearchService->rankNavigation(entries: $entries, keyword: $term, businessModule: $currentModule, moduleLabels: $moduleLabels) as $entry) {
            $shownKey = $entry['type'] === AdvancedSearchService::TYPE_MENU ? $entry['type'].'|'.$entry['uri'] : $entry['type'].'|'.$entry['uri'].'|'.mb_strtolower($entry['english_title']);

            if (isset($shownKeys[$shownKey]) || count($groups[$entry['type']]) > $limit || ! $this->advancedSearchService->isPanelUri(uri: $entry['uri']) || ! $this->canSeeEntry(entry: $entry)) {
                continue;
            }

            $shownKeys[$shownKey] = true;
            $groups[$entry['type']][] = $this->makeNavigationItem(entry: $entry, moduleLabels: $moduleLabels);
        }

        return array_filter([
            AdvancedSearchService::TYPE_MENU => ['label' => translate('Menu'), 'items' => $groups[AdvancedSearchService::TYPE_MENU]],
            AdvancedSearchService::TYPE_PAGE => ['label' => translate('Page'), 'items' => $groups[AdvancedSearchService::TYPE_PAGE]],
        ], fn (array $group): bool => $group['items'] !== []);
    }

    private function makeNavigationItem(array $entry, array $moduleLabels): array
    {
        $ownerLabel = $entry['owner_business_module'] === null ? null : ($moduleLabels[$entry['owner_business_module']] ?? null);
        $displayTitle = implode(AdvancedSearchService::MENU_TITLE_SEPARATOR, array_filter([$ownerLabel, $entry['parent_title'], $entry['title']]));

        return [
            'page_title' => trim($entry['english_parent_title'].' '.$entry['english_title']),
            'page_title_value' => $displayTitle,
            'uri' => $entry['uri'],
            'type' => $entry['type'],
            'image' => null,
            'business_module' => $entry['owner_business_module'] ?? $entry['business_module'],
        ];
    }

    private function getRecordGroups(string $term, array $sources, array $candidates, int $limit): array
    {
        $isLiveSearchable = preg_match(self::LIVE_SOURCE_KEYWORD_PATTERN, $term) === 1;
        $groups = [];
        $groupRanks = [];

        foreach ($sources as ['type' => $sourceType, 'source' => $source]) {
            $definition = $this->advancedSearchService->getRecordDefinition(modelClass: (string) ($source['model'] ?? ''));

            if ($definition === null) {
                $items = $isLiveSearchable
                    ? $this->mapSourceRows(type: $sourceType, source: $source, rows: $this->getLiveSourceRows(source: $source, keyword: $term, limit: $limit + 1), keyword: $term)
                    : [];
            } else {
                $items = $this->getIndexedItems(type: $sourceType, source: $source, candidates: $this->advancedSearchService->getSourceCandidateIds(candidates: $candidates[$definition['type']] ?? [], source: $source), limit: $limit, keyword: $term);
                $groupRanks[$sourceType] = min($groupRanks[$sourceType] ?? AdvancedSearchRecordService::LOWEST_TITLE_RANK, $this->getBestTitleRank(candidates: $candidates[$definition['type']] ?? [], items: $items));
            }

            if ($sourceType === self::PRODUCT_SOURCE_TYPE) {
                $items = [...$items, ...$this->getAdditionalProductMatches(source: $source, candidates: $candidates, limit: $limit + 1 - count($items))];
            }

            $items = array_map(fn (array $item): array => $this->labelModuleItem(item: $item), $items);
            $groups[$sourceType] ??= ['label' => $source['label'], 'items' => []];
            $groups[$sourceType]['items'] = $this->uniqueItems(items: [...$groups[$sourceType]['items'], ...$items]);
        }

        $groups = array_filter($groups, fn (array $group): bool => $group['items'] !== []);
        $positions = array_flip(array_keys($groups));

        uksort($groups, fn (string $first, string $second): int => [$groupRanks[$first] ?? AdvancedSearchRecordService::LOWEST_TITLE_RANK, $positions[$first]] <=> [$groupRanks[$second] ?? AdvancedSearchRecordService::LOWEST_TITLE_RANK, $positions[$second]]);

        return $groups;
    }

    private function getBestTitleRank(array $candidates, array $items): int
    {
        $shownIds = array_flip(array_map(fn (array $item): int => (int) $item['record_id'], $items));
        $ranks = array_map(fn (array $record): int => $record['title_rank'], array_filter($candidates, fn (array $record): bool => isset($shownIds[$record['record_id']])));

        return $ranks === [] ? AdvancedSearchRecordService::LOWEST_TITLE_RANK : min($ranks);
    }

    private function uniqueItems(array $items): array
    {
        $unique = [];

        foreach ($items as $item) {
            $unique[$item['uri'].'|'.$item['page_title_value']] ??= $item;
        }

        return array_values($unique);
    }

    private function getSearchableSources(string $currentModule, ?string $scopedModule): array
    {
        $sources = $this->advancedSearchService->getRecordSources(currentModule: $currentModule, scopedModule: $scopedModule, activeModules: $this->getActiveBusinessModules());

        return array_values(array_filter(array_map(function (array $entry): ?array {
            $resolvedSource = $this->resolveSource(source: $entry['source']);

            return $resolvedSource === null || ! $this->hasPermissionGroups(permissionGroups: $resolvedSource['route_permissions'] ?? [])
                ? null
                : [...$entry, 'source' => $resolvedSource];
        }, $sources)));
    }

    private function getRecordCandidates(string $term, array $sources, bool $isPageSearch, int $limit): array
    {
        $pageRecordTypes = $isPageSearch ? [$this->advancedSearchService->getPageRecordType()] : [];
        $recordTypes = [...$pageRecordTypes, ...($sources === [] ? [] : $this->additionalRecordTypes())];
        $unownedRecordTypes = $pageRecordTypes;
        $sharedRecordTypes = [];

        foreach ($sources as ['source' => $source]) {
            $definition = $this->advancedSearchService->getRecordDefinition(modelClass: (string) ($source['model'] ?? ''));

            if ($definition !== null) {
                $recordTypes[] = $definition['type'];

                if (! isset($definition['seller'])) {
                    $unownedRecordTypes[] = $definition['type'];
                }

                if (! empty($definition['has_shared_rows'])) {
                    $sharedRecordTypes[] = $definition['type'];
                }
            }
        }

        $candidates = [];

        foreach ($this->advancedSearchRecordService->getMatchingRecords(
            keyword: $term,
            recordTypes: array_values(array_unique($recordTypes)),
            sellerId: $this->recordSellerId(),
            unownedRecordTypes: array_values(array_unique($unownedRecordTypes)),
            limitPerType: max(AdvancedSearchRecordService::CANDIDATE_LIMIT_PER_TYPE, ($limit + 1) * self::CANDIDATES_PER_RESULT),
            isTokenIndexReady: $this->advancedSearchRecordService->isCurrentIndexVersion(
                storedVersion: $this->businessSettingService->getValueByType(type: BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION),
            ),
            sharedRecordTypes: array_values(array_unique($sharedRecordTypes)),
            vendorScanRowLimit: $this->recordScanRowLimit(),
        ) as $record) {
            $candidates[$record['record_type']][] = $record;
        }

        return $candidates;
    }

    private function getIndexedItems(string $type, array $source, array $candidates, int $limit, string $keyword): array
    {
        $ids = array_values(array_unique($candidates));

        if ($ids === []) {
            return [];
        }

        $order = array_flip($ids);
        $rows = collect($this->getSourceRows(source: $source, keyword: null, limit: self::ALL_ROWS, filters: ['id' => $ids]))
            ->sortBy(fn (object $row): int => $order[(int) $row->id] ?? PHP_INT_MAX)
            ->take($limit + 1)
            ->values();

        return $this->mapSourceRows(type: $type, source: $source, rows: $rows, keyword: $keyword);
    }

    private function labelModuleItem(array $item): array
    {
        $label = $item['business_module'] === BusinessModule::COMMON ? null : $this->businessModuleManager->get($item['business_module'])?->label;

        return $label === null ? $item : [...$item, 'page_title_value' => $label.AdvancedSearchService::MENU_TITLE_SEPARATOR.$item['page_title_value']];
    }

    private function getRowImage(array $source, object $row): string
    {
        if ($source['image'] === null) {
            return getStorageImages(path: '', type: self::PLACEHOLDER_IMAGE_TYPE);
        }

        return getStorageImages(path: data_get($row, $source['image']), type: $source['image_type']);
    }

    private function getRecentSearchResponse(string $businessModule): JsonResponse
    {
        $recentSearches = $this->recentSearchService->getList(
            dataLimit: self::RECENT_SEARCH_LIMIT,
            filters: [
                'user_id' => $this->searcherId(),
                'user_type' => $this->searcherType(),
                'business_module' => [...$this->getActiveBusinessModules(), BusinessModule::COMMON],
            ],
            sortBy: RecentSearchService::SORT_NEWEST,
        );

        $navigation = $this->advancedSearchService->getNavigation(searcherId: $this->searcherId());
        $groups = [];

        foreach (collect($this->recentSearchService->groupResultsByType($recentSearches))->flatten(depth: 1)->unique('uri') as $item) {
            if (! $this->isVisibleRecentItem(item: $item, navigation: $navigation, fallbackBusinessModule: $businessModule)) {
                continue;
            }

            $type = (string) $item['type'];
            $groups[$type] ??= ['label' => $this->getGroupLabel(type: $type, businessModule: (string) ($item['business_module'] ?? $businessModule)), 'items' => []];
            $groups[$type]['items'][] = $this->labelRecentItem(item: $item);
        }

        return $this->renderResult(keyword: '', highlightTerm: '', groups: $groups, isRecent: $groups !== [], activeType: null, page: 1);
    }

    private function getGroupLabel(string $type, string $businessModule): string
    {
        return match ($type) {
            AdvancedSearchService::TYPE_MENU => translate('Menu'),
            AdvancedSearchService::TYPE_PAGE => translate('Page'),
            default => (string) ($this->findSource(type: $type, businessModule: $businessModule)['label'] ?? ''),
        };
    }

    private function findSource(string $type, string $businessModule): ?array
    {
        $sources = $this->advancedSearchService->getSources();

        return $sources[$businessModule][$type] ?? $sources[BusinessModule::COMMON][$type] ?? null;
    }

    private function isVisibleRecentItem(array $item, array $navigation, string $fallbackBusinessModule): bool
    {
        $type = (string) ($item['type'] ?? '');
        $uri = (string) ($item['uri'] ?? '');
        $owner = (string) ($item['business_module'] ?? $fallbackBusinessModule);

        if ($owner !== BusinessModule::COMMON && ! in_array($owner, $this->getActiveBusinessModules(), true)) {
            return false;
        }

        if (in_array($type, [AdvancedSearchService::TYPE_MENU, AdvancedSearchService::TYPE_PAGE], true)) {
            $entry = $this->advancedSearchService->findNavigationEntry(navigation: $navigation, uri: $uri, businessModule: $owner);

            if ($entry === null || ! $this->canSeeEntry(entry: $entry)) {
                return false;
            }
        } else {
            $source = $this->findSource(type: $type, businessModule: $owner);

            if ($source === null || $this->resolveSource(source: $source) === null) {
                return false;
            }
        }

        return $this->advancedSearchService->isReachable(uri: $uri) && $this->isAllowedUri(uri: $uri);
    }

    private function labelRecentItem(array $item): array
    {
        $owner = (string) ($item['business_module'] ?? BusinessModule::COMMON);
        $label = $owner === BusinessModule::COMMON ? null : $this->businessModuleManager->get($owner)?->label;
        $title = (string) ($item['page_title_value'] ?? '');

        if ($label === null || str_starts_with($title, $label.AdvancedSearchService::MENU_TITLE_SEPARATOR)) {
            return $item;
        }

        return [...$item, 'page_title_value' => $label.AdvancedSearchService::MENU_TITLE_SEPARATOR.$title];
    }

    private function renderResult(string $keyword, string $highlightTerm, array $groups, bool $isRecent, ?string $activeType, int $page): JsonResponse
    {
        $limit = AdvancedSearchService::GROUP_LIMIT * ($activeType === null ? 1 : $page);
        $result = [];
        $displayGroups = [];

        foreach ($groups as $type => $group) {
            $items = array_slice($group['items'], 0, $limit);

            $result[$type] = array_map(fn (array $item): array => [
                'type' => $item['type'],
                'uri' => $item['uri'],
                'page_title' => $item['page_title'] ?? $item['page_title_value'],
                'page_title_value' => $item['page_title_value'],
                'business_module' => $item['business_module'] ?? BusinessModule::COMMON,
            ], $items);

            $displayGroups[] = [
                'type' => (string) $type,
                'label' => $group['label'],
                'has_more' => count($group['items']) > $limit,
                'count' => count($items).(count($group['items']) > $limit ? '+' : ''),
                'next_page' => $activeType === null ? 2 : $page + 1,
                'items' => array_map(fn (array $item): array => $this->prepareItemForDisplay(item: $item, keyword: $keyword, highlightTerm: $highlightTerm), $items),
            ];
        }

        return response()->json([
            'keyword' => $keyword,
            'result' => $result,
            'htmlView' => view(self::RESULT_VIEW, [
                'groups' => $displayGroups,
                'keyword' => $keyword,
                'recent' => $isRecent,
                'activeType' => $activeType,
                'recentSearchUrl' => route($this->recentSearchRouteName()),
            ])->render(),
        ]);
    }

    private function prepareItemForDisplay(array $item, string $keyword, string $highlightTerm): array
    {
        $title = ucfirst((string) ($item['page_title_value'] ?? ''));
        $uri = (string) ($item['uri'] ?? '');

        return [
            'title' => $title,
            'title_segments' => $this->advancedSearchService->getHighlightSegments(text: $title, keyword: $highlightTerm),
            'uri' => $uri,
            'subtitle' => ($item['subtitle'] ?? '') !== '' ? (string) $item['subtitle'] : $uri,
            'url' => url($uri),
            'search_keyword' => $keyword === '' ? (string) ($item['search_keyword'] ?? '') : $keyword,
            'business_module' => (string) ($item['business_module'] ?? BusinessModule::COMMON),
            'type' => (string) ($item['type'] ?? ''),
            'image' => $item['image'] ?? null,
        ];
    }

    private function getResultPriority(string $type): int
    {
        return match ($type) {
            AdvancedSearchService::TYPE_MENU => self::MENU_RESULT_PRIORITY,
            AdvancedSearchService::TYPE_PAGE => self::PAGE_RESULT_PRIORITY,
            default => self::MODEL_RESULT_PRIORITY,
        };
    }

    private function appendKeyword(string $url, string $keyword): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').'keyword='.$keyword;
    }
}
