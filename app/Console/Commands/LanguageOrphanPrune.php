<?php

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class LanguageOrphanPrune extends Command
{
    protected $signature = 'lang:prune-orphans
                            {--fix : Write the pruned language files}
                            {--keep-single-word : Keep one-word keys, which are the likeliest to arrive from a database value}
                            {--no-db-check : Skip the database cross-check (faster, but will delete keys reached only through translate($row->column))}
                            {--records : Also drop keys that are catalogue rows (category, brand or product names) with no literal call site}
                            {--show= : How many orphans to list (default 40)}';

    protected $description = 'Remove translation keys whose text appears nowhere in the project';

    private const CALL_PATTERN = '/(?<!->)(?<!::)\btranslate\s*\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/';

    private const LOCALE_FILES = ['messages.php', 'new-messages.php'];

    public function handle(): int
    {
        $english = $this->load('en');
        if ($english === []) {
            $this->error('resources/lang/en/messages.php is empty or unreadable.');

            return self::FAILURE;
        }

        $candidates = [];
        foreach (array_keys($english) as $key) {
            $candidates[(string) $key] = true;
        }

        $called = $this->literalCallSites();
        foreach (array_keys($called) as $key) {
            unset($candidates[$key]);
        }
        $this->line(sprintf('%d key(s), %d reached by a literal call, %d to check by content.',
            count($english), count($called), count($candidates)));

        $recordOrphans = $this->option('records') ? $this->catalogueRowKeys($called) : [];

        $candidates = $this->dropTextFoundAnywhere($candidates);

        $dynamic = $this->dynamicValueKeys();
        $reachedByValue = 0;
        foreach (array_keys($candidates) as $key) {
            if (isset($dynamic[$key])) {
                unset($candidates[$key]);
                $reachedByValue++;
            }
        }
        if ($reachedByValue > 0) {
            $this->line("Kept {$reachedByValue} key(s) a snake_case value in the source resolves to — reached through translate(\$row->column).");
        }

        if (! $this->option('no-db-check')) {
            $protected = $this->protectDatabaseValues($candidates);
            if ($protected > 0) {
                $this->line("Kept {$protected} key(s) that match a live database value — reached through translate(\$row->column).");
            }
        }

        if ($this->option('keep-single-word')) {
            $kept = 0;
            foreach (array_keys($candidates) as $key) {
                if (! str_contains(trim($key), ' ')) {
                    unset($candidates[$key]);
                    $kept++;
                }
            }
            $this->line("Kept {$kept} one-word key(s) that could arrive from a database value.");
        }

        if ($recordOrphans !== []) {
            $this->line(sprintf('%d catalogue row(s) (category, brand or product names) queued for removal.', count($recordOrphans)));
            $candidates += $recordOrphans;
        }

        $orphans = array_keys($candidates);
        sort($orphans);

        if ($orphans === []) {
            $this->info('No orphans found.');

            return self::SUCCESS;
        }

        $show = (int) ($this->option('show') ?: 40);
        foreach (array_slice($orphans, 0, $show) as $one) {
            $this->line('    '.mb_substr($one, 0, 100));
        }
        if (count($orphans) > $show) {
            $this->line('    ... and '.(count($orphans) - $show).' more');
        }

        $removed = $this->prune($orphans, (bool) $this->option('fix'));

        $this->newLine();
        $this->info($this->option('fix')
            ? sprintf('Pruned %d orphan key(s), %d row(s) across the locales.', count($orphans), $removed)
            : sprintf('Found %d orphan key(s) (%d row(s) across the locales). Re-run with --fix to apply.', count($orphans), $removed));

        return self::SUCCESS;
    }

    /** @return array<string,true> */
    private function literalCallSites(): array
    {
        $called = [];
        foreach ($this->projectFiles(['php']) as $path) {
            $source = file_get_contents($path);
            if ($source === false || ! str_contains($source, 'translate(')) {
                continue;
            }
            if (! preg_match_all(self::CALL_PATTERN, $source, $matches, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $match) {
                $literal = $match[1] === "'"
                    ? str_replace(['\\\\', "\\'"], ['\\', "'"], $match[2])
                    : $match[2];

                $called[$literal] = true;
                $called[normalizeTranslationKey($literal)] = true;
            }
        }

        return $called;
    }

    /** @return array<string,true> */
    private function dynamicValueKeys(): array
    {
        $reached = [];
        foreach ($this->projectFiles(['php', 'js', 'json']) as $path) {
            $source = file_get_contents($path);
            if ($source === false) {
                continue;
            }
            if (! preg_match_all('/([\'"])([a-z][a-z0-9]*(?:_[a-z0-9]+)+)\1/', $source, $matches, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($matches as $match) {
                $reached[normalizeTranslationKey($match[2])] = true;
            }
        }

        return $reached;
    }

    /**
     * @param  array<string,true>  $candidates
     * @return array<string,true>
     */
    private function dropTextFoundAnywhere(array $candidates): array
    {
        foreach ($this->projectFiles(['php', 'js', 'json', 'vue', 'jsx', 'blade.php']) as $path) {
            if ($candidates === []) {
                break;
            }
            $source = file_get_contents($path);
            if ($source === false) {
                continue;
            }
            foreach (array_keys($candidates) as $key) {
                if ($key !== '' && str_contains($source, $key)) {
                    unset($candidates[$key]);
                }
            }
        }

        return $candidates;
    }

    private const DYNAMIC_VALUE_COLUMNS = [
        'order_status', 'status', 'auction_current_status', 'input_name', 'type',
        'payment_method', 'payment_status', 'address_type', 'condition', 'item_condition',
        'transaction_type', 'product_type', 'login_medium', 'delivery_type', 'refund_status', 'module_type',
    ];

    /** @param  array<string,true>  $candidates */
    private function protectDatabaseValues(array &$candidates): int
    {
        try {
            $schema = config('database.connections.'.config('database.default').'.database');
            $columns = DB::select(
                'SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND COLUMN_NAME IN ('
                .implode(',', array_fill(0, count(self::DYNAMIC_VALUE_COLUMNS), '?')).')',
                array_merge([$schema], self::DYNAMIC_VALUE_COLUMNS)
            );
        } catch (\Throwable $e) {
            $this->warn('Database unreachable — skipping the dynamic-value cross-check. Keys reached only through translate($row->column) may be reported as orphans.');

            return 0;
        }

        $live = [];
        foreach ($columns as $column) {
            try {
                $rows = DB::select("SELECT DISTINCT `{$column->c}` v FROM `{$column->t}` WHERE `{$column->c}` IS NOT NULL AND `{$column->c}` <> '' LIMIT 300");
            } catch (\Throwable $e) {
                continue;
            }
            foreach ($rows as $row) {
                if (is_string($row->v) && mb_strlen($row->v) <= 120) {
                    $live[mb_strtolower(trim(str_replace('_', ' ', $row->v)))] = true;
                }
            }
        }

        $rescued = 0;
        foreach (array_keys($candidates) as $key) {
            if (isset($live[mb_strtolower(trim($key))])) {
                unset($candidates[$key]);
                $rescued++;
            }
        }

        return $rescued;
    }

    /**
     * @param  array<string,true>  $called
     * @return array<string,true>
     */
    private function catalogueRowKeys(array $called): array
    {
        $names = [];
        foreach (['categories', 'brands', 'products', 'attributes', 'units', 'colors', 'tags'] as $table) {
            foreach (['name', 'title'] as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                foreach (DB::table($table)->distinct()->whereNotNull($column)->pluck($column) as $value) {
                    if (is_string($value) && trim($value) !== '') {
                        $names[mb_strtolower(trim($value))] = true;
                    }
                }
            }
        }

        $addonSettingValues = Schema::hasColumn('addon_settings', 'live_values')
            ? DB::table('addon_settings')->pluck('live_values')
            : [];

        foreach ($addonSettingValues as $blob) {
            $decoded = is_string($blob) ? json_decode($blob, true) : $blob;
            if (! is_array($decoded)) {
                continue;
            }
            foreach (array_keys($decoded) as $field) {
                $label = trim(str_replace('_', ' ', (string) $field));
                if ($label !== '') {
                    $names[mb_strtolower($label)] = true;
                }
            }
        }

        if ($names === []) {
            return [];
        }

        $found = [];
        foreach (array_keys($this->load('en')) as $key) {
            $key = (string) $key;
            if (isset($called[$key])) {
                continue;
            }
            if (isset($names[mb_strtolower(trim($key))])) {
                $found[$key] = true;
            }
        }

        return $found;
    }

    /** @param  array<int,string>  $orphans */
    private function prune(array $orphans, bool $fix): int
    {
        return withLanguageFileLock(function () use ($orphans, $fix): int {
            $drop = array_flip($orphans);
            $removed = 0;

            foreach ($this->locales() as $locale) {
                foreach (self::LOCALE_FILES as $file) {
                    $path = base_path("resources/lang/$locale/$file");
                    if (! is_file($path)) {
                        continue;
                    }

                    $messages = include $path;
                    if (! is_array($messages)) {
                        continue;
                    }

                    $kept = [];
                    $changed = 0;
                    foreach ($messages as $key => $value) {
                        if (isset($drop[(string) $key])) {
                            $changed++;

                            continue;
                        }
                        $kept[(string) $key] = $value;
                    }

                    $removed += $changed;

                    if ($fix && $changed > 0) {
                        $contents = "<?php\n\nreturn [\n";
                        foreach ($kept as $key => $value) {
                            $contents .= '    '.exportLanguageFileEntry((string) $key, (string) $value);
                        }
                        writeLanguageFileContents(path: $path, contents: $contents."];\n");
                    }
                }
            }

            return $removed;
        });
    }

    /**
     * @param  array<int,string>  $extensions
     * @return iterable<string>
     */
    private function projectFiles(array $extensions): iterable
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(base_path(), FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $file) {
            $path = $file->getPathname();

            if ($file->isDir()) {
                continue;
            }
            if (str_starts_with($path, base_path('vendor').'/')
                || str_starts_with($path, base_path('storage').'/')
                || str_starts_with($path, base_path('resources/lang').'/')
                || preg_match('#/(json|lang)/[^/]*/?lang/#', $path)
                || str_contains($path, '/node_modules/')
                || str_contains($path, '/.git/')) {
                continue;
            }
            if (str_ends_with($path, '.min.js')) {
                continue;
            }

            foreach ($extensions as $extension) {
                if (str_ends_with($path, '.'.$extension)) {
                    yield $path;

                    continue 2;
                }
            }
        }
    }

    /** @return array<int,string> */
    private function locales(): array
    {
        return array_map('basename', glob(base_path('resources/lang/*'), GLOB_ONLYDIR));
    }

    /** @return array<string,mixed> */
    private function load(string $locale): array
    {
        $messages = [];
        foreach (self::LOCALE_FILES as $file) {
            $path = base_path("resources/lang/$locale/$file");
            if (is_file($path)) {
                $loaded = include $path;
                if (is_array($loaded)) {
                    $messages += $loaded;
                }
            }
        }

        return $messages;
    }
}
