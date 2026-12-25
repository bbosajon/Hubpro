<?php

namespace App\Services\New\Language;

use App\Enums\CacheGroup;
use App\Enums\LanguageList;
use App\Enums\TranslatableFieldMap;
use App\Services\Cache\AppCache;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Locale;
use ResourceBundle;
use Symfony\Component\Finder\SplFileInfo;

class LanguageService
{
    public const SOURCE_LANGUAGE_CODE = 'en';

    public const BASE_LANGUAGE_DIRECTORY = 'base';

    public const REASON_DEFAULT_LANGUAGE = 'default-language';

    public const DIRECTION_LTR = 'ltr';

    public const DIRECTION_RTL = 'rtl';

    public const STATUS_TRANSLATED = 'translated';

    public const STATUS_PENDING = 'pending';

    public const TRANSLATE_BATCH_SIZE = 200;

    public const REASON_KEY_ABSENT = 'key-absent';

    public const REASON_PROVIDER_UNAVAILABLE = 'provider-unavailable';

    public const REASON_KEYS_UNTRANSLATABLE = 'keys-untranslatable';

    public const REASON_PLACEHOLDERS_CHANGED = 'placeholders-changed';

    public const TASK_TRANSLATE = 'translate';

    public const TASK_SYNC = 'sync';

    public const TASK_SCOPE_ALL = 'all';

    public const PROGRESS_IDLE = 'idle';

    public const PROGRESS_RUNNING = 'running';

    public const PROGRESS_DONE = 'done';

    public const PROGRESS_FAILED = 'failed';

    public const SYNC_LANGUAGES_PER_RUN = 3;

    private const PROGRESS_RUNNING_TTL = 900;

    private const PROGRESS_FINISHED_TTL = 3600;

    private const USED_KEYS_TTL = 2592000;

    private const TRANSLATE_RUN_BUDGET_SECONDS = 150;

    private const START_LOCK_SECONDS = 10;

    private const LANGUAGE_DIRECTORY = 'resources/lang';

    private const MESSAGES_FILE = 'messages.php';

    private const NEW_MESSAGES_FILE = 'new-messages.php';

    private const TRANSLATION_SCAN_DIRECTORIES = ['app', 'resources/views', 'routes', 'Modules', 'config', 'database'];

    private const TRANSLATION_BATCH_MAX_CHARACTERS = 4000;

    private const TRANSLATION_BATCH_MAX_KEYS = 50;

    private const TRANSLATION_BATCH_DELAY_MICROSECONDS = 500_000;

    private const TRANSLATION_MAX_CONSECUTIVE_FAILURES = 3;

    /** @var array<string, string>|null */
    private static ?array $languageDisplayNames = null;

