<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Traits\SearchTextTrait;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorContainsScanTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const PROBE_TYPE_PREFIX = 'zqx_vs_';

    private const OWNED_TYPE = 'zqx_vs_owned';

    private const OPEN_TYPE = 'zqx_vs_open';

    private const SHARED_TYPE = 'zqx_vs_shared';

    private const SELLER_ID = 990201;

    private const OTHER_SELLER_ID = 990202;

    private const FIRST_RECORD_ID = 990201001;

    private const OPTIMIZABLE_ROW_LIMIT = 10000;

    private const SEARCH_TEXT_LENGTH = 10000;

    private const FULLTEXT_MATCH = 'MATCH(shared_text)';

    private const OWN_TEXTS = [
        'zqxjeans vintage blue',
        'note zqxjeans rare',
        'zqxvintage zqxjeans',
        'zqxpro-zqxmax phone',
        "zqxmen's shirt",
        'ভিনটেজ জিন্স zqxbn',
        'zqx model 2024 edition',
        'superzqxjeans inside',
        'foo_zqxunder bar',
        'the zqxjeans shop',
        'ab zqxjeans kit',
        'zqxcafé latte',
        'ｚｑｘwide shirt',
        'zzcfoo zqxmarker',
        'note zqxlongxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx end',
        'zqxnote +zqxjeans -vintage "phrase"',
    ];

    private const KEYWORDS = [
        'zqxjeans',
        'zqxjea',
        'zqxjeans vintage',
        'zqxvintage zqxjeans',
        'zqxmax',
        'zqxpro-zqxmax',
        "zqxmen's",
        'zqxmen',
        'ভিনটেজ',
        'জিন',
        '2024',
        'zqx 2024',
        'the zqxjeans',
        'ab zqxjeans',
        'zqxunder',
        'zqxcafe',
        'zqxcafé',
        'zqxwide',
        'zqxlong',
        '+zqxjeans -vintage',
        '"zqxjeans"',
        'zqxjeans*',
        'zzcfoo zqxmarker',
        'zzshared zqxjeans',
    ];

    private object $builder;

    private AdvancedSearchRecordService $recordService;

    private bool $isCapturingStatements = false;

    private array $capturedStatements = [];

    private array $recordIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        config(['search.driver' => 'fulltext']);

        $this->builder = new class
        {
            use SearchTextTrait {
                normalizeText as public;
                buildSearchText as public;
            }
        };
        $this->recordService = app(AdvancedSearchRecordService::class);
        $this->deleteProbeRows();
        $this->clearDeletedFulltextDocuments();
        $this->insertProbeRows();

        DB::listen(function (QueryExecuted $query): void {
            if ($this->isCapturingStatements && str_contains($query->sql, 'advanced_search_records')) {
                $this->capturedStatements[] = $query->sql;
            }
        });
    }

    protected function tearDown(): void
    {
        $this->deleteProbeRows();

        parent::tearDown();
    }

    public function test_the_vendor_scan_and_the_fulltext_match_return_the_same_rows_at_the_same_ranks(): void
    {
        foreach (self::KEYWORDS as $keyword) {
            foreach ([true, false] as $isTokenIndexReady) {
                $fulltextRanks = $this->vendorRanks(keyword: $keyword, scanRowLimit: null, isTokenIndexReady: $isTokenIndexReady);
                $scanRanks = $this->vendorRanks(keyword: $keyword, scanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT, isTokenIndexReady: $isTokenIndexReady);

                $this->assertSame($fulltextRanks, $scanRanks, $keyword);
            }
        }

        $this->assertSame($this->ownRecordIds(texts: ['zqxjeans vintage blue', 'note zqxjeans rare', 'zqxvintage zqxjeans', 'the zqxjeans shop', 'ab zqxjeans kit', 'zqxnote +zqxjeans -vintage "phrase"']), array_keys($this->vendorRanks(keyword: 'zqxjeans', scanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT, isTokenIndexReady: true, recordTypes: [self::OWNED_TYPE])));
        $this->assertSame($this->ownRecordIds(texts: ['zqxpro-zqxmax phone']), array_keys($this->vendorRanks(keyword: 'zqxmax', scanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT, isTokenIndexReady: true, recordTypes: [self::OWNED_TYPE])));
        $this->assertSame($this->ownRecordIds(texts: ['zqxcafé latte']), array_keys($this->vendorRanks(keyword: 'zqxcafe', scanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT, isTokenIndexReady: true, recordTypes: [self::OWNED_TYPE])));
        $this->assertSame($this->ownRecordIds(texts: ['ｚｑｘwide shirt']), array_keys($this->vendorRanks(keyword: 'zqxwide', scanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT, isTokenIndexReady: true, recordTypes: [self::OWNED_TYPE])));
        $this->assertSame([], $this->vendorRanks(keyword: 'zqxunder', scanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT, isTokenIndexReady: true));
        $this->assertSame([], $this->vendorRanks(keyword: 'zqxlong', scanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT, isTokenIndexReady: true));
    }

    public function test_a_vendor_never_gets_another_vendors_or_in_house_rows_on_either_path(): void
    {
        foreach ([null, AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT] as $scanRowLimit) {
            foreach (['zqxjeans', 'zqxforeign', 'zqxhouse', 'zqxshared', 'zqxopen'] as $keyword) {
                $recordIds = array_keys($this->vendorRanks(keyword: $keyword, scanRowLimit: $scanRowLimit, isTokenIndexReady: true));

                foreach ($recordIds as $recordId) {
                    $this->assertContains($recordId, $this->visibleRecordIds(), $keyword);
                }
            }

            $sharedIds = array_keys($this->vendorRanks(keyword: 'zqxshared', scanRowLimit: $scanRowLimit, isTokenIndexReady: true));
            sort($sharedIds);

            $this->assertSame([$this->recordIds['shared own'], $this->recordIds['shared for all']], $sharedIds);
            $this->assertSame([$this->recordIds['open']], array_keys($this->vendorRanks(keyword: 'zqxopen', scanRowLimit: $scanRowLimit, isTokenIndexReady: true)));
        }
    }

    public function test_the_shared_title_prefix_rows_of_the_vendor_and_of_every_vendor_come_back_in_title_order(): void
    {
        $candidates = $this->recordService->getMatchingRecords(
            keyword: 'zqxshared',
            recordTypes: [self::SHARED_TYPE],
            sellerId: self::SELLER_ID,
            limitPerType: 1,
            sharedRecordTypes: [self::SHARED_TYPE],
        );

        $this->assertSame([$this->recordIds['shared for all']], array_column($candidates, 'record_id'));
    }

    public function test_the_vendor_scan_switches_to_the_fulltext_match_above_the_row_limit(): void
    {
        $scopeRowCount = DB::table('advanced_search_records')
            ->where(fn ($scope) => $scope
                ->where('record_type', self::OPEN_TYPE)
                ->orWhere(fn ($own) => $own->where('record_type', self::OWNED_TYPE)->where('seller_id', self::SELLER_ID))
                ->orWhere(fn ($shared) => $shared->where('record_type', self::SHARED_TYPE)->whereIn('seller_id', [self::SELLER_ID, AdvancedSearchRecordService::SHARED_SELLER_ID])))
            ->count();

        $atLimitStatements = $this->captureStatements(callback: fn () => $this->vendorRanks(keyword: 'zqxjeans', scanRowLimit: $scopeRowCount, isTokenIndexReady: true));
        $overLimitStatements = $this->captureStatements(callback: fn () => $this->vendorRanks(keyword: 'zqxjeans', scanRowLimit: $scopeRowCount - 1, isTokenIndexReady: true));

        $this->assertSame(0, substr_count($this->candidateStatement(statements: $atLimitStatements), self::FULLTEXT_MATCH));
        $this->assertStringContainsString('search_text AS match_text', $this->candidateStatement(statements: $atLimitStatements));
        $this->assertSame(1, substr_count($this->candidateStatement(statements: $overLimitStatements), self::FULLTEXT_MATCH));
        $this->assertStringContainsString('limit '.($scopeRowCount + 1).') as `scope_rows`', $atLimitStatements[0]);
        $this->assertSame($this->vendorRanks(keyword: 'zqxjeans', scanRowLimit: $scopeRowCount, isTokenIndexReady: true), $this->vendorRanks(keyword: 'zqxjeans', scanRowLimit: $scopeRowCount - 1, isTokenIndexReady: true));
    }

    public function test_an_admin_search_and_a_vendor_search_without_a_row_limit_never_count_or_scan(): void
    {
        $adminStatements = $this->captureStatements(callback: fn () => $this->recordService->getMatchingRecords(keyword: 'zqxjeans', recordTypes: [self::OWNED_TYPE], isTokenIndexReady: true, vendorScanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT));
        $vendorStatements = $this->captureStatements(callback: fn () => $this->vendorRanks(keyword: 'zqxjeans', scanRowLimit: null, isTokenIndexReady: true));

        foreach ([$adminStatements, $vendorStatements] as $statements) {
            $this->assertStringNotContainsString('scope_rows', implode(' ', $statements));
            $this->assertSame(1, substr_count($this->candidateStatement(statements: $statements), self::FULLTEXT_MATCH));
        }
    }

    public function test_the_like_driver_keeps_its_substring_match_and_never_counts(): void
    {
        config(['search.driver' => 'like']);

        $statements = $this->captureStatements(callback: fn () => $this->vendorRanks(keyword: 'zqxjeans', scanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT, isTokenIndexReady: true));
        $recordIds = array_keys($this->vendorRanks(keyword: 'zqxjeans', scanRowLimit: AdvancedSearchRecordService::DEFAULT_VENDOR_SCAN_ROW_LIMIT, isTokenIndexReady: true, recordTypes: [self::OWNED_TYPE]));

        $this->assertStringNotContainsString('scope_rows', implode(' ', $statements));
        $this->assertStringNotContainsString('match_text', implode(' ', $statements));
        $this->assertContains($this->recordIds['superzqxjeans inside'], $recordIds);
    }

    private function vendorRanks(string $keyword, ?int $scanRowLimit, bool $isTokenIndexReady, array $recordTypes = [self::OWNED_TYPE, self::OPEN_TYPE, self::SHARED_TYPE]): array
    {
        $ranks = array_column($this->recordService->getMatchingRecords(
            keyword: $keyword,
            recordTypes: $recordTypes,
            sellerId: self::SELLER_ID,
            unownedRecordTypes: [self::OPEN_TYPE],
            isTokenIndexReady: $isTokenIndexReady,
            sharedRecordTypes: [self::SHARED_TYPE],
            vendorScanRowLimit: $scanRowLimit,
        ), 'title_rank', 'record_id');
        ksort($ranks);

        return $ranks;
    }

    private function insertProbeRows(): void
    {
        $recordId = self::FIRST_RECORD_ID;

        foreach (self::OWN_TEXTS as $text) {
            $this->insertRow(key: $text, recordType: self::OWNED_TYPE, recordId: ++$recordId, sellerId: self::SELLER_ID, title: $text);
        }

        $this->insertRow(key: 'foreign', recordType: self::OWNED_TYPE, recordId: ++$recordId, sellerId: self::OTHER_SELLER_ID, title: 'zqxjeans zqxforeign zqxshared');
        $this->insertRow(key: 'in house', recordType: self::OWNED_TYPE, recordId: ++$recordId, sellerId: null, title: 'zqxjeans zqxhouse zqxshared');
        $this->insertRow(key: 'shared own', recordType: self::SHARED_TYPE, recordId: ++$recordId, sellerId: self::SELLER_ID, title: 'zqxshared zqxjeans own');
        $this->insertRow(key: 'shared for all', recordType: self::SHARED_TYPE, recordId: ++$recordId, sellerId: AdvancedSearchRecordService::SHARED_SELLER_ID, title: 'zqxshared all zqxjeans');
        $this->insertRow(key: 'shared foreign', recordType: self::SHARED_TYPE, recordId: ++$recordId, sellerId: self::OTHER_SELLER_ID, title: 'zqxshared foreign zqxjeans');
        $this->insertRow(key: 'shared in house', recordType: self::SHARED_TYPE, recordId: ++$recordId, sellerId: null, title: 'zqxshared house zqxjeans');
        $this->insertRow(key: 'open', recordType: self::OPEN_TYPE, recordId: ++$recordId, sellerId: null, title: 'zqxopen zqxjeans page');
    }

    private function insertRow(string $key, string $recordType, int $recordId, ?int $sellerId, string $title): void
    {
        DB::table('advanced_search_records')->insert([
            'record_type' => $recordType,
            'record_id' => $recordId,
            'business_module' => BusinessModule::RETAIL,
            'seller_id' => $sellerId,
            'title' => $this->builder->normalizeText(text: $title),
            'search_text' => $this->builder->buildSearchText(values: [$title], tokens: [], maxLength: self::SEARCH_TEXT_LENGTH),
            'reference' => null,
            'updated_at' => now(),
        ]);

        $this->recordIds[$key] = $recordId;
    }

    private function ownRecordIds(array $texts): array
    {
        $recordIds = array_map(fn (string $text): int => $this->recordIds[$text], $texts);
        sort($recordIds);

        return $recordIds;
    }

    private function visibleRecordIds(): array
    {
        return [
            ...array_map(fn (string $text): int => $this->recordIds[$text], self::OWN_TEXTS),
            $this->recordIds['shared own'],
            $this->recordIds['shared for all'],
            $this->recordIds['open'],
        ];
    }

    private function candidateStatement(array $statements): string
    {
        return collect($statements)->filter(fn (string $sql): bool => str_contains($sql, 'title_rank'))->implode(' union all ');
    }

    private function deleteProbeRows(): void
    {
        DB::table('advanced_search_records')->where('record_type', 'like', self::PROBE_TYPE_PREFIX.'%')->delete();
    }

    private function clearDeletedFulltextDocuments(): void
    {
        if (DB::table('advanced_search_records')->count() <= self::OPTIMIZABLE_ROW_LIMIT) {
            DB::statement('OPTIMIZE TABLE advanced_search_records');
        }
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
}
