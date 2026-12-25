<?php

namespace App\Console\Commands;

use App\Services\New\Language\LanguageCodeConversionService;
use Illuminate\Console\Command;

class LanguageCodeConvert extends Command
{
    protected $signature = 'lang:convert-codes {--fix : Rename the stored languages, their files and every code reference}';

    protected $description = 'Report, and with --fix convert, country-style language codes to standard language codes';

    private const TABLE_HEADERS = ['From', 'To', 'Name', 'Reason'];

    public function handle(LanguageCodeConversionService $conversionService): int
    {
        $map = $conversionService->buildLegacyCodeMap();

        if ($map === []) {
            $this->info('Every stored language already uses a standard language code.');

            return self::SUCCESS;
        }

        $this->table(self::TABLE_HEADERS, $this->tableRows(entries: $map));

        if (! $this->option('fix')) {
            $this->line('Report only. Run with --fix to convert.');

            return self::SUCCESS;
        }

        $result = $conversionService->convertAll();

        $this->info(count($result['converted']).' converted.');

        if ($result['converted'] !== []) {
            $this->table(self::TABLE_HEADERS, $this->tableRows(entries: $result['converted']));
        }

        if ($result['needs_review'] !== []) {
            $this->warn(count($result['needs_review']).' need review on the Language page.');
            $this->table(self::TABLE_HEADERS, $this->tableRows(entries: $result['needs_review']));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return array<int, array<int, string>> */
    private function tableRows(array $entries): array
    {
        return array_map(fn (array $entry): array => [
            (string) $entry['from'],
            (string) ($entry['to'] ?? '-'),
            (string) $entry['name'],
            (string) $entry['reason'],
        ], $entries);
    }
}