    /** @return Collection<int, array<string, mixed>> */
    public function getList(?string $searchValue = null, array $filters = []): Collection
    {
        return collect(getWebConfig(name: 'language') ?? [])
            ->filter(fn (array $language) => $this->matchesFilters($language, $filters))
            ->when($searchValue, fn (Collection $languages) => $languages->filter(
                fn (array $language) => str_contains(strtolower($language['name'] ?? ''), strtolower($searchValue))
                    || str_contains(strtolower($language['code'] ?? ''), strtolower($searchValue))
            ))
            ->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public function getDefaultFirstList(array $filters = []): Collection
    {
        [$defaultLanguages, $otherLanguages] = $this->getList(filters: $filters)
            ->partition(fn (array $language): bool => ! empty($language['default']));

        return $defaultLanguages->concat($otherLanguages)->values();
    }

    /** @return array<string, mixed>|null */
    public function find(mixed $id): ?array
    {
        return $this->getList()->firstWhere('code', $id);
    }

    /** @return array<string, mixed>|null */
    public function findBy(array $params): ?array
    {
        return $this->getList(filters: $params)->first();
    }

    /** @return array{languages: array<int, array<string, mixed>>, codes: array<int, string>} */
    public function create(array $data, array $languages): array
    {
        $code = $data['code'];
        $retained = [];
        $codes = [];

        foreach ($languages as $language) {
            if ($language['code'] === $code) {
                continue;
            }

            $retained[] = $language + ['default' => $language['code'] === self::SOURCE_LANGUAGE_CODE];
            $codes[] = $language['code'];
        }

        $codes[] = $code;

        $this->createLanguageFiles(code: $code);

        $listed = LanguageList::find(code: $code);

        $retained[] = [
            'id' => $languages === [] ? 1 : (int) $languages[array_key_last($languages)]['id'] + 1,
            'name' => filled($data['name'] ?? null) ? $data['name'] : ($listed['name'] ?? $code),
            'code' => $code,
            'direction' => $this->resolveDirection(direction: $data['direction'] ?? null, fallback: $listed['direction'] ?? self::DIRECTION_LTR),
            'status' => 0,
            'default' => false,
        ];

        return ['languages' => $retained, 'codes' => $codes];
    }

    /** @return array<int, array<string, mixed>> */
    public function update(mixed $id, array $data, array $languages): array
    {
        return array_map(fn (array $language): array => $this->toLanguageRow($language, $language['code'] === $id
            ? [
                'name' => $data['name'],
                'direction' => $this->resolveDirection(direction: $data['direction'] ?? null, fallback: $language['direction'] ?? self::DIRECTION_LTR),
            ] : []), $languages);
    }

    /** @return array<int, array<string, mixed>> */
    public function updateStatus(mixed $id, bool $status, array $languages): array
    {
        return array_map(fn (array $language): array => $this->toLanguageRow($language, $language['code'] === $id
            ? ['status' => $status ? 1 : 0] : []), $languages);
    }

    /** @return array<int, array<string, mixed>> */
    public function markAsDefault(mixed $id, array $languages): array
    {
        return array_map(fn (array $language): array => $this->toLanguageRow($language, $language['code'] === $id
            ? ['status' => 1, 'default' => true] : ['default' => false]), $languages);
    }

    /** @return array<int, array<string, mixed>> */
    public function getDeleteBlockReason(string $code, array $languages): ?string
    {
        $isDefault = collect($languages)->contains(fn (array $language) => $language['code'] === $code && ! empty($language['default']));

        return $isDefault ? self::REASON_DEFAULT_LANGUAGE : null;
    }

    /** @return array<int, string> */
    public function orderSupportedCodes(array $codes, array $languages, ?string $excludedCode = null): array
    {
        $defaultCode = collect($languages)->first(fn (array $language) => ! empty($language['default']))['code'] ?? self::SOURCE_LANGUAGE_CODE;
        $remaining = array_filter(array_unique($codes), fn (string $code) => $code !== $defaultCode);

        return array_values(array_filter([$defaultCode, ...$remaining], fn (string $code) => $code !== $excludedCode));
    }

    public function buildBaseMessages(): int
    {
        return withLanguageFileLock(function (): int {
            $baseMessages = $this->loadMessages($this->languageFilePath(self::BASE_LANGUAGE_DIRECTORY, self::MESSAGES_FILE));
            $sourceMessages = array_merge(
                $this->loadMessages($this->languageFilePath(self::SOURCE_LANGUAGE_CODE, self::MESSAGES_FILE)),
                $this->loadMessages($this->languageFilePath(self::SOURCE_LANGUAGE_CODE, self::NEW_MESSAGES_FILE)),
            );
            $messages = $baseMessages + $sourceMessages + $this->getLanguageKeysAsSourceText();
            $this->storeBaseMessages(messages: $messages);

            return count($messages);
        });
    }

    /** @return array{scanned: int, added_to_base: int, languages: int, added: int} */
    public function syncSystemKeys(): array
    {
        $base = $this->syncSystemKeysIntoBase();
        $master = $this->getMasterSyncKeys();
        $languageCodes = $this->getSyncableLanguageCodes();
        $added = 0;

        foreach ($languageCodes as $code) {
            $added += $this->syncLanguageWithMaster(language: $code, master: $master)['added'];
        }

        return [
            'scanned' => $base['scanned'],
            'added_to_base' => $base['added'],
            'languages' => count($languageCodes),
            'added' => $added,
        ];
    }

    /** @return array{scanned: int, added: int} */
    public function syncSystemKeysIntoBase(): array
    {
        $scannedKeys = $this->getSystemTranslationKeys();
        [$baseMessages, $messages] = withLanguageFileLock(function () use ($scannedKeys): array {
            $baseMessages = $this->loadMessages($this->languageFilePath(self::BASE_LANGUAGE_DIRECTORY, self::MESSAGES_FILE));
            $messages = $baseMessages + $scannedKeys + $this->getLanguageKeysAsSourceText();
            $this->storeBaseMessages(messages: $messages);

            return [$baseMessages, $messages];
        });

        return ['scanned' => count($scannedKeys), 'added' => count($messages) - count($baseMessages)];
    }

    /** @return array<int, array<string, mixed>> */
    public function delete(mixed $id, array $languages): array
    {
        $defaultRemoved = collect($languages)
            ->contains(fn (array $language) => $language['code'] === $id && ! empty($language['default']));

        $remaining = [];
        foreach ($languages as $language) {
            if ($language['code'] === $id) {
                continue;
            }

            $becomesDefault = $defaultRemoved && $language['code'] === self::SOURCE_LANGUAGE_CODE;
            $remaining[] = $this->toLanguageRow($language, $becomesDefault ? ['status' => 1, 'default' => true] : []);
        }

        $this->deleteLanguageFiles(code: $id);
        $this->deleteLocaleTranslationRows(code: $id);

        return $remaining;
    }

    private function deleteLocaleTranslationRows(string $code): void
    {
        foreach ([TranslatableFieldMap::STORE_TRANSLATIONS, TranslatableFieldMap::STORE_BLOG] as $store) {
            if (Schema::hasTable($store)) {
                DB::table($store)->where('locale', $code)->delete();
            }
        }

        AppCache::forgetGroup(...CacheGroup::ALL);
    }

    /** @return array<int, array{code: string, name: string, native_name: string, direction: string, flag: ?string}> */
    public function getLocaleOptions(): array
    {
        $storedCodes = $this->getList()->pluck('code')->map(fn (mixed $code): string => LanguageList::canonical(code: (string) $code))->all();
        $options = [];

        foreach (array_keys(LanguageList::all()) as $code) {
            if (! in_array($code, $storedCodes, true)) {
                $options[] = $this->getLocaleOption(code: $code);
            }
        }

        return $options;
    }

    public function getStoredLocaleOptions(): array
    {
        $options = [];

        foreach ($this->getList() as $language) {
            $options[$language['code']] = $this->getLocaleOption(code: (string) $language['code']) ?? [
                'code' => $language['code'],
                'name' => $language['name'],
                'native_name' => $language['name'],
                'direction' => $language['direction'] ?? self::DIRECTION_LTR,
                'flag' => getLanguageFlag(code: (string) $language['code']),
            ];
        }

        return $options;
    }

    public function getLocaleOption(string $code): ?array
    {
        $language = LanguageList::find(code: $code);

        return $language === null ? null : [
            'code' => $language['code'],
            'name' => $language['name'],
            'native_name' => $language['native_name'],
            'direction' => $language['direction'],
            'flag' => getLanguageFlag(code: $language['code']),
        ];
    }

    public function getLanguageName(string $code): ?string
    {
        $code = strtolower(trim($code));

        if ($code === '') {
            return null;
        }

        $storedLanguage = $this->find(id: $code) ?? $this->getList()->first(
            fn (array $language): bool => strtolower(getLanguageCode((string) $language['code'])) === $code,
        );
        $storedName = trim((string) preg_replace('/\s*\([^)]*\)/', '', (string) ($storedLanguage['name'] ?? '')));

        return ($storedName === '' ? null : ($this->languageDisplayNames()[strtolower($storedName)] ?? null))
            ?? $this->languageDisplayName(language: $code)
            ?? $this->localeLanguageName(code: $code);
    }

    /** @return array{total: int, translated: int, untranslated: int} */
    public function getTranslationStats(string $language): array
    {
        $messages = $this->loadMessages($this->languageFilePath($language, self::MESSAGES_FILE));
        $newMessages = $this->loadMessages($this->languageFilePath($language, self::NEW_MESSAGES_FILE));

        $translated = count($messages);
        $total = count($messages + $newMessages);

        return [
            'total' => $total,
            'translated' => $translated,
            'untranslated' => $total - $translated,
        ];
    }

    public function getPendingMessageCount(string $language): int
    {
        return count($this->loadMessages($this->languageFilePath($language, self::NEW_MESSAGES_FILE)));
    }

    public function getTranslatePaginatedList(
        string $language,
        ?string $searchValue = null,
        ?string $status = null,
        int $dataLimit = DEFAULT_DATA_LIMIT,
        int $page = 1,
    ): LengthAwarePaginator {
        $newMessages = $this->loadMessages($this->languageFilePath($language, self::NEW_MESSAGES_FILE));
        $translatedMessages = $this->loadMessages($this->languageFilePath($language, self::MESSAGES_FILE));
        ksort($newMessages);
        ksort($translatedMessages);

        $rows = [];
        foreach ([self::STATUS_PENDING => $newMessages, self::STATUS_TRANSLATED => $translatedMessages] as $rowStatus => $messages) {
            foreach ($messages as $key => $value) {
                $rows[] = [
                    'key' => $key,
                    'value' => $value,
                    'encode' => $key !== '' ? base64_encode($key) : '',
                    'status' => $rowStatus,
                ];
            }
        }

        if (in_array($status, [self::STATUS_TRANSLATED, self::STATUS_PENDING], true)) {
            $rows = array_values(array_filter($rows, fn (array $row) => $row['status'] === $status));
        }

        if ($searchValue !== null && $searchValue !== '') {
            $needle = mb_strtolower($searchValue);
            $rows = array_values(array_filter(
                $rows,
                fn (array $row) => str_contains(mb_strtolower($row['key']), $needle)
                    || str_contains(mb_strtolower((string) $row['value']), $needle),
            ));
        }

        return (new LengthAwarePaginator(
            array_slice($rows, ($page - 1) * $dataLimit, $dataLimit),
            count($rows),
            $dataLimit,
            $page,
            ['path' => Paginator::resolveCurrentPath()],
        ))->appends(array_filter(['searchValue' => $searchValue, 'status' => $status]));
    }

    /** @return array{total: int, count: int, junk_count: int, keys: array<int, string>} */
    public function getUnusedTranslationKeys(string $language, bool $rescan = false): array
    {
        $messages = $this->loadMessages($this->languageFilePath($language, self::MESSAGES_FILE));
        $newMessages = $this->loadMessages($this->languageFilePath($language, self::NEW_MESSAGES_FILE));
        $allKeys = array_keys($messages + $newMessages);

        $usedKeys = $this->getUsedTranslationKeys(rescan: $rescan);
        $sourceKeys = $this->getBaseMessages();

        $junkCount = 0;
        $candidateKeys = array_values(array_filter($allKeys, function (string $key) use ($usedKeys, $sourceKeys, &$junkCount) {
            if ($key === '') {
                return false;
            }

            if ($this->isJunkKey($key)) {
                $junkCount++;

                return true;
            }

            return ! isset($sourceKeys[$key]) && ! isset($usedKeys[$key]) && ! isset($usedKeys[normalizeTranslationKey($key)]);
        }));

        return [
            'total' => count($allKeys),
            'count' => count($candidateKeys),
            'junk_count' => $junkCount,
            'keys' => $candidateKeys,
        ];
    }

    public function removeUnusedTranslationKeysAcrossLocales(array $keys): int
    {
        $removed = 0;
        $usedKeys = $this->getUsedTranslationKeys(rescan: false);
        $sourceKeys = $this->getBaseMessages();
        $keys = array_values(array_filter($keys, fn (string $key): bool => $this->isJunkKey($key)
            || (! isset($sourceKeys[$key]) && ! isset($usedKeys[$key]) && ! isset($usedKeys[normalizeTranslationKey($key)]))));

        if ($keys === []) {
            return 0;
        }

        foreach (File::directories(base_path(self::LANGUAGE_DIRECTORY)) as $directory) {
            if (! File::exists($directory.'/'.self::MESSAGES_FILE)) {
                continue;
            }

            $removed += $this->removeUnusedTranslationKeys(language: basename($directory), keys: $keys);
        }

        return $removed;
    }

    /** @return array<int, string> */
    public function getSyncableLanguageCodes(): array
    {
        $codes = [];

        foreach (File::directories(base_path(self::LANGUAGE_DIRECTORY)) as $directory) {
            $code = basename($directory);

            if ($code !== self::BASE_LANGUAGE_DIRECTORY && File::exists($directory.'/'.self::MESSAGES_FILE)) {
                $codes[] = $code;
            }
        }

        sort($codes);

        return $codes;
    }

    /** @return array{status: string, done: int, total: int, added_to_base: int, added: int, reason: ?string} */
    public function getBulkProgress(string $task, string $scope): array
    {
        return array_merge(
            ['status' => self::PROGRESS_IDLE, 'done' => 0, 'total' => 0, 'added_to_base' => 0, 'added' => 0, 'reason' => null],
            (array) Cache::get('6v:language-task:'.$task.':'.$scope, []),
        );
    }

    public function startBulkTask(string $task, string $scope, int $total): bool
    {
        return (bool) Cache::lock('6v:language-task-start:'.$task.':'.$scope, self::START_LOCK_SECONDS)->get(function () use ($task, $scope, $total): bool {
            if ($this->getBulkProgress(task: $task, scope: $scope)['status'] === self::PROGRESS_RUNNING) {
                return false;
            }

            $this->putBulkProgress(task: $task, scope: $scope, progress: ['status' => self::PROGRESS_RUNNING, 'done' => 0, 'total' => $total]);

            return true;
        });
    }

    public function markBulkTaskFailed(string $task, string $scope, ?string $reason = null): void
    {
        $this->putBulkProgress(task: $task, scope: $scope, progress: [
            ...$this->getBulkProgress(task: $task, scope: $scope),
            'status' => self::PROGRESS_FAILED,
            'reason' => $reason,
        ]);
    }

    public function runTranslateChunk(string $language): string
    {
        refreshStaleLanguageFileOpcache(force: true);

        $progress = $this->getBulkProgress(task: self::TASK_TRANSLATE, scope: $language);
        $result = $this->translateAllMessages(language: $language);
        $done = $progress['done'] + $result['translated'];
        $status = match (true) {
            $result['reason'] !== null => self::PROGRESS_FAILED,
            $result['due'] === 0 => self::PROGRESS_DONE,
            $result['translated'] === 0 => self::PROGRESS_FAILED,
            default => self::PROGRESS_RUNNING,
        };
        $reason = $result['reason'] ?? ($status === self::PROGRESS_FAILED ? self::REASON_KEYS_UNTRANSLATABLE : null);

        $this->putBulkProgress(task: self::TASK_TRANSLATE, scope: $language, progress: [
            'status' => $status,
            'done' => $done,
            'total' => max($progress['total'], $done + $result['due']),
            'reason' => $reason,
        ]);

        return $status;
    }

    public function runSyncChunk(int $offset): ?int
    {
        refreshStaleLanguageFileOpcache(force: true);

        $progress = $this->getBulkProgress(task: self::TASK_SYNC, scope: self::TASK_SCOPE_ALL);

        if ($offset === 0) {
            $progress['added_to_base'] = $this->syncSystemKeysIntoBase()['added'];
        }

        $codes = $this->getSyncableLanguageCodes();
        $master = $this->getMasterSyncKeys();
        $chunk = array_slice($codes, $offset, self::SYNC_LANGUAGES_PER_RUN);

        foreach ($chunk as $code) {
            $progress['added'] += $this->syncLanguageWithMaster(language: $code, master: $master)['added'];
        }

        $next = $offset + count($chunk);
        $finished = $next >= count($codes);

        $this->putBulkProgress(task: self::TASK_SYNC, scope: self::TASK_SCOPE_ALL, progress: [
            ...$progress,
            'status' => $finished ? self::PROGRESS_DONE : self::PROGRESS_RUNNING,
            'done' => $next,
            'total' => count($codes),
        ]);

        return $finished ? null : $next;
    }

    /** @return array<string, bool> */
    private function getUsedTranslationKeys(bool $rescan): array
    {
        $key = '6v:language-used-keys:'.SOFTWARE_VERSION.':'.$this->scannedFilesFingerprint();

        if ($rescan) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::USED_KEYS_TTL, fn (): array => $this->collectUsedTranslationKeys());
    }

