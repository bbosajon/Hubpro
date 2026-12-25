<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\BusinessSettingService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class FulltextIndexCompactionTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const PREVIOUS_INDEX_VERSION = AdvancedSearchRecordService::INDEX_VERSION - 1;

    private const OPTIMIZE_STATEMENT_PREFIX = 'optimize table';

    private const OPTIMIZED_OUTPUT = 'Optimized the advanced search FULLTEXT index';

    private const VERSION_WRITE_PREFIXES = ['update', 'insert'];

    private mixed $originalIndexVersion = null;

    private bool $wasIndexEmpty = false;

    private bool $isCapturingStatements = false;

    private array $capturedStatements = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->originalIndexVersion = DB::table('business_settings')->where('type', BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION)->value('value');
        $this->wasIndexEmpty = DB::table('advanced_search_records')->doesntExist();

        DB::listen(function (QueryExecuted $query): void {
            if ($this->isCapturingStatements) {
                $this->capturedStatements[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });
    }

    protected function tearDown(): void
    {
        if ($this->originalIndexVersion === null) {
            DB::table('business_settings')->where('type', BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION)->delete();
        } else {
            DB::table('business_settings')->updateOrInsert(['type' => BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION], ['value' => $this->originalIndexVersion]);
        }

        if ($this->wasIndexEmpty) {
            DB::table('advanced_search_records')->delete();
        }

        $this->flushSettingCaches();

        parent::tearDown();
    }

    public function test_a_routine_full_rebuild_with_the_current_index_version_never_optimizes_the_table(): void
    {
        $this->storeIndexVersion(version: AdvancedSearchRecordService::INDEX_VERSION);

        $statements = $this->captureStatements(callback: fn () => $this->artisan('advanced-search:rebuild')
            ->doesntExpectOutputToContain(self::OPTIMIZED_OUTPUT)
            ->assertSuccessful()
            ->run());

        $this->assertSame([], $this->optimizeStatementPositions(statements: $statements));
        $this->assertNotSame([], $this->versionWritePositions(statements: $statements));
    }

    public static function upgradedIndexVersions(): array
    {
        return [
            'the previous index version' => [self::PREVIOUS_INDEX_VERSION],
            'no index version yet' => [null],
        ];
    }

    #[DataProvider('upgradedIndexVersions')]
    public function test_a_full_rebuild_that_upgrades_the_index_optimizes_the_table_once_before_storing_the_version(?int $storedVersion): void
    {
        $storedVersion === null ? $this->forgetIndexVersion() : $this->storeIndexVersion(version: $storedVersion);

        $statements = $this->captureStatements(callback: fn () => $this->artisan('advanced-search:rebuild')
            ->expectsOutputToContain(self::OPTIMIZED_OUTPUT)
            ->assertSuccessful()
            ->run());
        $optimizePositions = $this->optimizeStatementPositions(statements: $statements);
        $versionWritePositions = $this->versionWritePositions(statements: $statements);

        $this->assertCount(1, $optimizePositions);
        $this->assertStringContainsString('advanced_search_records', $statements[$optimizePositions[0]]['sql']);
        $this->assertNotSame([], $versionWritePositions);
        $this->assertLessThan(min($versionWritePositions), $optimizePositions[0]);
        $this->assertSame(
            AdvancedSearchRecordService::INDEX_VERSION,
            (int) DB::table('business_settings')->where('type', BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION)->value('value'),
        );
    }

    public function test_the_table_is_never_optimized_inside_an_open_transaction(): void
    {
        DB::beginTransaction();

        try {
            $statements = $this->captureStatements(callback: fn () => $this->assertFalse(app(AdvancedSearchRecordService::class)->optimizeFulltextIndex()));
        } finally {
            DB::rollBack();
        }

        $this->assertSame([], $this->optimizeStatementPositions(statements: $statements));
    }

    private function captureStatements(callable $callback): array
    {
        $this->capturedStatements = [];
        $this->isCapturingStatements = true;

        try {
            $callback();
        } finally {
            $this->isCapturingStatements = false;
        }

        return $this->capturedStatements;
    }

    private function optimizeStatementPositions(array $statements): array
    {
        return array_keys(array_filter($statements, fn (array $statement): bool => str_starts_with(strtolower(ltrim($statement['sql'])), self::OPTIMIZE_STATEMENT_PREFIX)));
    }

    private function versionWritePositions(array $statements): array
    {
        return array_keys(array_filter($statements, fn (array $statement): bool => str_contains($statement['sql'], 'business_settings')
            && in_array(strtok(strtolower(ltrim($statement['sql'])), ' '), self::VERSION_WRITE_PREFIXES, true)
            && in_array(BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION, $statement['bindings'], true)));
    }

    private function storeIndexVersion(int $version): void
    {
        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION],
            data: ['value' => $version],
        );
        $this->flushSettingCaches();
    }

    private function forgetIndexVersion(): void
    {
        DB::table('business_settings')->where('type', BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION)->delete();
        $this->flushSettingCaches();
    }

    private function flushSettingCaches(): void
    {
        Cache::flush();
        RequestMemo::flush();
    }
}
