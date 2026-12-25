<?php

namespace App\Services\New\Language;

use App\Enums\CacheGroup;
use App\Enums\LanguageList;
use App\Enums\TranslatableFieldMap;
use App\Services\Cache\AppCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class LanguageCodeConversionService
{
    public const SETTING_LANGUAGES = 'language';

    public const SETTING_SUPPORTED_CODES = 'pnc_language';

    public const SETTING_ALIASES = 'language_code_aliases';

    public const SETTING_CONVERSION = 'language_code_conversion';

    public const REASON_NAME = 'name';

    public const REASON_COUNTRY = 'country';

    public const REASON_REGION = 'region';

    public const REASON_CHOSEN = 'chosen';

    public const REASON_UNRESOLVED = 'unresolved';

    public const REASON_TAKEN = 'taken';

    public const REASON_FILES_NOT_WRITABLE = 'files-not-writable';

    private const LANGUAGE_DIRECTORY = 'resources/lang';

    private const LANGUAGE_FILES = ['messages.php', 'new-messages.php'];

    private const CODE_COLUMNS = [
        ['translations', 'locale'],
        ['blog_translations', 'locale'],
        ['users', 'app_language'],
        ['sellers', 'app_language'],
        ['delivery_men', 'app_language'],
        ['ai_chat_sessions', 'locale'],
    ];

    private const LANGUAGE_KEYED_SETTINGS = ['blog_feature_download_app_title', 'blog_feature_download_app_subtitle'];

    /** @return array<int, array{from: string, to: ?string, name: string, reason: string}> */
    public function buildLegacyCodeMap(): array
    {
        $languages = $this->readSetting(type: self::SETTING_LANGUAGES) ?: [];
        $taken = [];
        $pending = [];

        foreach ($languages as $language) {
            $code = (string) $language['code'];
            $byName = LanguageList::findByName(name: (string) ($language['name'] ?? ''));

            if (LanguageList::exists(code: $code) && ($byName === null || $byName === LanguageList::canonical(code: $code))) {
                $taken[LanguageList::canonical(code: $code)] = true;

                continue;
            }

            $pending[] = ['language' => $language, 'by_name' => $byName];
        }

        $map = [];

        foreach ($pending as $item) {
            $code = (string) $item['language']['code'];
            $name = (string) ($item['language']['name'] ?? $code);
            [$target, $reason] = $item['by_name'] !== null
                ? [$item['by_name'], self::REASON_NAME]
                : [$this->languageForCountry(countryCode: $code), self::REASON_COUNTRY];

            if ($target !== null && isset($taken[$target])) {
                $regional = $this->regionalCode(languageCode: $target, countryCode: $code);
                [$target, $reason] = $regional !== null && ! isset($taken[$regional])
                    ? [$regional, self::REASON_REGION]
                    : [null, self::REASON_TAKEN];
            }

            if ($target === null) {
                $map[] = ['from' => $code, 'to' => null, 'name' => $name, 'reason' => $reason === self::REASON_TAKEN ? self::REASON_TAKEN : self::REASON_UNRESOLVED];

                continue;
            }

            $taken[$target] = true;
            $map[] = ['from' => $code, 'to' => $target, 'name' => $name, 'reason' => $reason];
        }

        return $map;
    }

    /** @return array{converted: array<int, array<string, string>>, needs_review: array<int, array<string, string>>} */
    public function convertAll(): array
    {
        $converted = [];
        $needsReview = [];

        foreach ($this->buildLegacyCodeMap() as $entry) {
            if ($entry['to'] === null) {
                $needsReview[] = $entry;

                continue;
            }

            $failureReason = $this->convertCode(from: $entry['from'], to: $entry['to'], reason: $entry['reason']);

            if ($failureReason === null) {
                $converted[] = $entry;
            } else {
                $needsReview[] = [...$entry, 'to' => null, 'reason' => $failureReason];
            }
        }

        if ($converted !== [] || $needsReview !== []) {
            $report = $this->getConversionReport();

            $this->writeSetting(type: self::SETTING_CONVERSION, value: [
                'converted_at' => now()->toDateTimeString(),
                'converted' => [...($report['converted'] ?? []), ...$converted],
                'needs_review' => $needsReview,
            ]);
            AppCache::forgetGroup(CacheGroup::SETTINGS);
        }

        return ['converted' => $converted, 'needs_review' => $needsReview];
    }

    public function convertCode(string $from, string $to, string $reason = self::REASON_CHOSEN): ?string
    {
        $to = LanguageList::canonical(code: $to);

        if ($from === $to || ! LanguageList::exists(code: $to)) {
            return self::REASON_UNRESOLVED;
        }

        $storedCodes = array_column($this->readSetting(type: self::SETTING_LANGUAGES) ?: [], 'code');

        if (in_array($to, $storedCodes, true)) {
            return self::REASON_TAKEN;
        }

        if (! $this->renameLanguage(from: $from, to: $to, direction: LanguageList::find(code: $to)['direction'])) {
            return self::REASON_FILES_NOT_WRITABLE;
        }

        $aliases = array_map(fn (string $target) => $target === $from ? $to : $target, $this->getAliases());
        $aliases[$from] = $to;
        $this->writeSetting(type: self::SETTING_ALIASES, value: $aliases);

        if ($reason === self::REASON_CHOSEN) {
            $this->resolveNeedsReview(from: $from, to: $to);
        }

        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return null;
    }

    public function revertCode(string $from, string $to): bool
    {
        $direction = collect($this->readSetting(type: self::SETTING_LANGUAGES) ?: [])->firstWhere('code', $from)['direction'] ?? LanguageList::DIRECTION_LTR;

        if (! $this->renameLanguage(from: $from, to: $to, direction: $direction)) {
            return false;
        }

        $aliases = $this->getAliases();
        unset($aliases[$to]);
        $this->writeSetting(type: self::SETTING_ALIASES, value: $aliases);
        AppCache::forgetGroup(CacheGroup::SETTINGS);

        return true;
    }

    private function renameLanguage(string $from, string $to, string $direction): bool
    {
        if (! $this->moveLanguageFiles(from: $from, to: $to)) {
            return false;
        }

        DB::transaction(function () use ($from, $to, $direction): void {
            $this->renameStoredLanguage(from: $from, to: $to, direction: $direction);
            $this->renameCodeColumns(from: $from, to: $to);
            $this->renameLanguageKeyedJson(from: $from, to: $to);
        });

        return true;
    }

    public function getAliases(): array
    {
        return $this->readSetting(type: self::SETTING_ALIASES) ?: [];
    }

    public function renameAliasedKeysInLocalizedSettings(): int
    {
        $knownCodes = [...LanguageList::codes(), ...array_column($this->readSetting(type: self::SETTING_LANGUAGES) ?: [], 'code'), ...array_keys($this->getAliases())];
        $renamedSettings = 0;

        foreach (array_keys(TranslatableFieldMap::LOCALIZED_SETTINGS) as $type) {
            $storedValue = DB::table('business_settings')->where('type', $type)->value('value');

            if (! is_string($storedValue)) {
                continue;
            }

            $currentValue = $storedValue;

            foreach ($this->getAliases() as $from => $to) {
                $currentValue = $this->renameJsonKey(json: $currentValue, from: (string) $from, to: (string) $to, knownCodes: $knownCodes) ?? $currentValue;
            }

            if ($currentValue !== $storedValue) {
                DB::table('business_settings')->where('type', $type)->update(['value' => $currentValue]);
                $renamedSettings++;
            }
        }

        if ($renamedSettings > 0) {
            AppCache::forgetGroup(CacheGroup::SETTINGS, CacheGroup::WHOLESALE);
        }

        return $renamedSettings;
    }

    /** @return list<string> */
    private function languageKeyedSettings(): array
    {
        return [...self::LANGUAGE_KEYED_SETTINGS, ...array_keys(TranslatableFieldMap::LOCALIZED_SETTINGS)];
    }

    public function getConversionReport(): array
    {
        return $this->readSetting(type: self::SETTING_CONVERSION) ?: [];
    }

    private function languageForCountry(string $countryCode): ?string
    {
        $countryCode = strtolower(explode('-', $countryCode)[0]);
        $hasRegion = collect(getLanguageCodeList())->contains(fn (string $locale) => strtolower((string) last(explode('-', $locale))) === $countryCode);

        if (! $hasRegion) {
            return null;
        }

        $language = getCountryLanguageCode(country_code: $countryCode);

        if (LanguageList::exists(code: $language)) {
            return LanguageList::canonical(code: $language);
        }

        return $this->regionalCode(languageCode: $language, countryCode: $countryCode);
    }

    private function regionalCode(string $languageCode, string $countryCode): ?string
    {
        $base = explode('-', $languageCode)[0];
        $candidate = $base.'-'.strtoupper(explode('-', $countryCode)[0]);

        return LanguageList::exists(code: $candidate) ? LanguageList::canonical(code: $candidate) : null;
    }

    private function moveLanguageFiles(string $from, string $to): bool
    {
        $source = $this->languageDirectoryPath(code: $from);

        if (File::exists($source) && ! is_writable(dirname($source))) {
            return false;
        }

        $this->moveLanguageDirectory(source: $source, target: $this->languageDirectoryPath(code: $to));

        return true;
    }

    protected function languageDirectoryPath(string $code): string
    {
        return base_path(self::LANGUAGE_DIRECTORY.'/'.$code);
    }

    private function moveLanguageDirectory(string $source, string $target): void
    {
        if (! File::isDirectory($source)) {
            return;
        }

        if (! File::isDirectory($target)) {
            File::moveDirectory($source, $target);

            return;
        }

        withLanguageFileLock(function () use ($source, $target): void {
            foreach (self::LANGUAGE_FILES as $file) {
                $merged = $this->loadMessages(path: $target.'/'.$file) + $this->loadMessages(path: $source.'/'.$file);

                if ($merged !== []) {
                    $this->putMessages(path: $target.'/'.$file, messages: $merged);
                }
            }

            File::deleteDirectory($source);
        });
    }

    private function renameStoredLanguage(string $from, string $to, string $direction): void
    {
        $standardName = LanguageList::find(code: $to)['name'] ?? null;
        $languages = $this->readSetting(type: self::SETTING_LANGUAGES) ?: [];

        foreach ($languages as $index => $row) {
            if (($row['code'] ?? null) !== $from) {
                continue;
            }

            $storedName = (string) ($row['name'] ?? '');
            $keepsStoredName = $standardName === null || ($storedName !== '' && LanguageList::findByName(name: $storedName) !== null);
            $languages[$index] = [...$row, 'code' => $to, 'direction' => $direction, 'name' => $keepsStoredName ? $storedName : $standardName];
        }

        $codes = array_map(fn ($code) => $code === $from ? $to : $code, $this->readSetting(type: self::SETTING_SUPPORTED_CODES) ?: []);

        $this->writeSetting(type: self::SETTING_LANGUAGES, value: $languages);
        $this->writeSetting(type: self::SETTING_SUPPORTED_CODES, value: array_values(array_unique($codes)));
    }

    private function renameCodeColumns(string $from, string $to): void
    {
        foreach (self::CODE_COLUMNS as [$table, $column]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                DB::table($table)->where($column, $from)->update([$column => $to]);
            }
        }
    }

    private function renameLanguageKeyedJson(string $from, string $to): void
    {
        $knownCodes = [...LanguageList::codes(), ...array_column($this->readSetting(type: self::SETTING_LANGUAGES) ?: [], 'code'), $from];

        if (Schema::hasTable('builder_setups')) {
            DB::table('builder_setups')->where('value', 'like', '%"'.$from.'"%')->orderBy('id')->each(function (object $row) use ($from, $to, $knownCodes): void {
                $renamed = $this->renameJsonKey(json: (string) $row->value, from: $from, to: $to, knownCodes: $knownCodes);

                if ($renamed !== null) {
                    DB::table('builder_setups')->where('id', $row->id)->update(['value' => $renamed]);
                }
            });
        }

        foreach ($this->languageKeyedSettings() as $type) {
            $row = DB::table('business_settings')->where('type', $type)->first();
            $renamed = $row === null ? null : $this->renameJsonKey(json: (string) $row->value, from: $from, to: $to, knownCodes: $knownCodes);

            if ($renamed !== null) {
                DB::table('business_settings')->where('type', $type)->update(['value' => $renamed]);
            }
        }
    }

    private function renameJsonKey(string $json, string $from, string $to, array $knownCodes): ?string
    {
        $decoded = json_decode($json, true);

        if (! is_array($decoded)) {
            return null;
        }

        $changed = false;
        $renamed = $this->renameKeysInLanguageMaps(value: $decoded, from: $from, to: $to, knownCodes: $knownCodes, changed: $changed);

        return $changed ? json_encode($renamed) : null;
    }

    private function renameKeysInLanguageMaps(mixed $value, string $from, string $to, array $knownCodes, bool &$changed): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $isLanguageMap = $value !== [] && ! array_is_list($value)
            && array_key_exists($from, $value)
            && array_diff(array_map('strval', array_keys($value)), $knownCodes) === [];

        $result = [];

        foreach ($value as $key => $item) {
            $item = $this->renameKeysInLanguageMaps(value: $item, from: $from, to: $to, knownCodes: $knownCodes, changed: $changed);

            if ($isLanguageMap && (string) $key === $from) {
                $result[$to] = $item;
                $changed = true;

                continue;
            }

            $result[$key] = $item;
        }

        return $result;
    }

    private function resolveNeedsReview(string $from, string $to): void
    {
        $report = $this->getConversionReport();
        $entry = collect($report['needs_review'] ?? [])->firstWhere('from', $from) ?? ['from' => $from, 'name' => $from];

        $this->writeSetting(type: self::SETTING_CONVERSION, value: [
            'converted_at' => now()->toDateTimeString(),
            'converted' => [...($report['converted'] ?? []), [...$entry, 'to' => $to, 'reason' => self::REASON_CHOSEN]],
            'needs_review' => array_values(array_filter($report['needs_review'] ?? [], fn (array $item) => $item['from'] !== $from)),
        ]);
    }

    private function readSetting(string $type): mixed
    {
        $value = DB::table('business_settings')->where('type', $type)->value('value');

        return $value === null ? null : json_decode((string) $value, true);
    }

    private function writeSetting(string $type, mixed $value): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => json_encode($value), 'updated_at' => now()]);
    }

    private function loadMessages(string $path): array
    {
        if (! File::exists($path)) {
            return [];
        }

        refreshStaleLanguageFileOpcache();

        return (array) include $path;
    }

    private function putMessages(string $path, array $messages): void
    {
        $content = "<?php\n\nreturn [\n";
        foreach ($messages as $key => $value) {
            $content .= '    '.var_export((string) $key, true).' => '.var_export((string) $value, true).",\n";
        }
        $content .= "];\n";

        writeLanguageFileContents(path: $path, contents: $content);
    }
}