    private function scannedFilesFingerprint(): string
    {
        $count = 0;
        $latestModification = 0;

        foreach ($this->scannedTranslationFiles() as $file) {
            $count++;
            $latestModification = max($latestModification, $file->getMTime());
        }

        return $count.'-'.$latestModification;
    }

    /** @return \Generator<int, SplFileInfo> */
    private function scannedTranslationFiles(): \Generator
    {
        foreach (self::TRANSLATION_SCAN_DIRECTORIES as $directory) {
            $path = base_path($directory);

            if (! File::isDirectory($path)) {
                continue;
            }

            foreach (File::allFiles($path) as $file) {
                if (in_array($file->getExtension(), ['php', 'blade'], true) || str_ends_with($file->getFilename(), '.blade.php')) {
                    yield $file;
                }
            }
        }
    }

    private function putBulkProgress(string $task, string $scope, array $progress): void
    {
        $ttl = ($progress['status'] ?? null) === self::PROGRESS_RUNNING ? self::PROGRESS_RUNNING_TTL : self::PROGRESS_FINISHED_TTL;

        Cache::put('6v:language-task:'.$task.':'.$scope, $progress, $ttl);
    }

    public function deleteTranslationKey(string $language, string $key): void
    {
        withLanguageFileLock(function () use ($language, $key): void {
            foreach ([self::MESSAGES_FILE, self::NEW_MESSAGES_FILE] as $file) {
                $path = $this->languageFilePath($language, $file);

                if (! File::exists($path)) {
                    continue;
                }

                $messages = $this->loadMessages($path);

                if (! array_key_exists($key, $messages)) {
                    continue;
                }

                unset($messages[$key]);
                $this->putLangArray($path, $messages);
            }
        });
    }

