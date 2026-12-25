<?php

namespace App\Services\New\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Traits\AdvancedSearchRecordTrait;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Nwidart\Modules\Facades\Module;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AdvancedSearchService
{
    public const TYPE_MENU = 'menu';

    public const TYPE_PAGE = 'page';

    public const PANEL_ADMIN = 'admin';

    public const PANEL_VENDOR = 'vendor';

    public const PANELS = [self::PANEL_ADMIN, self::PANEL_VENDOR];

    public const CURRENT_USER_ROUTE_PARAMETER = ':current_user_id';

    public const GROUP_LIMIT = 8;

    public const RECORD_MIN_KEYWORD_LENGTH = 2;

    public const MENU_TITLE_SEPARATOR = ' › ';

    public const PRODUCT_SOURCE_TYPE = 'products';

    private const PANEL_URI_PREFIXES = [
        self::PANEL_ADMIN => ['admin/'],
        self::PANEL_VENDOR => ['vendor/', 'vendor-panel/'],
    ];

    private const PAGE_RECORD_TYPES = [
        self::PANEL_ADMIN => 'admin_pages',
        self::PANEL_VENDOR => 'vendor_pages',
    ];

    private const CORE_DEFINITION_PATH = 'resources/advanced-search/%s.php';

    private const MODULE_DEFINITION_PATH = 'Modules/%s/resources/advanced-search/%s.php';

    private const LANGUAGE_FILE_PATH = 'resources/lang/%s/%s.php';

    private const LANGUAGE_FILES = ['new-messages', 'messages'];

    private const BRAND_CASE_PATTERN = '/^\p{Ll}{1,2}\p{Lu}/u';

    private const CLOSEST_ENTRY_MIN_SEGMENTS = 2;

    private const NAVIGATION_CACHE_KEY = 'advanced-search-navigation';

    private const CHILD_RECORD_LINKS_CACHE_KEY = 'advanced-search-child-record-links';

    private const ENGLISH_LOCALE = 'en';

    private const PERMISSION_MIDDLEWARE_PREFIX = 'module:';

    private const ADDON_CHILD_KEYS = ['routes', 'sub_routes'];

    private const ADDON_INFO_FILE = 'Addon/info.php';

    private const MODULE_CONTROLLER_PATTERN = '/^Modules\\\\([^\\\\]+)\\\\/';

    private const SINGULAR_MIN_WORD_LENGTH = 4;

    private const SUBSTRING_MIN_LENGTH = 3;

    private const SCORE_EXACT = 100;

    private const SCORE_PREFIX = 80;

    private const SCORE_EVERY_WORD_START = 60;

    private const SCORE_KEYWORD = 40;

    private const SCORE_SUBSTRING = 20;

    private const SCORE_CURRENT_MODULE = 10;

    private static array $recordDefinitions = [];

    private static array $childRecordLinks = [];

    private static ?array $childRecordLinkMap = null;

    private array $translations = [];

    private string $panel = self::PANEL_ADMIN;

    private array $matchedRoutes = [];

    private ?array $definitions = null;

    public function forPanel(string $panel): self
    {
        $service = clone $this;
        $service->panel = array_key_exists($panel, self::PANEL_URI_PREFIXES) ? $panel : self::PANEL_ADMIN;
        $service->definitions = null;

        return $service;
    }

    public function getPanel(): string
    {
        return $this->panel;
    }

    public function isPanelUri(string $uri): bool
    {
        return Str::startsWith(ltrim($uri, '/'), self::PANEL_URI_PREFIXES[$this->panel]);
    }

