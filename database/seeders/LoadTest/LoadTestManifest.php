<?php

namespace Database\Seeders\LoadTest;

use Illuminate\Support\Facades\File;

class LoadTestManifest
{
    private ?array $entries = null;

    public function __construct(
        private readonly string $connectionName,
        private readonly string $databaseName,
    ) {}

    public function baselineId(string $table): ?int
    {
        $entry = $this->entries()[$this->key($table)] ?? null;

        return $entry === null ? null : (int) $entry['baseline_id'];
    }

    public function seededTables(): array
    {
        $prefix = $this->scope().'.';
        $tables = [];

        foreach (array_keys($this->entries()) as $key) {
            if (str_starts_with($key, $prefix)) {
                $tables[] = substr($key, strlen($prefix));
            }
        }

        return $tables;
    }

    public function remember(string $table, int $baselineId): void
    {
        $entries = $this->entries();
        $entries[$this->key($table)] = ['baseline_id' => $baselineId, 'first_seeded_at' => now()->toDateTimeString()];

        $this->write($entries);
    }

    public function forget(string $table): void
    {
        $entries = $this->entries();
        unset($entries[$this->key($table)]);

        $this->write($entries);
    }

    private function entries(): array
    {
        if ($this->entries === null) {
            $path = $this->path();
            $this->entries = File::exists($path) ? (json_decode(File::get($path), true) ?: []) : [];
        }

        return $this->entries;
    }

    private function write(array $entries): void
    {
        $this->entries = $entries;
        File::ensureDirectoryExists(dirname($this->path()));
        File::put($this->path(), json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function key(string $table): string
    {
        return $this->scope().'.'.$table;
    }

    private function scope(): string
    {
        return $this->connectionName.'/'.$this->databaseName;
    }

    private function path(): string
    {
        return storage_path('app/'.config('load_test.manifest_path'));
    }
}