    /** @return array{promoted: bool, reason: ?string, missing: array<int, string>} */
    public function saveTranslation(string $language, string $key, string $value): array
    {
        $value = removeSpecialCharacters($value);
        $missing = missingTranslationPlaceholders(key: $key, value: $value);

        if ($missing !== []) {
            return ['promoted' => false, 'reason' => self::REASON_PLACEHOLDERS_CHANGED, 'missing' => $missing];
        }

        $promoted = withLanguageFileLock(fn (): bool => $this->persistTranslation(language: $language, key: $key, value: $value));

        return ['promoted' => $promoted, 'reason' => null, 'missing' => []];
    }

    private function persistTranslation(string $language, string $key, string $value): bool
    {
        $messagesPath = $this->languageFilePath($language, self::MESSAGES_FILE);
        $translatedMessages = $this->loadMessages($messagesPath);

        if (array_key_exists($key, $translatedMessages)) {
            $normalized = [];
            foreach ($translatedMessages as $storedKey => $storedValue) {
                $normalized[removeSpecialCharacters(text: $storedKey)] = $storedValue;
            }
            $normalized[$key] = $value;

            $this->putLangArray($messagesPath, $normalized);

            return false;
        }

        if (array_key_exists($key, $this->loadMessages($this->languageFilePath($language, self::NEW_MESSAGES_FILE)))) {
            $this->promoteKeyToTranslated(language: $language, key: $key, value: $value);

            return true;
        }

        return false;
    }