    public function getNavigation(?int $searcherId): array
    {
        $entries = [];

        foreach ($this->getDefinitions()['navigation'] as $entry) {
            if (isset($entry['searcher_route'])) {
                if ($searcherId === null) {
                    continue;
                }

                $entry['uri'] = $this->routeUri(routeName: $entry['searcher_route'], parameters: $this->withSearcher(parameters: $entry['route_parameters'], searcherId: $searcherId));
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    public function getSources(): array
    {
        return $this->getDefinitions()['sources'];
    }

    public function getResultTypes(): array
    {
        $types = [self::TYPE_MENU, self::TYPE_PAGE];

        foreach ($this->getSources() as $sources) {
            $types = [...$types, ...array_keys($sources)];
        }

        return array_values(array_unique($types));
    }

    public function getRecordSources(string $currentModule, ?string $scopedModule, array $activeModules): array
    {
        $sourcesByModule = $this->getSources();
        $recordModules = $scopedModule !== null
            ? [$scopedModule]
            : array_values(array_unique([...(in_array($currentModule, $activeModules, true) ? [$currentModule] : []), ...$activeModules]));
        $sources = [];

        foreach ($recordModules as $recordModule) {
            if (isset($sourcesByModule[$recordModule][self::PRODUCT_SOURCE_TYPE])) {
                $sources[] = ['type' => self::PRODUCT_SOURCE_TYPE, 'source' => $sourcesByModule[$recordModule][self::PRODUCT_SOURCE_TYPE]];
            }
        }

        foreach ([...$recordModules, BusinessModule::COMMON] as $recordModule) {
            foreach ($sourcesByModule[$recordModule] ?? [] as $sourceType => $source) {
                if ($sourceType !== self::PRODUCT_SOURCE_TYPE) {
                    $sources[] = ['type' => (string) $sourceType, 'source' => $source];
                }
            }
        }

        return $sources;
    }

    public function getSourceCandidateIds(array $candidates, array $source): array
    {
        $sourceModule = $source['business_module'];

        return array_values(array_map(
            fn (array $record): int => (int) $record['record_id'],
            array_filter($candidates, fn (array $record): bool => $sourceModule === BusinessModule::COMMON
                || in_array($record['business_module'], [$sourceModule, BusinessModule::COMMON], true)),
        ));
    }

    public function getRecordDefinition(string $modelClass): ?array
    {
        if (! array_key_exists($modelClass, self::$recordDefinitions)) {
            self::$recordDefinitions[$modelClass] = class_exists($modelClass) && in_array(AdvancedSearchRecordTrait::class, class_uses_recursive($modelClass), true)
                ? $modelClass::getAdvancedSearchDefinition()
                : null;
        }

        return self::$recordDefinitions[$modelClass];
    }

    public function findRecordDefinition(object $model): ?array
    {
        return $this->getRecordDefinition(modelClass: $model::class);
    }

    public function getRecordDefinitions(): array
    {
        $definitions = [];

        foreach ($this->getSources() as $moduleSources) {
            foreach ($moduleSources as $source) {
                $definition = $this->getRecordDefinition(modelClass: (string) ($source['model'] ?? ''));

                if ($definition !== null) {
                    $definitions[$source['model']] = $definition;
                }
            }
        }

        return $definitions;
    }

    public function getRecordDefinitionsOfEveryPanel(): array
    {
        $definitions = [];

        foreach (self::PANELS as $panel) {
            $definitions = [...$definitions, ...$this->forPanel(panel: $panel)->getRecordDefinitions()];
        }

        return $definitions;
    }

    public function getRecordServicesOfEveryPanel(): array
    {
        $services = [];

        foreach (self::PANELS as $panel) {
            foreach ($this->forPanel(panel: $panel)->getSources() as $moduleSources) {
                foreach ($moduleSources as $source) {
                    if (isset($source['model'])) {
                        $services[$source['model']][$source['service']] = $source['service'];
                    }
                }
            }
        }

        return $services;
    }

    public function getChildRecordLinks(string $parentModelClass): array
    {
        if (! array_key_exists($parentModelClass, self::$childRecordLinks)) {
            $links = [];

            foreach ($this->getChildRecordLinkMap() as $declaredParentClass => $childLinks) {
                if (is_a($parentModelClass, (string) $declaredParentClass, true)) {
                    $links = [...$links, ...$childLinks];
                }
            }

            self::$childRecordLinks[$parentModelClass] = $links;
        }

        return self::$childRecordLinks[$parentModelClass];
    }

    public function getSourceRoutePermissions(array $source): array
    {
        $routeNames = [$source['route'], ...array_column((array) ($source['row_routes'] ?? []), 'route')];
        $permissions = [];

        foreach (array_unique($routeNames) as $routeName) {
            $permissions = [...$permissions, ...$this->getRoutePermissionsByName(routeName: (string) $routeName)];
        }

        return array_values(array_unique($permissions, SORT_REGULAR));
    }

    private function getChildRecordLinkMap(): array
    {
        if (self::$childRecordLinkMap !== null) {
            return self::$childRecordLinkMap;
        }

        $definitionFiles = $this->getEveryPanelDefinitionFiles();

        return self::$childRecordLinkMap = AppCache::remember(
            group: CacheGroup::SETTINGS,
            key: self::CHILD_RECORD_LINKS_CACHE_KEY,
            build: fn (): array => $this->buildChildRecordLinkMap(definitionFiles: $definitionFiles),
            params: ['definitions' => md5(implode('|', array_map(fn (string $path): string => $path.':'.$this->getModifiedTime(path: $path), $definitionFiles)))],
        );
    }

    private function buildChildRecordLinkMap(array $definitionFiles): array
    {
        $map = [];

        foreach ($definitionFiles as $path) {
            $content = $this->loadArrayFile(path: $path);

            foreach ($this->getSourceModelClasses(sources: [...(array) ($content['sources'] ?? []), ...(array) ($content['common_sources'] ?? [])]) as $childModelClass) {
                foreach ((array) ($this->getRecordDefinition(modelClass: $childModelClass)['parents'] ?? []) as $parentModelClass => $link) {
                    $map[(string) $parentModelClass][$childModelClass] = [
                        'foreign_key' => (string) $link['foreign_key'],
                        'columns' => array_values((array) ($link['columns'] ?? [])),
                        'filters' => (array) ($link['filters'] ?? []),
                    ];
                }
            }
        }

        return $map;
    }

    private function getSourceModelClasses(array $sources): array
    {
        $modelClasses = [];

        foreach ($sources as $source) {
            if (! is_array($source)) {
                continue;
            }

            $modelClasses = isset($source['model'])
                ? [...$modelClasses, (string) $source['model']]
                : [...$modelClasses, ...$this->getSourceModelClasses(sources: $source)];
        }

        return array_values(array_unique($modelClasses));
    }

    private function getEveryPanelDefinitionFiles(): array
    {
        $paths = [];

        foreach (self::PANELS as $panel) {
            $paths[] = base_path(sprintf(self::CORE_DEFINITION_PATH, $panel));

            foreach (Module::allEnabled() as $module) {
                $paths[] = base_path(sprintf(self::MODULE_DEFINITION_PATH, $module->getName(), $panel));
            }
        }

        return array_values(array_filter($paths, fn (string $path): bool => is_file($path)));
    }

    public function getPageRecordType(): string
    {
        return self::PAGE_RECORD_TYPES[$this->panel];
    }

    public function getPageExclusions(): array
    {
        return array_values(array_unique([...$this->getDefinitions()['page_exclusions'], ...($this->getDefinitions()['theme_skip_uris'] ?? [])]));
    }

    public function getTranslatedText(string $key, string $locale): string
    {
        $messages = $this->translations[$locale] ??= $this->loadTranslations(locale: $locale);
        $normalizedKey = normalizeTranslationKey($key);
        $text = (string) ($messages[$normalizedKey] ?? $normalizedKey);

        return $locale === self::ENGLISH_LOCALE && preg_match(self::BRAND_CASE_PATTERN, $text) !== 1 ? ucfirst($text) : $text;
    }

    public function getUncoveredPageUris(array $records, array $navigation): array
    {
        $coveredUris = array_flip(array_column($navigation, 'uri'));

        return array_values(array_unique(array_filter(
            array_column($records, 'reference'),
            fn (?string $uri): bool => $uri !== null && ! isset($coveredUris[$uri]),
        )));
    }

    public function getPageEntries(array $records, array $navigation, array $pageTitles): array
    {
        $entries = [];
        $locale = getDefaultLanguage();
        $themeSkipUris = array_flip($this->getDefinitions()['theme_skip_uris'] ?? []);

        foreach ($records as $record) {
            $uri = (string) $record['reference'];
            $title = (string) $record['title'];

            if ($title === '' || isset($themeSkipUris[$uri])) {
                continue;
            }

            $parent = $this->findNavigationEntry(navigation: $navigation, uri: $uri, pageTitle: $record['is_page_title'] ? null : ($pageTitles[$uri] ?? null), businessModule: (string) $record['business_module']);

            if ($parent === null) {
                continue;
            }

            $localizedTitle = $this->getTranslatedText(key: $title, locale: $locale);
            $englishTitle = $this->getTranslatedText(key: $title, locale: self::ENGLISH_LOCALE);

            if ($record['is_page_title'] && ($parent['is_generated'] ?? false)) {
                $entries[] = [...$parent, 'title' => $localizedTitle, 'english_title' => $englishTitle];

                continue;
            }

            if ($this->isRepeatingParentTitle(texts: [$localizedTitle, $englishTitle], parent: $parent)) {
                continue;
            }

            $entries[] = [
                ...$parent,
                'type' => self::TYPE_PAGE,
                'title' => $localizedTitle,
                'english_title' => $englishTitle,
                'parent_title' => $this->joinTitles(titles: [$parent['parent_title'], $parent['title']]),
                'english_parent_title' => $this->joinTitles(titles: [$parent['english_parent_title'], $parent['english_title']]),
                'keywords' => [],
            ];
        }

        return $entries;
    }

    private function isRepeatingParentTitle(array $texts, array $parent): bool
    {
        $parentTitles = array_values(array_filter(array_map(
            fn (?string $title): string => $this->toSingularPhrase(text: $this->normalizeText(text: (string) $title)),
            [$parent['title'], $parent['english_title'], $parent['parent_title'], $parent['english_parent_title']],
        )));
        $parentWords = explode(' ', implode(' ', $parentTitles));

        foreach ($texts as $text) {
            $heading = $this->toSingularPhrase(text: $this->normalizeText(text: $text));

            if (in_array($heading, $parentTitles, true) || (! str_contains($heading, ' ') && in_array($heading, $parentWords, true))) {
                return true;
            }
        }

        return false;
    }

    private function joinTitles(array $titles): ?string
    {
        $unique = [];

        foreach ($titles as $title) {
            if ($title !== null && $title !== '') {
                $unique[$this->toSingularPhrase(text: $this->normalizeText(text: $title))] ??= $title;
            }
        }

        return $unique === [] ? null : implode(self::MENU_TITLE_SEPARATOR, $unique);
    }

    public function findNavigationEntry(array $navigation, string $uri, ?string $pageTitle = null, ?string $businessModule = null): ?array
    {
        foreach ($navigation as $entry) {
            if ($entry['uri'] === $uri) {
                return $entry;
            }
        }

        $route = $this->isPanelUri(uri: $uri) ? $this->matchRoute(uri: $uri) : null;

        if ($route === null) {
            return null;
        }

        $closestEntry = $this->findClosestEntry(navigation: $navigation, uri: $uri);
        $owner = $businessModule === null || $businessModule === BusinessModule::COMMON ? null : $businessModule;

        return [
            ...$this->makeEntry(
                type: self::TYPE_PAGE,
                title: $pageTitle === null || $pageTitle === '' ? '' : $this->getTranslatedText(key: $pageTitle, locale: getDefaultLanguage()),
                englishTitle: $pageTitle === null || $pageTitle === '' ? '' : $this->getTranslatedText(key: $pageTitle, locale: self::ENGLISH_LOCALE),
                parentTitle: null,
                englishParentTitle: null,
                keywords: [],
                uri: $uri,
                permissions: $this->getRoutePermissions(route: $route),
                visibility: (array) ($closestEntry['visibility'] ?? []),
                businessModule: $businessModule ?? BusinessModule::COMMON,
                owner: $owner,
                searcherRoute: null,
                routeParameters: [],
            ),
            'is_generated' => true,
        ];
    }

    public function isReachable(string $uri): bool
    {
        return $this->matchRoute(uri: $uri) !== null;
    }

    public function getRequiredPermissions(string $uri): ?array
    {
        $route = $this->matchRoute(uri: $uri);

        if ($route === null) {
            return null;
        }

        $permissions = $this->getRoutePermissions(route: $route);

        return $permissions === [] ? null : $permissions;
    }

    public function getRoutePermissionsByName(string $routeName): array
    {
        $route = Route::getRoutes()->getByName($routeName);

        return $route === null ? [] : $this->getRoutePermissions(route: $route);
    }

    public function resolveKeywordScope(string $keyword, array $moduleNames): array
    {
        $normalizedKeyword = $this->normalizeText(text: $keyword);

        foreach ($moduleNames as $businessModule => $names) {
            foreach ($names as $name) {
                $name = $this->normalizeText(text: (string) $name);

                if ($name !== '' && str_starts_with($normalizedKeyword, $name.' ')) {
                    return ['keyword' => trim(mb_substr($normalizedKeyword, mb_strlen($name))), 'business_module' => (string) $businessModule];
                }
            }
        }

        return ['keyword' => $normalizedKeyword, 'business_module' => null];
    }

    public function rankNavigation(array $entries, string $keyword, string $businessModule, array $moduleLabels): array
    {
        $keyword = $this->normalizeText(text: $keyword);

        if ($keyword === '') {
            return [];
        }

        $words = explode(' ', $keyword);
        $ranked = [];

        foreach ($entries as $entry) {
            $score = $this->scoreEntry(entry: $entry, keyword: $keyword, words: $words, moduleLabel: (string) ($moduleLabels[$entry['owner_business_module'] ?? ''] ?? ''));

            if ($score === 0) {
                continue;
            }

            $ranked[] = [...$entry, 'score' => $score + ($entry['owner_business_module'] === $businessModule ? self::SCORE_CURRENT_MODULE : 0)];
        }

        usort($ranked, fn (array $first, array $second): int => $second['score'] <=> $first['score']);

        return $ranked;
    }

    public function getHighlightSegments(string $text, string $keyword): array
    {
        $words = array_filter(explode(' ', $this->normalizeText(text: $keyword)), fn (string $word): bool => $word !== '');
        $ranges = [];

        foreach ($words as $word) {
            foreach (array_unique([$word, $this->toSingularWord(word: $word)]) as $form) {
                $offset = 0;

                while (($position = mb_stripos($text, $form, $offset)) !== false) {
                    $ranges[] = [$position, $position + mb_strlen($form)];
                    $offset = $position + mb_strlen($form);
                }
            }
        }

        if ($ranges === []) {
            return [['text' => $text, 'is_match' => false]];
        }

        usort($ranges, fn (array $first, array $second): int => $first[0] <=> $second[0]);

        $segments = [];
        $cursor = 0;

        foreach ($ranges as [$start, $end]) {
            if ($end <= $cursor) {
                continue;
            }

            $start = max($start, $cursor);

            if ($start > $cursor) {
                $segments[] = ['text' => mb_substr($text, $cursor, $start - $cursor), 'is_match' => false];
            }

            $segments[] = ['text' => mb_substr($text, $start, $end - $start), 'is_match' => true];
            $cursor = $end;
        }

        if ($cursor < mb_strlen($text)) {
            $segments[] = ['text' => mb_substr($text, $cursor), 'is_match' => false];
        }

        return $segments;
    }

    private function scoreEntry(array $entry, string $keyword, array $words, string $moduleLabel): int
    {
        $titles = array_values(array_unique(array_filter([
            $this->normalizeText(text: $entry['title']),
            $this->normalizeText(text: $entry['english_title']),
        ])));
        $pathTitles = array_values(array_unique(array_filter([
            $this->normalizeText(text: $entry['parent_title'].' '.$entry['title']),
            $this->normalizeText(text: $entry['english_parent_title'].' '.$entry['english_title']),
        ])));
        $fullTitles = array_values(array_unique(array_filter(array_map(
            fn (string $pathTitle): string => $this->normalizeText(text: $moduleLabel.' '.$pathTitle),
            $pathTitles,
        ))));
        $singularKeyword = $this->toSingularPhrase(text: $keyword);

        foreach ($titles as $title) {
            if ($title === $keyword || $this->toSingularPhrase(text: $title) === $singularKeyword) {
                return self::SCORE_EXACT;
            }
        }

        foreach ($titles as $title) {
            if (str_starts_with($title, $keyword) || str_starts_with($this->toSingularPhrase(text: $title), $singularKeyword)) {
                return self::SCORE_PREFIX;
            }
        }

        foreach ($fullTitles as $fullTitle) {
            if ($this->isEveryWordStartingAWord(text: $fullTitle, words: $words)) {
                return self::SCORE_EVERY_WORD_START;
            }
        }

        foreach ($entry['keywords'] as $entryKeyword) {
            if ($this->containsEveryWord(text: $entryKeyword, words: $words)) {
                return self::SCORE_KEYWORD;
            }
        }

        if (mb_strlen($keyword) >= self::SUBSTRING_MIN_LENGTH) {
            foreach ($pathTitles as $pathTitle) {
                if ($this->containsEveryWord(text: $pathTitle, words: $words)) {
                    return self::SCORE_SUBSTRING;
                }
            }
        }

        return 0;
    }

    private function isEveryWordStartingAWord(string $text, array $words): bool
    {
        $textWords = explode(' ', $text);
        $textForms = [...$textWords, ...array_map(fn (string $word): string => $this->toSingularWord(word: $word), $textWords)];

        foreach ($words as $word) {
            $forms = array_unique([$word, $this->toSingularWord(word: $word)]);
            $isFound = false;

            foreach ($textForms as $textForm) {
                foreach ($forms as $form) {
                    if (str_starts_with($textForm, $form)) {
                        $isFound = true;

                        break 2;
                    }
                }
            }

            if (! $isFound) {
                return false;
            }
        }

        return true;
    }

    private function containsEveryWord(string $text, array $words): bool
    {
        $singularText = implode(' ', array_map(fn (string $word): string => $this->toSingularWord(word: $word), explode(' ', $text)));

        foreach ($words as $word) {
            $singularWord = $this->toSingularWord(word: $word);

            if (! str_contains($text, $word) && ! str_contains($text, $singularWord) && ! str_contains($singularText, $singularWord)) {
                return false;
            }
        }

        return true;
    }

    private function toSingularPhrase(string $text): string
    {
        return implode(' ', array_map(fn (string $word): string => $this->toSingularWord(word: $word), explode(' ', $text)));
    }

    private function toSingularWord(string $word): string
    {
        if (strlen($word) < self::SINGULAR_MIN_WORD_LENGTH || preg_match('/^[a-z]+$/', $word) !== 1) {
            return $word;
        }

        return match (true) {
            str_ends_with($word, 'ies') => substr($word, 0, -3).'y',
            str_ends_with($word, 'sses') => substr($word, 0, -2),
            str_ends_with($word, 's') && ! str_ends_with($word, 'ss') => substr($word, 0, -1),
            default => $word,
        };
    }

    private function normalizeText(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace('_', ' ', mb_strtolower($text))));
    }

    private function getDefinitions(): array
    {
        return $this->definitions ??= AppCache::remember(
            group: CacheGroup::SETTINGS,
            key: self::NAVIGATION_CACHE_KEY,
            build: fn (): array => $this->buildDefinitions(),
            params: [
                'panel' => $this->panel,
                'locale' => getDefaultLanguage(),
                'theme' => theme_root_path(),
                'availability' => $this->getAvailabilityFingerprint(),
            ],
        );
    }

    private function getAvailabilityFingerprint(): string
    {
        $parts = array_keys(businessModuleManager()->availableInPanel());

        foreach (Module::allEnabled() as $module) {
            if ($this->isAddonAvailable(moduleName: $module->getName())) {
                $parts[] = $module->getName();
            }
        }

        $parts[] = businessModuleManager()->panel();

        foreach ([getDefaultLanguage(), self::ENGLISH_LOCALE] as $locale) {
            $parts[] = $this->getModifiedTime(path: base_path('resources/lang/'.$locale.'/messages.php'));
        }

        foreach ($this->getDefinitionFiles() as $file) {
            $parts[] = $this->getModifiedTime(path: $file['path']);
        }

        return md5(implode('|', $parts));
    }

    private function getModifiedTime(string $path): string
    {
        return is_file($path) ? (string) filemtime($path) : '';
    }

    private function buildDefinitions(): array
    {
        $files = $this->getDefinitionFiles();
        $localized = $this->readDefinitionFiles(files: $files);
        $english = useContentLanguage(code: self::ENGLISH_LOCALE, callback: fn (): array => $this->readDefinitionFiles(files: $files));

        $themeSkipUris = (array) (($localized[0]['content']['theme_skip_uris'] ?? [])[theme_root_path()] ?? []);
        $menus = [];
        $pages = [];
        $sources = [];

        foreach ($localized as $index => $file) {
            $englishContent = $english[$index]['content'];
            $origin = $file['business_module'];

            foreach ((array) ($file['content']['menus'] ?? []) as $menuIndex => $menu) {
                $menus = [...$menus, ...$this->buildMenuEntries(menu: $menu, englishMenu: $englishContent['menus'][$menuIndex] ?? $menu, type: self::TYPE_MENU)];
            }

            foreach ((array) ($file['content']['pages'] ?? []) as $pageIndex => $page) {
                $pages = [...$pages, ...$this->buildMenuEntries(menu: $page, englishMenu: $englishContent['pages'][$pageIndex] ?? $page, type: self::TYPE_PAGE)];
            }

            foreach ((array) ($file['content']['menu_files'] ?? []) as $menuFile) {
                $menus = [...$menus, ...$this->buildAddonEntries(path: base_path('Modules/'.$file['module_name'].'/'.$menuFile), businessModule: $origin)];
            }

            $sources = $this->mergeSources(sources: $sources, file: $file);
        }

        $menus = array_values(array_filter($menus, fn (array $entry): bool => ! in_array($entry['uri'], $themeSkipUris, true)));
        $menuUris = array_flip(array_column($menus, 'uri'));
        $pages = array_values(array_filter($pages, fn (array $entry): bool => ! isset($menuUris[$entry['uri']]) && ! in_array($entry['uri'], $themeSkipUris, true)));

        return [
            'navigation' => $this->uniqueEntries(entries: [...$menus, ...$pages]),
            'sources' => $sources,
            'page_exclusions' => array_values((array) ($localized[0]['content']['page_exclusions'] ?? [])),
            'theme_skip_uris' => array_values($themeSkipUris),
        ];
    }

    private function findClosestEntry(array $navigation, string $uri): ?array
    {
        $segments = explode('/', $uri);
        $closestEntry = null;
        $closestLength = self::CLOSEST_ENTRY_MIN_SEGMENTS - 1;

        foreach ($navigation as $entry) {
            $entrySegments = explode('/', (string) $entry['uri']);
            $length = 0;

            while (isset($segments[$length], $entrySegments[$length]) && $segments[$length] === $entrySegments[$length]) {
                $length++;
            }

            if ($length > $closestLength) {
                $closestEntry = $entry;
                $closestLength = $length;
            }
        }

        return $closestEntry;
    }

    private function loadTranslations(string $locale): array
    {
        $messages = loadLanguageMessagesFile(path: getBaseLanguageMessagesPath());

        foreach (self::LANGUAGE_FILES as $file) {
            $messages = [...$messages, ...loadLanguageMessagesFile(path: base_path(sprintf(self::LANGUAGE_FILE_PATH, $locale, $file)))];
        }

        return $messages;
    }

    private function getDefinitionFiles(): array
    {
        $files = [['path' => base_path(sprintf(self::CORE_DEFINITION_PATH, $this->panel)), 'business_module' => null, 'module_name' => null]];

        foreach (Module::allEnabled() as $module) {
            $path = base_path(sprintf(self::MODULE_DEFINITION_PATH, $module->getName(), $this->panel));

            if (! is_file($path) || ! $this->isAddonAvailable(moduleName: $module->getName())) {
                continue;
            }

            $moduleKey = $module->getLowerName();
            $files[] = [
                'path' => $path,
                'business_module' => in_array($moduleKey, BusinessModule::values(), true) ? $moduleKey : null,
                'module_name' => $module->getName(),
            ];
        }

        return $files;
    }

    private function readDefinitionFiles(array $files): array
    {
        return array_map(fn (array $file): array => [...$file, 'content' => $this->loadArrayFile(path: $file['path'])], $files);
    }

    private function mergeSources(array $sources, array $file): array
    {
        $content = $file['content'];

        if ($file['business_module'] === null) {
            foreach ((array) ($content['sources'] ?? []) as $businessModule => $moduleSources) {
                $sources[$businessModule] = [...($sources[$businessModule] ?? []), ...$this->tagSources(sources: (array) $moduleSources, businessModule: (string) $businessModule)];
            }

            $sources[BusinessModule::COMMON] = [...($sources[BusinessModule::COMMON] ?? []), ...$this->tagSources(sources: (array) ($content['common_sources'] ?? []), businessModule: BusinessModule::COMMON)];

            return $sources;
        }

        $sources[$file['business_module']] = [...($sources[$file['business_module']] ?? []), ...$this->tagSources(sources: (array) ($content['sources'] ?? []), businessModule: $file['business_module'])];
        $sources[BusinessModule::COMMON] = [...($sources[BusinessModule::COMMON] ?? []), ...$this->tagSources(sources: (array) ($content['common_sources'] ?? []), businessModule: BusinessModule::COMMON)];

        return $sources;
    }

    private function tagSources(array $sources, string $businessModule): array
    {
        $tagged = [];

        foreach ($sources as $type => $source) {
            if ($this->isResolvableSource(source: $source)) {
                $tagged[$type] = [...$source, 'business_module' => $businessModule, 'route_permissions' => $this->getSourceRoutePermissions(source: $source)];
            }
        }

        return $tagged;
    }

    private function buildMenuEntries(array $menu, array $englishMenu, string $type): array
    {
        if (isset($menu['themes']) && ! in_array(theme_root_path(), (array) $menu['themes'], true)) {
            return [];
        }

        $entries = [];

        foreach ($this->getMenuRoutes(menu: $menu) as $businessModule => $routeName) {
            $owner = $this->resolveMenuOwner(menu: $menu, businessModule: $businessModule);

            if ($owner !== null && ! businessModuleManager()->isAvailableInPanel($owner)) {
                continue;
            }

            $parameters = (array) ($menu['route_parameters'] ?? []);
            $needsSearcher = in_array(self::CURRENT_USER_ROUTE_PARAMETER, $parameters, true);
            $uri = $needsSearcher ? null : $this->routeUri(routeName: $routeName, parameters: $parameters);

            if (! $this->isAvailableRoute(routeName: $routeName) || (! $needsSearcher && $uri === null)) {
                continue;
            }

            $entries[] = $this->makeEntry(
                type: $type,
                title: (string) $menu['title'],
                englishTitle: (string) ($englishMenu['title'] ?? $menu['title']),
                parentTitle: $menu['parent_title'] ?? null,
                englishParentTitle: $englishMenu['parent_title'] ?? ($menu['parent_title'] ?? null),
                keywords: [...(array) ($menu['keywords'] ?? []), ...(array) ($englishMenu['keywords'] ?? [])],
                uri: (string) $uri,
                permissions: array_values(array_filter([(array) ($menu['permission'] ?? []), ...$this->getRoutePermissionsByName(routeName: $routeName)])),
                visibility: (array) ($menu['visibility'] ?? []),
                businessModule: (string) $menu['business_module'],
                owner: $owner,
                searcherRoute: $needsSearcher ? $routeName : null,
                routeParameters: $needsSearcher ? $parameters : [],
            );
        }

        return $entries;
    }

    private function getMenuRoutes(array $menu): array
    {
        $route = $menu['route'] ?? null;

        if ($route === null) {
            $routes = [];

            foreach (array_keys(businessModuleManager()->availableInPanel()) as $businessModule) {
                $dashboardRoute = businessModuleManager()->get($businessModule)?->dashboardRoute;

                if (is_string($dashboardRoute) && $dashboardRoute !== '') {
                    $routes[$businessModule] = $dashboardRoute;
                }
            }

            return $routes;
        }

        if (is_array($route)) {
            return array_filter($route, fn (mixed $routeName, string $businessModule): bool => is_string($routeName) && businessModuleManager()->isAvailableInPanel($businessModule), ARRAY_FILTER_USE_BOTH);
        }

        return [BusinessModule::COMMON => (string) $route];
    }

    private function resolveMenuOwner(array $menu, string $businessModule): ?string
    {
        if (isset($menu['owner_business_module'])) {
            return $menu['owner_business_module'];
        }

        if (($menu['business_module'] ?? BusinessModule::COMMON) !== BusinessModule::COMMON) {
            return $menu['business_module'];
        }

        return $businessModule === BusinessModule::COMMON ? null : $businessModule;
    }

    private function buildAddonEntries(string $path, ?string $businessModule): array
    {
        if ($businessModule === null) {
            return [];
        }

        $entries = [];

        foreach ($this->loadArrayFile(path: $path) as $group) {
            $group = (array) $group;
            $groupName = trim((string) ($group['name'] ?? ''));
            $groupPermission = (array) ($group['permission'] ?? [$businessModule.'.dashboard']);

            foreach (self::ADDON_CHILD_KEYS as $childKey) {
                foreach ((array) ($group[$childKey] ?? []) as $item) {
                    $entries[] = $this->buildAddonEntry(item: (array) $item, permission: (array) ($item['permission'] ?? $groupPermission), businessModule: $businessModule, parentTitle: $groupName === '' ? null : $groupName);
                }
            }

            $entries[] = $this->buildAddonEntry(item: $group, permission: $groupPermission, businessModule: $businessModule, parentTitle: null);
        }

        return array_values(array_filter($entries));
    }

    private function buildAddonEntry(array $item, array $permission, string $businessModule, ?string $parentTitle): ?array
    {
        $name = trim((string) ($item['name'] ?? ''));

        if ($name === '' || ($item['searchable'] ?? true) === false) {
            return null;
        }

        if (isset($item['route'])) {
            $routeName = (string) $item['route'];
            $uri = $this->isAvailableRoute(routeName: $routeName) ? $this->routeUri(routeName: $routeName, parameters: (array) ($item['route_parameters'] ?? [])) : null;
            $routePermissions = $this->getRoutePermissionsByName(routeName: $routeName);
        } else {
            $uri = isset($item['url']) ? trim(str_replace(url('/'), '', (string) $item['url']), '/') : null;
            $route = $uri === null ? null : $this->matchRoute(uri: $uri);
            $uri = $route === null ? null : $uri;
            $routePermissions = $route === null ? [] : $this->getRoutePermissions(route: $route);
        }

        if ($uri === null || $uri === '') {
            return null;
        }

        return $this->makeEntry(
            type: self::TYPE_MENU,
            title: (string) translate($name),
            englishTitle: $name,
            parentTitle: $parentTitle === null ? null : (string) translate($parentTitle),
            englishParentTitle: $parentTitle,
            keywords: (array) ($item['keywords'] ?? []),
            uri: $uri,
            permissions: array_values(array_filter([$permission, ...$routePermissions])),
            visibility: (array) ($item['visibility'] ?? []),
            businessModule: $businessModule,
            owner: $businessModule,
            searcherRoute: null,
            routeParameters: [],
        );
    }

    private function makeEntry(string $type, string $title, string $englishTitle, ?string $parentTitle, ?string $englishParentTitle, array $keywords, string $uri, array $permissions, array $visibility, string $businessModule, ?string $owner, ?string $searcherRoute, array $routeParameters): array
    {
        return [
            'type' => $type,
            'title' => $title,
            'english_title' => $englishTitle,
            'parent_title' => $parentTitle,
            'english_parent_title' => $englishParentTitle,
            'keywords' => array_values(array_unique(array_filter(array_map(fn (mixed $keyword): string => $this->normalizeText(text: (string) $keyword), $keywords)))),
            'uri' => $uri,
            'permissions' => $permissions,
            'visibility' => $visibility,
            'business_module' => $businessModule,
            'owner_business_module' => $owner,
            ...($searcherRoute === null ? [] : ['searcher_route' => $searcherRoute, 'route_parameters' => $routeParameters]),
        ];
    }

    private function uniqueEntries(array $entries): array
    {
        $unique = [];

        foreach ($entries as $entry) {
            $key = $entry['type'].'|'.($entry['searcher_route'] ?? $entry['uri']).'|'.$entry['english_title'].'|'.$entry['owner_business_module'];
            $unique[$key] ??= $entry;
        }

        return array_values($unique);
    }

    private function withSearcher(array $parameters, int $searcherId): array
    {
        return array_map(fn (mixed $value): mixed => $value === self::CURRENT_USER_ROUTE_PARAMETER ? $searcherId : $value, $parameters);
    }

    private function routeUri(string $routeName, array $parameters): ?string
    {
        return Route::has($routeName) ? ltrim(route($routeName, $parameters, false), '/') : null;
    }

    private function isAvailableRoute(string $routeName): bool
    {
        $route = Route::getRoutes()->getByName($routeName);

        return $route !== null && ! $this->isOwnedByUnavailableAddon(route: $route);
    }

    private function getRoutePermissions(RegisteredRoute $route): array
    {
        $excludedMiddleware = $route->excludedMiddleware();
        $permissions = [];

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, self::PERMISSION_MIDDLEWARE_PREFIX) && ! in_array($middleware, $excludedMiddleware, true)) {
                $permissions[] = explode(',', substr($middleware, strlen(self::PERMISSION_MIDDLEWARE_PREFIX)));
            }
        }

        return $permissions;
    }

    private function matchRoute(string $uri): ?RegisteredRoute
    {
        if (! array_key_exists($uri, $this->matchedRoutes)) {
            $this->matchedRoutes[$uri] = $this->findRegisteredRoute(uri: $uri);
        }

        return $this->matchedRoutes[$uri];
    }

    private function findRegisteredRoute(string $uri): ?RegisteredRoute
    {
        try {
            $route = Route::getRoutes()->match(Request::create($this->getRequestRoot().'/'.ltrim($uri, '/'), 'GET'));
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return null;
        }

        return $route->isFallback || $this->isOwnedByUnavailableAddon(route: $route) ? null : $route;
    }

    private function getRequestRoot(): string
    {
        $root = parse_url(url('/'));

        return ($root['scheme'] ?? 'http').'://'.($root['host'] ?? 'localhost').(isset($root['port']) ? ':'.$root['port'] : '');
    }

    private function isOwnedByUnavailableAddon(RegisteredRoute $route): bool
    {
        $controller = $route->getControllerClass();

        if (! is_string($controller) || preg_match(self::MODULE_CONTROLLER_PATTERN, $controller, $matches) !== 1) {
            return false;
        }

        return is_file(base_path('Modules/'.$matches[1].'/'.self::ADDON_INFO_FILE)) && ! $this->isAddonAvailable(moduleName: $matches[1]);
    }

    private function isAddonAvailable(string $moduleName): bool
    {
        $moduleKey = mb_strtolower($moduleName);

        if (in_array($moduleKey, BusinessModule::values(), true)) {
            return businessModuleManager()->isAvailableInPanel($moduleKey);
        }

        return addon_published_status(moduleName: $moduleName);
    }

    private function loadArrayFile(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $contents = require $path;

        return is_array($contents) ? $contents : [];
    }

    private function isResolvableSource(mixed $source): bool
    {
        return is_array($source)
            && is_string($source['service'] ?? null)
            && is_string($source['route'] ?? null)
            && is_string($source['label'] ?? null)
            && class_exists($source['service'])
            && Route::has($source['route']);
    }
}
