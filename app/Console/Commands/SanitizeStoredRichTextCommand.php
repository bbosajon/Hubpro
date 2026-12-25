<?php

namespace App\Console\Commands;

use App\Services\New\RichTextSanitizeService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SanitizeStoredRichTextCommand extends Command
{
    protected $signature = 'richtext:sanitize
        {--table= : Table that holds the rich text}
        {--column= : Column that holds the rich text}
        {--key=id : Primary key column of the table}
        {--where=* : Only rows matching column=value; repeat it to combine conditions}
        {--all : Every stored product, auction and blog description}
        {--fix : Write the sanitised values after backing up the originals}';

    protected $description = 'Report, or with --fix clean, stored rich text that the HTML allowlist would change';

    public function handle(RichTextSanitizeService $richTextSanitizeService): int
    {
        $write = (bool) $this->option('fix');

        if ($this->option('all')) {
            foreach ($richTextSanitizeService->getStoredDescriptionTargets() as $target) {
                $this->sanitizeTarget(service: $richTextSanitizeService, table: $target['table'], column: $target['column'], key: 'id', where: $target['where'], write: $write);
            }

            return self::SUCCESS;
        }

        $table = (string) $this->option('table');
        $column = (string) $this->option('column');

        if ($table === '' || $column === '') {
            $this->error('Use --all, or give both --table and --column.');

            return self::INVALID;
        }

        try {
            $where = $this->parseWhere();
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return $this->sanitizeTarget(service: $richTextSanitizeService, table: $table, column: $column, key: (string) $this->option('key'), where: $where, write: $write);
    }

    private function sanitizeTarget(RichTextSanitizeService $service, string $table, string $column, string $key, array $where, bool $write): int
    {
        try {
            $result = $service->run(table: $table, column: $column, key: $key, write: $write, where: $where);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $scope = $where === [] ? '' : ' ('.implode(', ', array_map(fn (string $column, string $value): string => "{$column}={$value}", array_keys($where), $where)).')';

        $this->info("{$table}.{$column}{$scope}: scanned {$result['scanned']} rows, {$result['changed']} ".($write ? 'rewritten.' : 'would change.'));

        if ($write && $result['changed'] > 0) {
            $this->info("Originals saved in {$result['backup_table']}.");
        }

        if (! $write && $result['changed'] > 0) {
            $this->line('Dry run: nothing written. Add --fix to apply.');
        }

        return self::SUCCESS;
    }

    private function parseWhere(): array
    {
        $where = [];

        foreach ((array) $this->option('where') as $condition) {
            [$column, $value] = array_pad(explode('=', (string) $condition, 2), 2, null);

            if (trim((string) $column) === '' || $value === null) {
                throw new InvalidArgumentException('The where option must look like column=value.');
            }

            $where[$column] = $value;
        }

        return $where;
    }
}