    /** @return array{value: ?string, promoted: bool, reason: ?string} */
    public function translateKey(string $language, string $key): array
    {
        if ($key === '') {
            return ['value' => null, 'promoted' => false, 'reason' => self::REASON_KEY_ABSENT];
        }

        $source = protectTranslationPlaceholders(text: $key);
        $translated = autoTranslator($source['text'], self::SOURCE_LANGUAGE_CODE, getLanguageCode($language));

        if ($translated === null) {
            return ['value' => null, 'promoted' => false, 'reason' => self::REASON_PROVIDER_UNAVAILABLE];
        }

        $translated = removeSpecialCharacters(restoreTranslationPlaceholders(text: $translated, placeholders: $source['placeholders']));

        if (! hasMatchingTranslationPlaceholders(key: $key, value: $translated)) {
            return ['value' => null, 'promoted' => false, 'reason' => self::REASON_PLACEHOLDERS_CHANGED];
        }

        return withLanguageFileLock(fn (): array => $this->persistAutoTranslation(language: $language, key: $key, translated: $translated));
    }

    /** @return array{value: ?string, promoted: bool, reason: ?string} */
    private function persistAutoTranslation(string $language, string $key, string $translated): array
    {
        $messagesPath = $this->languageFilePath($language, self::MESSAGES_FILE);
        $translatedMessages = $this->loadMessages($messagesPath);

        if (array_key_exists($key, $translatedMessages)) {
            $translatedMessages[$key] = $translated;
            $this->putLangArray($messagesPath, $translatedMessages);

            return ['value' => $translated, 'promoted' => false, 'reason' => null];
        }

        if (array_key_exists($key, $this->loadMessages($this->languageFilePath($language, self::NEW_MESSAGES_FILE)))) {
            $this->promoteKeyToTranslated(language: $language, key: $key, value: $translated);

            return ['value' => $translated, 'promoted' => true, 'reason' => null];
        }

        return ['value' => null, 'promoted' => false, 'reason' => self::REASON_KEY_ABSENT];
    }

    /** @return array{status: int, reason: ?string, due: int, translated: int} */
    public function translateAllMessages(string $language, int $limit = self::TRANSLATE_BATCH_SIZE, int $budgetSeconds = self::TRANSLATE_RUN_BUDGET_SECONDS): array
    {
        $newMessages = $this->loadMessages($this->languageFilePath($language, self::NEW_MESSAGES_FILE));
        ksort($newMessages);

        if ($newMessages === []) {
            return ['status' => 1, 'reason' => null, 'due' => 0, 'translated' => 0];
        }

        $pendingKeys = array_slice(array_keys($newMessages), 0, $limit);

        $providerFailed = false;
        $translatedCount = 0;
        $this->translateKeysBatched(
            keys: $pendingKeys,
            targetLanguageCode: getLanguageCode($language),
            providerFailed: $providerFailed,
            deadline: microtime(true) + $budgetSeconds,
            onBatch: function (array $batchTranslations) use ($language, &$translatedCount): void {
                $translatedCount += $this->persistTranslatedBatch(language: $language, translations: $batchTranslations);
            },
        );

        return [
            'status' => $providerFailed ? 0 : 1,
            'reason' => $providerFailed ? self::REASON_PROVIDER_UNAVAILABLE : null,
            'due' => $this->getPendingMessageCount(language: $language),
            'translated' => $translatedCount,
        ];
    }

