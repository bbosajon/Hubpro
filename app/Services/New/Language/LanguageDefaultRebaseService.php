<?php

namespace App\Services\New\Language;

use App\Enums\TranslatableFieldMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LanguageDefaultRebaseService
{
    private const STORE_COLUMNS = [
        TranslatableFieldMap::STORE_TRANSLATIONS => ['type' => 'translationable_type', 'id' => 'translationable_id', 'draft' => null],
        TranslatableFieldMap::STORE_BLOG => ['type' => 'translation_type', 'id' => 'translation_id', 'draft' => 'is_draft'],
    ];

    private const COPIED_VALUE = 'entry.`value`';

    private const PARKED_VALUE = 'CONCAT(\'rebase:\', UUID())';

    private const SETTINGS_TABLE = 'business_settings';

    /** @return array<string, array{label: string, kept: int, updated: int, copied: int, renamed: int}> */
    public function rebase(string $from, string $to): array
    {
        if ($from === $to) {
            return [];
        }

        return DB::transaction(function () use ($from, $to): array {
            $summary = [];

            foreach (TranslatableFieldMap::MODELS as $type => $model) {
                if (! Schema::hasTable($model['table']) || ! Schema::hasTable($model['store'])) {
                    continue;
                }

                $summary[$type] = ['label' => $model['label'], ...$this->rebaseModel(type: $type, model: $model, from: $from, to: $to)];
            }

            foreach (TranslatableFieldMap::LOCALIZED_SETTINGS as $settingKey => $setting) {
                $summary[$settingKey] = ['label' => $setting['label'], 'kept' => 0, 'updated' => 0, 'copied' => $this->rebaseLocalizedSetting(settingKey: $settingKey, fields: $setting['fields'], from: $from, to: $to), 'renamed' => 0];
            }

            return $summary;
        });
    }

    /** @return array{kept: int, updated: int, copied: int, renamed: int} */
    private function rebaseModel(string $type, array $model, string $from, string $to): array
    {
        $counts = ['kept' => 0, 'updated' => 0, 'copied' => 0, 'renamed' => 0];

        foreach ($model['fields'] as $column => $keys) {
            if (! Schema::hasColumn($model['table'], $column)) {
                continue;
            }

            $primaryKey = $keys[0];
            $counts['kept'] += $this->insertMissingRows(type: $type, model: $model, column: $column, key: $primaryKey, locale: $from);

            if (array_key_exists('unique', $model)) {
                $counts['renamed'] += $this->renameDuplicates(type: $type, model: $model, column: $column, key: $primaryKey, locale: $to);
                $this->copyRowsIntoBase(type: $type, model: $model, column: $column, key: $primaryKey, locale: $to, assignedValue: self::PARKED_VALUE);
            }

            foreach (array_reverse($keys) as $key) {
                $counts['updated'] += $this->copyRowsIntoBase(type: $type, model: $model, column: $column, key: $key, locale: $to);
            }

            $counts['copied'] += $this->insertMissingRows(type: $type, model: $model, column: $column, key: $primaryKey, locale: $to, alsoMissingKeys: $keys);
        }

        return $counts;
    }

    private function renameDuplicates(string $type, array $model, string $column, string $key, string $locale): int
    {
        $scopeColumns = array_values(array_filter($model['unique'], fn (string $scopeColumn): bool => Schema::hasColumn($model['table'], $scopeColumn)));
        $rows = $this->resultingValues(type: $type, model: $model, column: $column, key: $key, locale: $locale, scopeColumns: $scopeColumns);
        $takenByScope = [];
        $groups = [];

        foreach ($rows as $row) {
            $scope = $this->scopeSignature(row: $row, scopeColumns: $scopeColumns);
            $normalized = $this->normalizedName(value: $row['value']);
            $takenByScope[$scope][$normalized] = true;
            $groups[$scope][$normalized][] = $row;
        }

        $renamed = 0;

        foreach ($groups as $scope => $sameNameGroups) {
            foreach ($sameNameGroups as $duplicates) {
                foreach (array_slice($duplicates, 1) as $duplicate) {
                    $uniqueName = $this->nextFreeName(value: $duplicate['value'], locale: $locale, taken: $takenByScope[$scope]);
                    $takenByScope[$scope][$this->normalizedName(value: $uniqueName)] = true;
                    $this->writeTargetValue(type: $type, model: $model, id: $duplicate['id'], key: $key, locale: $locale, value: $uniqueName);
                    $renamed++;
                }
            }
        }

        return $renamed;
    }

    /** @return list<array{id: int, value: string, scope: array<string, mixed>}> */
    private function resultingValues(string $type, array $model, string $column, string $key, string $locale, array $scopeColumns): array
    {
        $store = self::STORE_COLUMNS[$model['store']];

        return DB::table($model['table'].' as base')
            ->leftJoin($model['store'].' as entry', function ($join) use ($store, $type, $locale, $key): void {
                $join->on('entry.'.$store['id'], '=', 'base.id')
                    ->where('entry.'.$store['type'], '=', $type)
                    ->where('entry.locale', '=', $locale)
                    ->where('entry.key', '=', $key);

                if ($store['draft'] !== null) {
                    $join->where('entry.'.$store['draft'], '=', 0);
                }
            })
            ->select(['base.id', 'base.'.$column.' as main_value', 'entry.value as target_value', ...array_map(fn (string $scopeColumn): string => 'base.'.$scopeColumn, $scopeColumns)])
            ->orderBy('base.id')
            ->get()
            ->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'value' => (string) (($row->target_value ?? '') !== '' ? $row->target_value : ($row->main_value ?? '')),
                'scope' => array_combine($scopeColumns, array_map(fn (string $scopeColumn) => $row->{$scopeColumn}, $scopeColumns)),
            ])
            ->filter(fn (array $row): bool => trim($row['value']) !== '')
            ->values()
            ->all();
    }

    private function scopeSignature(array $row, array $scopeColumns): string
    {
        return $scopeColumns === [] ? 'global' : json_encode(array_map(fn ($value) => (string) $value, $row['scope']));
    }

    private function normalizedName(string $value): string
    {
        return mb_strtolower(trim($value));
    }

    private function nextFreeName(string $value, string $locale, array $taken): string
    {
        $base = trim($value).'-'.$locale;
        $candidate = $base;
        $counter = 2;

        while (isset($taken[$this->normalizedName(value: $candidate)])) {
            $candidate = $base.'-'.$counter;
            $counter++;
        }

        return $candidate;
    }

    private function writeTargetValue(string $type, array $model, int $id, string $key, string $locale, string $value): void
    {
        $store = self::STORE_COLUMNS[$model['store']];
        $match = [$store['type'] => $type, $store['id'] => $id, 'locale' => $locale, 'key' => $key];

        if ($store['draft'] !== null) {
            $match[$store['draft']] = 0;
        }

        DB::table($model['store'])->updateOrInsert($match, ['value' => $value]);
    }

    private function insertMissingRows(string $type, array $model, string $column, string $key, string $locale, array $alsoMissingKeys = []): int
    {
        $store = self::STORE_COLUMNS[$model['store']];
        $keyExpression = $key === TranslatableFieldMap::KEY_FROM_ROW ? 'base.`key`' : '?';
        $keyBindings = $key === TranslatableFieldMap::KEY_FROM_ROW ? [] : [$key];
        $existingKeys = array_values(array_unique([$key, ...$alsoMissingKeys]));
        $existingKeyCondition = $key === TranslatableFieldMap::KEY_FROM_ROW
            ? 'entry.`key` = base.`key`'
            : 'entry.`key` IN ('.implode(', ', array_fill(0, count($existingKeys), '?')).')';
        $existingKeyBindings = $key === TranslatableFieldMap::KEY_FROM_ROW ? [] : $existingKeys;
        $draftColumn = $store['draft'] !== null ? ', `'.$store['draft'].'`' : '';
        $draftValue = $store['draft'] !== null ? ', 0' : '';
        $draftCondition = $store['draft'] !== null ? ' AND entry.`'.$store['draft'].'` = 0' : '';

        $sql = 'INSERT INTO `'.$model['store'].'` (`'.$store['type'].'`, `'.$store['id'].'`, `locale`, `key`, `value`'.$draftColumn.')'
            .' SELECT ?, base.`id`, ?, '.$keyExpression.', base.`'.$column.'`'.$draftValue
            .' FROM `'.$model['table'].'` AS base'
            .' WHERE base.`'.$column.'` IS NOT NULL AND base.`'.$column.'` <> \'\''
            .' AND NOT EXISTS (SELECT 1 FROM `'.$model['store'].'` AS entry WHERE entry.`'.$store['type'].'` = ? AND entry.`'.$store['id'].'` = base.`id`'
            .' AND entry.`locale` = ? AND '.$existingKeyCondition.$draftCondition.')';

        return DB::affectingStatement($sql, [$type, $locale, ...$keyBindings, $type, $locale, ...$existingKeyBindings]);
    }

    private function copyRowsIntoBase(string $type, array $model, string $column, string $key, string $locale, string $assignedValue = self::COPIED_VALUE): int
    {
        $store = self::STORE_COLUMNS[$model['store']];
        $keyCondition = $key === TranslatableFieldMap::KEY_FROM_ROW ? 'entry.`key` = base.`key`' : 'entry.`key` = ?';
        $keyBindings = $key === TranslatableFieldMap::KEY_FROM_ROW ? [] : [$key];
        $draftCondition = $store['draft'] !== null ? ' AND entry.`'.$store['draft'].'` = 0' : '';

        $sql = 'UPDATE `'.$model['table'].'` AS base'
            .' JOIN `'.$model['store'].'` AS entry ON entry.`'.$store['type'].'` = ? AND entry.`'.$store['id'].'` = base.`id`'
            .' AND entry.`locale` = ? AND '.$keyCondition.$draftCondition
            .' SET base.`'.$column.'` = '.$assignedValue
            .' WHERE entry.`value` IS NOT NULL AND entry.`value` <> \'\' AND (base.`'.$column.'` IS NULL OR base.`'.$column.'` <> entry.`value`)';

        return DB::affectingStatement($sql, [$type, $locale, ...$keyBindings]);
    }

    private function rebaseLocalizedSetting(string $settingKey, array $fields, string $from, string $to): int
    {
        $storedValue = DB::table(self::SETTINGS_TABLE)->where('type', $settingKey)->value('value');
        $setting = is_string($storedValue) ? json_decode($storedValue, true) : null;

        if (! is_array($setting)) {
            return 0;
        }

        $copied = 0;

        foreach ($fields as $field) {
            $values = is_array($setting[$field] ?? null) ? $setting[$field] : [];

            if (trim((string) ($values[$to] ?? '')) !== '') {
                continue;
            }

            $sourceValue = $this->firstFilledValue(values: $values, preferredLocale: $from);

            if ($sourceValue === null) {
                continue;
            }

            $setting[$field] = [...$values, $to => $sourceValue];
            $copied++;
        }

        if ($copied > 0) {
            DB::table(self::SETTINGS_TABLE)->where('type', $settingKey)->update(['value' => json_encode($setting)]);
        }

        return $copied;
    }

    private function firstFilledValue(array $values, string $preferredLocale): ?string
    {
        foreach ([$values[$preferredLocale] ?? null, ...array_values($values)] as $value) {
            if (trim((string) $value) !== '') {
                return (string) $value;
            }
        }

        return null;
    }
}
