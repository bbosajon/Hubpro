<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const BACKUP_CHUNK = 1000;

    private const SLUG_MAX_LENGTH = 255;

    private const SLUG_BASE_MAX_LENGTH = 240;

    private const DENY_ALL_HTACCESS = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";

    private const SLUG_SOURCES = [
        'blogs' => 'title',
        'blog_categories' => 'name',
    ];

    private const TRANSLATION_INDEX = 'blog_translations_translation_type_translation_id_locale_index';

    private const SEO_BLOG_INDEX = 'blog_seos_blog_id_index';

    private const BLOG_CATEGORY_INDEX = 'blogs_category_id_index';

    private array $backupChunkNumbers = [];

    public function up(): void
    {
        foreach (self::SLUG_SOURCES as $table => $sourceColumn) {
            $this->rebuildSlugColumn(table: $table, sourceColumn: $sourceColumn);
        }

        $this->addTranslationIndex();
        $this->rebuildSeoBlogKey();
        $this->addBlogCategoryIndex();
    }

    public function down(): void
    {
        foreach (array_keys(self::SLUG_SOURCES) as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'slug')) {
                continue;
            }

            if ($this->indexExists($table, $this->slugIndexName($table))) {
                DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$this->slugIndexName($table)}`");
            }

            if ($this->columnInfo($table, 'slug')?->column_data_type === 'varchar') {
                DB::statement("ALTER TABLE `{$table}` MODIFY `slug` MEDIUMTEXT NOT NULL");
            }
        }

        if (Schema::hasTable('blog_translations') && $this->indexExists('blog_translations', self::TRANSLATION_INDEX)) {
            DB::statement('ALTER TABLE `blog_translations` DROP INDEX `'.self::TRANSLATION_INDEX.'`');
        }

        if (Schema::hasTable('blog_seos') && Schema::hasColumn('blog_seos', 'blog_id')) {
            if ($this->indexExists('blog_seos', self::SEO_BLOG_INDEX)) {
                DB::statement('ALTER TABLE `blog_seos` DROP INDEX `'.self::SEO_BLOG_INDEX.'`');
            }

            if ($this->columnInfo('blog_seos', 'blog_id')?->column_data_type === 'bigint') {
                DB::statement('ALTER TABLE `blog_seos` MODIFY `blog_id` INT(11) NOT NULL');
            }
        }

        if (Schema::hasTable('blogs') && $this->indexExists('blogs', self::BLOG_CATEGORY_INDEX)) {
            DB::statement('ALTER TABLE `blogs` DROP INDEX `'.self::BLOG_CATEGORY_INDEX.'`');
        }
    }

    private function rebuildSlugColumn(string $table, string $sourceColumn): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'slug') || ! Schema::hasColumn($table, $sourceColumn)) {
            Log::warning("{$table}: slug rebuild skipped, table or column missing");

            return;
        }

        $uniqueIndex = $this->slugIndexName($table);
        $isVarchar = $this->columnInfo($table, 'slug')?->column_data_type === 'varchar';
        $hasUniqueIndex = $this->indexExists($table, $uniqueIndex);

        if ($isVarchar && $hasUniqueIndex) {
            return;
        }

        $longestSlug = (int) DB::table($table)->max(DB::raw('CHAR_LENGTH(`slug`)'));

        if ($longestSlug > self::SLUG_MAX_LENGTH) {
            Log::warning("{$table}: slug kept as text without unique index, longest slug is {$longestSlug} characters");

            return;
        }

        $canAddUniqueIndex = ! $hasUniqueIndex && $this->fillEmptySlugs(table: $table, sourceColumn: $sourceColumn);

        $duplicateSlugCount = $canAddUniqueIndex ? $this->duplicateSlugCount($table) : 0;

        if ($duplicateSlugCount > 0) {
            Log::warning("{$table}: unique slug index skipped, {$duplicateSlugCount} duplicate slug values remain");

            $canAddUniqueIndex = false;
        }

        $alterations = [];

        if (! $isVarchar) {
            $alterations[] = 'MODIFY `slug` VARCHAR('.self::SLUG_MAX_LENGTH.') NOT NULL';
        }

        if ($canAddUniqueIndex) {
            $alterations[] = "ADD UNIQUE `{$uniqueIndex}` (`slug`)";
        }

        if ($alterations === []) {
            return;
        }

        $this->applyConstraint(
            table: $table,
            constraint: $uniqueIndex,
            alteration: fn () => DB::statement("ALTER TABLE `{$table}` ".implode(', ', $alterations)),
        );
    }

    private function fillEmptySlugs(string $table, string $sourceColumn): bool
    {
        $generatedSlugs = [];

        $isBackedUp = $this->backUpInChunks(
            rows: DB::table($table)->where(fn (Builder $query) => $query->whereNull('slug')->orWhereRaw("TRIM(`slug`) = ''")),
            table: $table,
            change: function (Collection $chunk) use ($table, $sourceColumn, &$generatedSlugs): void {
                foreach ($chunk as $row) {
                    $slug = $this->uniqueSlug(table: $table, source: (string) $row->{$sourceColumn}, rowId: (int) $row->id, generatedSlugs: $generatedSlugs);

                    DB::table($table)->where('id', $row->id)->update(['slug' => $slug]);

                    $generatedSlugs[] = $slug;

                    Log::info("{$table}: generated slug for empty row", ['id' => $row->id, 'slug' => $slug]);
                }
            },
        );

        if (! $isBackedUp) {
            Log::warning("{$table}: empty slugs kept and unique slug index skipped, backup failed", ['generated' => count($generatedSlugs)]);

            return false;
        }

        return true;
    }

    private function uniqueSlug(string $table, string $source, int $rowId, array $generatedSlugs): string
    {
        $base = Str::limit(Str::slug($source, '-'), self::SLUG_BASE_MAX_LENGTH, '');
        $base = trim($base === '' ? (string) $rowId : $base, '-');
        $candidate = $base;
        $suffix = 1;

        while (in_array($candidate, $generatedSlugs, true) || DB::table($table)->where('slug', $candidate)->exists()) {
            $suffix++;
            $candidate = $base.'-'.$suffix;
        }

        return $candidate;
    }

    private function duplicateSlugCount(string $table): int
    {
        return DB::table($table)
            ->select('slug')
            ->groupBy('slug')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();
    }

    private function addTranslationIndex(): void
    {
        if (! Schema::hasTable('blog_translations')
            || ! Schema::hasColumns('blog_translations', ['translation_type', 'translation_id', 'locale'])) {
            Log::warning('blog_translations: composite index skipped, table or column missing');

            return;
        }

        if ($this->indexExists('blog_translations', self::TRANSLATION_INDEX)) {
            return;
        }

        $this->applyConstraint(
            table: 'blog_translations',
            constraint: self::TRANSLATION_INDEX,
            alteration: fn () => DB::statement('ALTER TABLE `blog_translations` ADD INDEX `'.self::TRANSLATION_INDEX.'` (`translation_type`, `translation_id`, `locale`)'),
        );
    }

    private function rebuildSeoBlogKey(): void
    {
        if (! Schema::hasTable('blog_seos') || ! Schema::hasColumn('blog_seos', 'blog_id')) {
            Log::warning('blog_seos: blog_id key skipped, table or column missing');

            return;
        }

        $column = $this->columnInfo('blog_seos', 'blog_id');
        $isBigUnsigned = $column?->column_data_type === 'bigint' && str_contains((string) $column->column_type, 'unsigned');
        $alterations = [];

        if (! $isBigUnsigned) {
            $negativeIds = DB::table('blog_seos')->where('blog_id', '<', 0)->count();

            if ($negativeIds > 0) {
                Log::warning("blog_seos: blog_id kept as {$column?->column_type}, {$negativeIds} rows hold a negative blog_id");
            } else {
                $alterations[] = 'MODIFY `blog_id` BIGINT UNSIGNED NOT NULL';
            }
        }

        if (! $this->indexExists('blog_seos', self::SEO_BLOG_INDEX)) {
            $alterations[] = 'ADD INDEX `'.self::SEO_BLOG_INDEX.'` (`blog_id`)';
        }

        if ($alterations === []) {
            return;
        }

        $this->applyConstraint(
            table: 'blog_seos',
            constraint: self::SEO_BLOG_INDEX,
            alteration: fn () => DB::statement('ALTER TABLE `blog_seos` '.implode(', ', $alterations)),
        );
    }

    private function addBlogCategoryIndex(): void
    {
        if (! Schema::hasTable('blogs') || ! Schema::hasColumn('blogs', 'category_id')) {
            Log::warning('blogs: category_id index skipped, table or column missing');

            return;
        }

        if ($this->indexExists('blogs', self::BLOG_CATEGORY_INDEX)) {
            return;
        }

        $this->applyConstraint(
            table: 'blogs',
            constraint: self::BLOG_CATEGORY_INDEX,
            alteration: fn () => DB::statement('ALTER TABLE `blogs` ADD INDEX `'.self::BLOG_CATEGORY_INDEX.'` (`category_id`)'),
        );
    }

    private function slugIndexName(string $table): string
    {
        return "{$table}_slug_unique";
    }

    private function columnInfo(string $table, string $column): ?object
    {
        return DB::selectOne(
            'SELECT c.data_type AS column_data_type, c.column_type AS column_type FROM information_schema.columns AS c WHERE c.table_schema = DATABASE() AND c.table_name = ? AND c.column_name = ?',
            [$table, $column]
        );
    }

    private function indexExists(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains('name', $name);
    }

    private function backUpInChunks(Builder $rows, string $table, Closure $change): bool
    {
        $isBackedUp = true;

        $rows->chunkById(
            count: self::BACKUP_CHUNK,
            callback: function (Collection $chunk) use ($table, $change, &$isBackedUp): bool {
                if (! $this->backupRows(table: $table, rows: $chunk)) {
                    $isBackedUp = false;

                    return false;
                }

                $change($chunk);

                return true;
            },
            column: 'id',
        );

        return $isBackedUp;
    }

    private function backupRows(string $table, Collection $rows): bool
    {
        $directory = storage_path('app/db-backups/migrations/'.pathinfo(__FILE__, PATHINFO_FILENAME));
        $chunkNumber = $this->backupChunkNumbers[$table] = ($this->backupChunkNumbers[$table] ?? 0) + 1;
        $path = $directory.'/'.implode('-', [DB::getDatabaseName(), $table, now()->format('YmdHis'), Str::random(16), $chunkNumber]).'.json';
        $temporaryPath = $path.'.tmp';
        $rowIds = $rows->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all();

        try {
            $this->protectBackupDirectory(directory: dirname($directory, 2));
            $this->protectBackupDirectory(directory: $directory);

            $json = json_encode($rows->map(fn (object $row): array => (array) $row)->values()->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

            if ($json === false) {
                throw new RuntimeException('rows could not be encoded: '.json_last_error_msg());
            }

            if (File::put($temporaryPath, $json) !== strlen($json)) {
                throw new RuntimeException("{$temporaryPath} was not written in full");
            }

            if (! rename($temporaryPath, $path)) {
                throw new RuntimeException("{$temporaryPath} could not be moved into place");
            }

            $writtenIds = collect(json_decode(File::get($path), true))->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all();
        } catch (Throwable $exception) {
            File::delete($temporaryPath);

            Log::warning("Migration backup of {$table} failed: {$exception->getMessage()}", ['path' => $path]);

            return false;
        }

        if ($writtenIds !== $rowIds) {
            Log::warning("Migration backup of {$table} could not be verified", ['path' => $path]);

            return false;
        }

        Log::info("Migration backup of {$table} written", ['path' => $path, 'rows' => count($rowIds)]);

        return true;
    }

    private function protectBackupDirectory(string $directory): void
    {
        File::ensureDirectoryExists($directory);

        foreach (['.htaccess' => self::DENY_ALL_HTACCESS, 'index.html' => ''] as $file => $contents) {
            if (! File::exists($directory.'/'.$file) && File::put($directory.'/'.$file, $contents) === false) {
                throw new RuntimeException("{$directory}/{$file} could not be written");
            }
        }
    }

    private function applyConstraint(string $table, string $constraint, Closure $alteration): bool
    {
        try {
            $alteration();
        } catch (QueryException $exception) {
            Log::warning("Constraint {$constraint} on {$table} skipped: {$exception->getMessage()}");

            return false;
        }

        return true;
    }
};