    private function persistTranslatedBatch(string $language, array $translations): int
    {
        $completed = array_filter($translations, fn (string $value): bool => $value !== '');

        if ($completed === []) {
            return 0;
        }

        $newMessagesPath = $this->languageFilePath($language, self::NEW_MESSAGES_FILE);
        $messagesPath = $this->languageFilePath($language, self::MESSAGES_FILE);

        withLanguageFileLock(function () use ($newMessagesPath, $messagesPath, $completed): void {
            $this->putLangArray($newMessagesPath, array_diff_key($this->loadMessages($newMessagesPath), $completed));
            $this->putLangArray($messagesPath, $completed + $this->loadMessages($messagesPath));
        });

        return count($completed);
    }

    private function resolveDirection(mixed $direction, string $fallback): string
    {
        return in_array($direction, [self::DIRECTION_LTR, self::DIRECTION_RTL], true) ? $direction : $fallback;
    }

    /** @return array<string, mixed> */
    private function toLanguageRow(array $language, array $overrides = []): array
    {
        return array_merge([
            'id' => $language['id'],
            'name' => $language['name'],
            'direction' => $language['direction'] ?? self::DIRECTION_LTR,
            'code' => $language['code'],
            'status' => $language['status'],
            'default' => $language['default'] ?? $language['code'] === self::SOURCE_LANGUAGE_CODE,
        ], $overrides);
    }

    private function localeLanguageName(string $code): ?string
    {
        $suffix = '-'.strtoupper($code);
        $languages = [];

        foreach (getLanguageCodeList() as $locale) {
            if (str_ends_with($locale, $suffix)) {
                $languages[Locale::getPrimaryLanguage($locale)] = true;
            }
        }

        if (count($languages) !== 1) {
            return null;
        }

        return $this->languageDisplayName(language: (string) array_key_first($languages));
    }

    private function languageDisplayName(string $language): ?string
    {
        $displayName = Locale::getDisplayLanguage($language, self::SOURCE_LANGUAGE_CODE);

        return $displayName === '' || strcasecmp($displayName, $language) === 0 ? null : $displayName;
    }

    /** @return array<string, string> */
    private function languageDisplayNames(): array
    {
        if (self::$languageDisplayNames !== null) {
            return self::$languageDisplayNames;
        }

        $displayNames = [];

        foreach (ResourceBundle::getLocales('') as $locale) {
            $displayName = $this->languageDisplayName(language: (string) Locale::getPrimaryLanguage($locale));

            if ($displayName !== null) {
                $displayNames[strtolower($displayName)] = $displayName;
            }
        }

        return self::$languageDisplayNames = $displayNames;
    }

    private function matchesFilters(array $language, array $filters): bool
    {
        foreach ($filters as $column => $value) {
            $stored = $language[$column] ?? null;

            $matched = is_array($value) ? in_array($stored, $value) : $stored == $value;

            if (! $matched) {
                return false;
            }
        }

        return true;
    }

    private function createLanguageFiles(string $code): void
    {
        $directory = base_path(self::LANGUAGE_DIRECTORY.'/'.$code);
        File::ensureDirectoryExists($directory);

        withLanguageFileLock(function () use ($directory): void {
            $pendingMessages = [];
            foreach ($this->getBaseMessages() as $key => $value) {
                $pendingMessages[removeSpecialCharacters(text: $key)] = $value;
            }

            $this->putLangArray($directory.'/'.self::MESSAGES_FILE, []);
            $this->putLangArray($directory.'/'.self::NEW_MESSAGES_FILE, $pendingMessages);
        });
    }

    private function deleteLanguageFiles(string $code): void
    {
        $directory = base_path(self::LANGUAGE_DIRECTORY.'/'.$code);

        File::delete([$directory.'/'.self::MESSAGES_FILE, $directory.'/'.self::NEW_MESSAGES_FILE]);

        if (File::isDirectory($directory) && File::allFiles($directory) === [] && File::directories($directory) === []) {
            File::deleteDirectory($directory);
        }

    }

    private function promoteKeyToTranslated(string $language, string $key, string $value): void
    {
        $newMessagesPath = $this->languageFilePath($language, self::NEW_MESSAGES_FILE);
        $messagesPath = $this->languageFilePath($language, self::MESSAGES_FILE);

        $newMessages = $this->loadMessages($newMessagesPath);
        unset($newMessages[$key]);
        $this->putLangArray($newMessagesPath, $newMessages);

        $translatedMessages = $this->loadMessages($messagesPath);
        $translatedMessages[$key] = $value;
        $this->putLangArray($messagesPath, $translatedMessages);

    }

    private function removeUnusedTranslationKeys(string $language, array $keys): int
    {
        $removableKeys = array_flip($keys);

        return withLanguageFileLock(function () use ($language, $removableKeys): int {
            $removed = 0;

            foreach ([self::MESSAGES_FILE, self::NEW_MESSAGES_FILE] as $file) {
                $path = $this->languageFilePath($language, $file);

                if (! File::exists($path)) {
                    continue;
                }

                $messages = $this->loadMessages($path);
                $retained = array_diff_key($messages, $removableKeys);
                $removed += count($messages) - count($retained);

                $this->putLangArray($path, $retained);
            }

            return $removed;
        });
    }

