<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use Database\Seeders\LoadTest\Scenario\BulkWriter;
use Database\Seeders\LoadTest\Scenario\Context;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\RandomSource;
use Database\Seeders\LoadTest\Scenario\Registry;
use Database\Seeders\LoadTest\Scenario\Timeline;
use Database\Seeders\LoadTest\Scenario\Vocabulary;
use Database\Seeders\LoadTest\Scenario\Volume;
use Illuminate\Database\Connection;

abstract class Builder
{
    protected const STORAGE_PUBLIC = 'public';

    protected const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    private const STEP_DELETE_CHUNK = 10000;

    protected readonly Volume $volume;

    protected readonly RandomSource $random;

    protected readonly Timeline $timeline;

    protected readonly BulkWriter $writer;

    protected readonly Registry $registry;

    protected readonly ImagePool $images;

    public function __construct(protected readonly Context $context)
    {
        $this->volume = $context->volume;
        $this->random = $context->random;
        $this->timeline = $context->timeline;
        $this->writer = $context->writer;
        $this->registry = $context->registry;
        $this->images = $context->images;
    }

    abstract public function name(): string;

    abstract public function primaryTable(): string;

    abstract public function tables(): array;

    abstract public function build(): void;

    public function isComplete(): bool
    {
        $steps = array_keys($this->steps());

        if ($steps === []) {
            return $this->registry->generatedCount($this->primaryTable()) > 0;
        }

        $markers = $this->readStepMarkers();

        foreach ($steps as $step) {
            if (! $this->isStepComplete(step: $step, markers: $markers)) {
                return false;
            }
        }

        return true;
    }

    protected function steps(): array
    {
        return [];
    }

    protected function buildMissingSteps(): void
    {
        $this->adoptStepsBuiltBeforeMarkers();

        foreach ($this->steps() as $step => $buildStep) {
            if ($this->isStepComplete(step: $step, markers: $this->readStepMarkers())) {
                continue;
            }

            $this->restartStep(step: $step);
            $buildStep();
            $this->writer->flushAll();
            $this->markStepComplete(step: $step);
        }
    }

    private function isStepComplete(string $step, ?array $markers): bool
    {
        $hasGeneratedRows = $this->registry->generatedCount($step) > 0;

        return $markers === null ? $hasGeneratedRows : $hasGeneratedRows && ($markers[$step]['is_complete'] ?? false) === true;
    }

    private function adoptStepsBuiltBeforeMarkers(): void
    {
        if ($this->readStepMarkers() !== null) {
            return;
        }

        $markers = [];

        foreach (array_keys($this->steps()) as $step) {
            if ($this->registry->generatedCount($step) > 0) {
                $markers[$step] = ['is_complete' => true];
            }
        }

        $this->writeStepMarkers(markers: $markers);
    }

    private function restartStep(string $step): void
    {
        $markers = $this->readStepMarkers() ?? [];

        foreach ($markers[$step]['started_after_ids'] ?? [] as $table => $lastIdBeforeStep) {
            $this->deleteRowsAfterId(table: $table, afterId: (int) $lastIdBeforeStep);
        }

        $markers[$step] = ['is_complete' => false, 'started_after_ids' => $this->getLastIdsOfTables()];
        $this->writeStepMarkers(markers: $markers);
    }

    private function markStepComplete(string $step): void
    {
        $markers = $this->readStepMarkers() ?? [];
        $markers[$step] = ['is_complete' => true];

        $this->writeStepMarkers(markers: $markers);
    }

    private function getLastIdsOfTables(): array
    {
        $lastIds = [];

        foreach ($this->tables() as $table) {
            if ($this->registry->tableExists(table: $table)) {
                $lastIds[$table] = $this->registry->maxId($table);
            }
        }

        return $lastIds;
    }

    private function deleteRowsAfterId(string $table, int $afterId): void
    {
        if (! $this->registry->tableExists(table: $table)) {
            return;
        }

        do {
            $deleted = $this->connection()->table($table)->where('id', '>', $afterId)->orderBy('id')->limit(self::STEP_DELETE_CHUNK)->delete();
        } while ($deleted > 0);
    }

    private function readStepMarkers(): ?array
    {
        return $this->registry->stepMarkers(builder: $this->name());
    }

    private function writeStepMarkers(array $markers): void
    {
        $this->registry->rememberStepMarkers(builder: $this->name(), markers: $markers);
    }

    public function plannedRowCount(): int
    {
        return 0;
    }

    protected function connection(): Connection
    {
        return $this->registry->connection();
    }

    protected function json(mixed $value): string
    {
        return json_encode($value, self::JSON_FLAGS);
    }

    protected function stamp(int $timestamp): string
    {
        return $this->timeline->format($timestamp);
    }

    protected function timestamps(int $createdAt, ?int $updatedAt = null): array
    {
        return ['created_at' => $this->stamp($createdAt), 'updated_at' => $this->stamp($updatedAt ?? $createdAt)];
    }

    protected function firstName(): string
    {
        return $this->random->pick(Vocabulary::FIRST_NAMES);
    }

    protected function lastName(): string
    {
        return $this->random->pick(Vocabulary::LAST_NAMES);
    }

    protected function phoneNumber(int $sequence, string $prefix): string
    {
        return $prefix.str_pad((string) $sequence, 8, '0', STR_PAD_LEFT);
    }

    protected function city(): array
    {
        return $this->random->pick(Vocabulary::CITIES);
    }

    protected function streetAddress(): string
    {
        return 'House '.$this->random->int(1, 220).', '.$this->random->pick(Vocabulary::STREETS);
    }

    protected function slugify(string $text, int $id): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));

        return $slug.'-'.base_convert((string) $id, 10, 36);
    }

    protected function imageEntries(array $fileNames): array
    {
        return array_map(static fn (string $name): array => ['image_name' => $name, 'storage' => self::STORAGE_PUBLIC], $fileNames);
    }

    protected function money(float $amount): float
    {
        return round($amount, 2);
    }
}