    /** @return array<string, string> */
    private function getBaseMessages(): array
    {
        $baseMessages = $this->loadMessages($this->languageFilePath(self::BASE_LANGUAGE_DIRECTORY, self::MESSAGES_FILE));

        if ($baseMessages !== []) {
            return $baseMessages;
        }

        return array_merge(
            $this->loadMessages($this->languageFilePath(self::SOURCE_LANGUAGE_CODE, self::MESSAGES_FILE)),
            $this->loadMessages($this->languageFilePath(self::SOURCE_LANGUAGE_CODE, self::NEW_MESSAGES_FILE)),
        );
    }

    /** @return array<string, string> */
    private function getSystemTranslationKeys(): array
    {
        $keys = [];

        foreach (array_keys($this->collectUsedTranslationKeys()) as $key) {
            $isCodeFragment = (bool) preg_match('/[$\n{};<>]|->|=>|::|\(\)|^\W|^[a-z]+(?:[._-][a-z0-9]+)+$|^\w+\.$|^(?:messages|new-messages|message|validation|auth|passwords|pagination|lang)\./iu', $key);

            if ($this->isJunkKey($key) || $isCodeFragment || ! isPersistableTranslationKey($key)) {
                continue;
            }

            $keys[$key] = preg_match('/^\p{Ll}{1,2}\p{Lu}/u', $key) ? $key : ucfirst($key);
        }

        return $keys;
    }

    /** @return array<string, string> */
    private function getLanguageKeysAsSourceText(): array
    {
        $keys = [];

        foreach (File::directories(base_path(self::LANGUAGE_DIRECTORY)) as $directory) {
            if (basename($directory) === self::BASE_LANGUAGE_DIRECTORY) {
                continue;
            }

            $languageKeys = $this->loadMessages($directory.'/'.self::MESSAGES_FILE) + $this->loadMessages($directory.'/'.self::NEW_MESSAGES_FILE);

            foreach (array_keys($languageKeys) as $key) {
                $key = (string) $key;

                if (! isset($keys[$key]) && ! $this->isJunkKey($key) && isPersistableTranslationKey($key)) {
                    $keys[$key] = preg_match('/^\p{Ll}{1,2}\p{Lu}/u', $key) ? $key : ucfirst($key);
                }
            }
        }

        return $keys;
    }

    private function storeBaseMessages(array $messages): void
    {
        ksort($messages);
        File::ensureDirectoryExists(base_path(self::LANGUAGE_DIRECTORY.'/'.self::BASE_LANGUAGE_DIRECTORY));
        $this->putLangArray($this->languageFilePath(self::BASE_LANGUAGE_DIRECTORY, self::MESSAGES_FILE), $messages);
    }

    /** @return array<string, string> */
    private function getMasterSyncKeys(): array
    {
        return array_filter(
            $this->getBaseMessages(),
            fn (int|string $key): bool => $key !== '' && ! $this->isJunkKey((string) $key),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /** @return array{added: int} */
    private function syncLanguageWithMaster(string $language, array $master): array
    {
        return withLanguageFileLock(function () use ($language, $master): array {
            $messagesPath = $this->languageFilePath($language, self::MESSAGES_FILE);
            $newMessagesPath = $this->languageFilePath($language, self::NEW_MESSAGES_FILE);
            $translated = $this->loadMessages($messagesPath);
            $untranslated = array_diff_key($this->loadMessages($newMessagesPath), $translated);
            $missing = array_diff_key($master, $translated, $untranslated);
            $untranslated += $missing;

            ksort($translated);
            ksort($untranslated);
            $this->putLangArray($messagesPath, $translated);
            $this->putLangArray($newMessagesPath, $untranslated);

            return ['added' => count($missing)];
        });
    }

    private function translateKeysBatched(array $keys, string $targetLanguageCode, bool &$providerFailed, float $deadline, callable $onBatch): void
    {
        if ($targetLanguageCode === self::SOURCE_LANGUAGE_CODE) {
            $onBatch(array_combine($keys, array_map(fn (string $key) => str_replace('_', ' ', $key), $keys)));

            return;
        }

        $hasTranslations = false;
        $failedBatches = 0;
        $consecutiveFailures = 0;

        foreach ($this->chunkKeysForTranslation($keys) as $index => $batch) {
            if ($index > 0) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                usleep(self::TRANSLATION_BATCH_DELAY_MICROSECONDS);
            }

            $batchTranslations = $this->translateChunk($batch, $targetLanguageCode, $deadline);

            if ($batchTranslations === null) {
                $failedBatches++;

                if (++$consecutiveFailures >= self::TRANSLATION_MAX_CONSECUTIVE_FAILURES) {
                    break;
                }

                continue;
            }

            $consecutiveFailures = 0;
            $hasTranslations = $hasTranslations || $batchTranslations !== [];
            $onBatch($batchTranslations);
        }

        $providerFailed = $consecutiveFailures >= self::TRANSLATION_MAX_CONSECUTIVE_FAILURES
            || ($failedBatches > 0 && ! $hasTranslations);
    }

    /** @return array<int, array<int, string>> */
    private function chunkKeysForTranslation(array $keys): array
    {
        $separatorLength = strlen(urlencode("\n"));

        $batches = [];
        $batch = [];
        $batchCharacters = 0;

        foreach ($keys as $key) {
            $length = strlen(urlencode(str_replace('_', ' ', $key))) + $separatorLength;

            $exceedsBatch = $batchCharacters + $length > self::TRANSLATION_BATCH_MAX_CHARACTERS
                || count($batch) >= self::TRANSLATION_BATCH_MAX_KEYS;

            if ($batch !== [] && $exceedsBatch) {
                $batches[] = $batch;
                $batch = [];
                $batchCharacters = 0;
            }

            $batch[] = $key;
            $batchCharacters += $length;
        }

        if ($batch !== []) {
            $batches[] = $batch;
        }

        return $batches;
    }

    /** @return array<string, string>|null */
    private function translateChunk(array $keys, string $targetLanguageCode, float $deadline): ?array
    {
        if ($keys === []) {
            return [];
        }

        $protectedSources = array_map(fn (string $key): array => protectTranslationPlaceholders(text: str_replace('_', ' ', $key)), $keys);
        $sources = array_column($protectedSources, 'text');
        $translated = autoTranslatorBatchedMode(implode("\n", $sources), self::SOURCE_LANGUAGE_CODE, $targetLanguageCode);

        if ($translated === null) {
            return null;
        }

        $lines = $translated === '' ? [] : explode("\n", $translated);

        if (count($lines) === count($sources)) {
            $translations = [];
            foreach (array_values($keys) as $index => $key) {
                $line = restoreTranslationPlaceholders(text: $lines[$index], placeholders: $protectedSources[$index]['placeholders']);
                $translations[$key] = removeSpecialCharacters($line);
            }

            return $this->withoutBrokenPlaceholders(translations: $translations);
        }

        if (microtime(true) >= $deadline) {
            return [];
        }

        if (count($keys) === 1) {
            $single = autoTranslator($sources[0], self::SOURCE_LANGUAGE_CODE, $targetLanguageCode);

            if ($single === null) {
                return null;
            }

            $single = restoreTranslationPlaceholders(text: $single, placeholders: $protectedSources[0]['placeholders']);

            return $this->withoutBrokenPlaceholders(translations: [$keys[0] => removeSpecialCharacters($single)]);
        }

        $middle = intdiv(count($keys), 2);
        $firstHalf = $this->translateChunk(array_slice($keys, 0, $middle), $targetLanguageCode, $deadline);

        if (microtime(true) >= $deadline) {
            return $firstHalf;
        }

        usleep(self::TRANSLATION_BATCH_DELAY_MICROSECONDS);

        $secondHalf = $this->translateChunk(array_slice($keys, $middle), $targetLanguageCode, $deadline);

        if ($firstHalf === null && $secondHalf === null) {
            return null;
        }

        return ($firstHalf ?? []) + ($secondHalf ?? []);
    }

    /** @return array<string, string> */
    private function withoutBrokenPlaceholders(array $translations): array
    {
        return array_filter(
            $translations,
            fn (string $translation, string $key): bool => hasMatchingTranslationPlaceholders(key: $key, value: $translation),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function isJunkKey(string $key): bool
    {
        $trimmed = trim($key);

        return match (true) {
            $trimmed === '' => true,
            is_numeric($trimmed) => true,
            (bool) preg_match('/^[\p{P}\p{S}\s]+$/u', $trimmed) => true,
            (bool) preg_match('/^[0-9][0-9.,\/%\s-]*%?$/', $trimmed) => true,
            (bool) preg_match('/^\+?[0-9][0-9\sxX+()-]{5,}$/', $trimmed) => true,
            default => (bool) preg_match('/^[a-f0-9]{8,}$/i', $trimmed) && (bool) preg_match('/[0-9]/', $trimmed),
        };
    }

    /** @return array<string, bool> */
    private function collectUsedTranslationKeys(): array
    {
        $pattern = '/(?<![\w$>:\\\\])(?:translate|__|trans|@lang)\s*\(\s*([\'"])(.*?)(?<!\\\\)\1/s';
        $usedKeys = [];

        foreach ($this->scannedTranslationFiles() as $file) {
            if (! preg_match_all($pattern, File::get($file->getRealPath()), $matches)) {
                continue;
            }

            foreach ($matches[2] as $literal) {
                $literal = str_replace(['\\\'', '\\"'], ["'", '"'], $literal);
                $normalizedKey = normalizeTranslationKey($literal);

                if ($normalizedKey !== '') {
                    $usedKeys[$normalizedKey] = true;
                }
            }
        }

        return $usedKeys;
    }

    private function putLangArray(string $path, array $messages): void
    {
        $content = "<?php\n\nreturn [\n";
        foreach ($messages as $key => $value) {
            $content .= '    '.var_export($key, true).' => '.var_export($value, true).",\n";
        }
        $content .= "];\n";

        writeLanguageFileContents(path: $path, contents: $content);
    }

    /** @return array<string, mixed> */
    private function loadMessages(string $path): array
    {
        if (! File::exists($path)) {
            return [];
        }

        refreshStaleLanguageFileOpcache();

        return include $path;
    }

    private function languageFilePath(string $language, string $file): string
    {
        return base_path(self::LANGUAGE_DIRECTORY.'/'.$language.'/'.$file);
    }
}
