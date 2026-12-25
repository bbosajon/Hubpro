<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Traits\SearchTextTrait;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SearchTokenFulltextTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const PROBE_TYPE_PREFIX = 'zqx_ft_';

    private const BULK_TYPE = 'zqx_ft_bulk';

    private const RARE_TYPE = 'zqx_ft_rare';

    private const CONTACT_TYPE = 'zqx_ft_contacts';

    private const CODE_TYPE = 'zqx_ft_codes';

    private const SHARED_TYPE = 'zqx_ft_shared';

    private const KEYWORD = 'zqxjeans';

    private const SELLER_ID = 990001;

    private const OTHER_SELLER_ID = 990002;

    private const FIRST_RECORD_ID = 990001001;

    private const BULK_ROW_COUNT = 5;

    private const RARE_RECORD_ID = 990001101;

    private const FOREIGN_RECORD_ID = 990001102;

    private const IN_HOUSE_RECORD_ID = 990001103;

    private const SHARED_RECORD_ID = 990001401;

    private const CONTACT_RECORD_ID = 990001201;

    private const CODE_RECORD_ID = 990001301;

    private const PLAIN_NUMBER_RECORD_ID = 990001302;

    private const TITLE_CONTAINS_EVERY_WORD_RANK = 2;

    private const CONTACT_PHONE = '+8801712394484';

    private const PRODUCT_CODE = 'MIR-01-000451';

    private const CODE_TERM_RANK = 0;

    private const PHONE_SUFFIX_TERM_RANK = 1;

    private const OPTIMIZABLE_ROW_LIMIT = 10000;

    private const CANDIDATE_STATEMENT_COUNT = 3;

    private const TIGHT_LIMIT_PER_TYPE = 2;

    private const SEARCH_TEXT_LENGTH = 10000;

    private object $builder;

    private AdvancedSearchRecordService $recordService;

    private bool $isCapturingStatements = false;

    private array $capturedStatements = [];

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
                getReferenceTokens as public;
            }
        };
        $this->recordService = app(AdvancedSearchRecordService::class);
        $this->deleteProbeRows();
        $this->clearDeletedFulltextDocuments();
        $this->insertProbeRows();

        DB::listen(function (QueryExecuted $query): void {
            if ($this->isCapturingStatements && str_contains($query->sql, 'advanced_search_records')) {
                $this->capturedStatements[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });
    }

    protected function tearDown(): void
    {
        $this->deleteProbeRows();

        parent::tearDown();
    }

    public static function tokenIndexStates(): array
    {
        return [
            'token index ready' => [true],
            'token index not ready' => [false],
        ];
    }

    #[DataProvider('tokenIndexStates')]
    public function test_the_contains_pass_is_one_unbounded_statement_that_returns_every_requested_type(bool $isTokenIndexReady): void
    {
        $statements = $this->captureStatements(callback: fn () => $this->recordService->getMatchingRecords(
            keyword: self::KEYWORD,
            recordTypes: [self::BULK_TYPE, self::RARE_TYPE],
            isTokenIndexReady: $isTokenIndexReady,
        ));
        $candidates = $this->recordService->getMatchingRecords(keyword: self::KEYWORD, recordTypes: [self::BULK_TYPE, self::RARE_TYPE], isTokenIndexReady: $isTokenIndexReady);

        $this->assertCount(self::CANDIDATE_STATEMENT_COUNT, $statements);
        $this->assertSame(['+zqxjeans*'], $this->matchBindings(statements: $statements));
        $this->assertSame(2, substr_count($this->candidateSql(statements: $statements), ' limit '));
        $this->assertSame([self::RARE_RECORD_ID, self::FOREIGN_RECORD_ID, self::IN_HOUSE_RECORD_ID], $this->recordIdsOf(candidates: $candidates, recordType: self::RARE_TYPE));
        $this->assertCount(self::BULK_ROW_COUNT, $this->recordIdsOf(candidates: $candidates, recordType: self::BULK_TYPE));
    }

    public function test_a_tight_per_type_limit_keeps_that_many_rows_of_each_type_in_title_order(): void
    {
        $candidates = $this->recordService->getMatchingRecords(
            keyword: self::KEYWORD,
            recordTypes: [self::BULK_TYPE, self::RARE_TYPE],
            limitPerType: self::TIGHT_LIMIT_PER_TYPE,
            isTokenIndexReady: true,
        );
        $bulkTitles = array_column(array_filter($candidates, fn (array $candidate): bool => $candidate['record_type'] === self::BULK_TYPE), 'title');
        $sortedBulkTitles = $bulkTitles;
        sort($sortedBulkTitles, SORT_STRING);

        $this->assertCount(self::TIGHT_LIMIT_PER_TYPE, $bulkTitles);
        $this->assertSame($sortedBulkTitles, $bulkTitles);
        $this->assertCount(self::TIGHT_LIMIT_PER_TYPE, $this->recordIdsOf(candidates: $candidates, recordType: self::RARE_TYPE));
    }

    public static function booleanModeKeywords(): array
    {
        return [
            'every operator' => ['+x -y ~z w* "a b" (c) <d >e @f zzo1 zzshared zzt'],
            'required and excluded' => ['+zqxjeans -rare'],
            'phrase' => ['"zqxjeans rare"'],
            'group' => ['(zqxjeans) (foreign)'],
            'ranking operators' => ['<zqxjeans >foreign ~rare'],
            'distance' => ['zqxjeans @3'],
            'former owner marker of another seller' => ['zzo990002 zqxjeans'],
            'former shared marker' => ['zzshared'],
            'code marker' => ['zzcmir01000451'],
            'wildcard only' => ['*'],
            'quote only' => ['"'],
        ];
    }

    #[DataProvider('booleanModeKeywords')]
    public function test_boolean_mode_operators_in_a_keyword_never_fail_or_widen_the_scope(string $keyword): void
    {
        $adminCandidates = $this->recordService->getMatchingRecords(keyword: $keyword, recordTypes: [self::RARE_TYPE], isTokenIndexReady: true);
        $vendorCandidates = $this->recordService->getMatchingRecords(
            keyword: $keyword,
            recordTypes: [self::RARE_TYPE, self::SHARED_TYPE],
            sellerId: self::SELLER_ID,
            unownedRecordTypes: [self::SHARED_TYPE],
            isTokenIndexReady: true,
        );

        $this->assertSame([], array_diff(array_column($adminCandidates, 'record_type'), [self::RARE_TYPE]));
        $this->assertSame([], array_diff(array_column($vendorCandidates, 'record_type'), [self::RARE_TYPE, self::SHARED_TYPE]));
        $this->assertNotContains(self::FOREIGN_RECORD_ID, array_column($vendorCandidates, 'record_id'));
        $this->assertNotContains(self::IN_HOUSE_RECORD_ID, array_column($vendorCandidates, 'record_id'));
    }

    public function test_a_keyword_made_only_of_words_the_server_drops_from_the_fulltext_match_finds_nothing(): void
    {
        config(['search.fulltext_min_token_size' => 1, 'search.fulltext_stopwords' => []]);

        foreach (['qq', 'the', 'qq zq'] as $keyword) {
            $adminCandidates = $this->recordService->getMatchingRecords(keyword: $keyword, recordTypes: [self::BULK_TYPE, self::RARE_TYPE, self::SHARED_TYPE], isTokenIndexReady: true);
            $vendorCandidates = $this->recordService->getMatchingRecords(
                keyword: $keyword,
                recordTypes: [self::BULK_TYPE, self::RARE_TYPE, self::SHARED_TYPE],
                sellerId: self::SELLER_ID,
                unownedRecordTypes: [self::SHARED_TYPE],
                isTokenIndexReady: true,
            );

            $this->assertSame([], $adminCandidates, $keyword);
            $this->assertSame([], $vendorCandidates, $keyword);
        }
    }

    public function test_one_plain_vendor_contains_statement_returns_own_and_shared_rows_and_never_another_sellers_or_in_house_rows(): void
    {
        $search = fn () => $this->recordService->getMatchingRecords(
            keyword: self::KEYWORD,
            recordTypes: [self::RARE_TYPE, self::SHARED_TYPE],
            sellerId: self::SELLER_ID,
            unownedRecordTypes: [self::SHARED_TYPE],
            isTokenIndexReady: true,
        );
        $statements = $this->captureStatements(callback: $search);
        $candidates = $search();

        $this->assertSame([self::RARE_RECORD_ID], $this->recordIdsOf(candidates: $candidates, recordType: self::RARE_TYPE));
        $this->assertSame([self::SHARED_RECORD_ID], $this->recordIdsOf(candidates: $candidates, recordType: self::SHARED_TYPE));
        $this->assertCount(self::CANDIDATE_STATEMENT_COUNT, $statements);
        $this->assertSame(['+zqxjeans*'], $this->matchBindings(statements: $statements));
        $this->assertSame(1, substr_count($this->candidateSql(statements: $statements), 'MATCH(shared_text)'));
        $this->assertStringNotContainsString('`search_text` like', $this->candidateSql(statements: $statements));
        $this->assertSame(2, substr_count($this->candidateSql(statements: $statements), '`seller_id` = ?'));
    }

    public function test_a_phone_suffix_and_a_squeezed_code_find_their_rows_through_the_fulltext_index(): void
    {
        foreach (['4484', '৪৪৮৪', '٤٤٨٤', '४४८४'] as $keyword) {
            $contactCandidates = $this->recordService->getMatchingRecords(keyword: $keyword, recordTypes: [self::CONTACT_TYPE], isTokenIndexReady: true);

            $this->assertSame([self::CONTACT_RECORD_ID => self::PHONE_SUFFIX_TERM_RANK], $this->ranksOf(candidates: $contactCandidates), $keyword);
        }

        foreach (['MIR01-000451', 'mir 01 000451', 'mir01000451'] as $keyword) {
            $codeCandidates = $this->recordService->getMatchingRecords(keyword: $keyword, recordTypes: [self::CODE_TYPE], isTokenIndexReady: true);

            $this->assertSame(self::CODE_TERM_RANK, $this->ranksOf(candidates: $codeCandidates)[self::CODE_RECORD_ID] ?? null, $keyword);
        }

        $plainNumberCandidates = $this->recordService->getMatchingRecords(keyword: '000451', recordTypes: [self::CODE_TYPE], isTokenIndexReady: true);

        $this->assertSame(self::TITLE_CONTAINS_EVERY_WORD_RANK, $this->ranksOf(candidates: $plainNumberCandidates)[self::PLAIN_NUMBER_RECORD_ID] ?? null);
        $this->assertNotContains(self::CODE_TERM_RANK, $this->ranksOf(candidates: $plainNumberCandidates));
    }

    private function insertProbeRows(): void
    {
        $rows = [];

        foreach (range(1, self::BULK_ROW_COUNT) as $offset) {
            $rows[] = $this->makeRow(recordType: self::BULK_TYPE, recordId: self::FIRST_RECORD_ID + $offset, sellerId: self::SELLER_ID, title: 'note '.self::KEYWORD.' '.$offset, reference: null);
        }

        $rows[] = $this->makeRow(recordType: self::RARE_TYPE, recordId: self::RARE_RECORD_ID, sellerId: self::SELLER_ID, title: 'note '.self::KEYWORD.' rare', reference: null);
        $rows[] = $this->makeRow(recordType: self::RARE_TYPE, recordId: self::FOREIGN_RECORD_ID, sellerId: self::OTHER_SELLER_ID, title: 'note '.self::KEYWORD.' foreign', reference: null);
        $rows[] = $this->makeRow(recordType: self::RARE_TYPE, recordId: self::IN_HOUSE_RECORD_ID, sellerId: null, title: 'note '.self::KEYWORD.' house', reference: null);
        $rows[] = $this->makeRow(recordType: self::SHARED_TYPE, recordId: self::SHARED_RECORD_ID, sellerId: null, title: 'note '.self::KEYWORD.' open', reference: null);
        $rows[] = $this->makeRow(recordType: self::CONTACT_TYPE, recordId: self::CONTACT_RECORD_ID, sellerId: null, title: 'zqxft contact', reference: self::CONTACT_PHONE);
        $rows[] = $this->makeRow(recordType: self::CODE_TYPE, recordId: self::CODE_RECORD_ID, sellerId: null, title: 'zqxft blue shirt', reference: self::PRODUCT_CODE);
        $rows[] = $this->makeRow(recordType: self::CODE_TYPE, recordId: self::PLAIN_NUMBER_RECORD_ID, sellerId: null, title: 'zqxft model 000451', reference: null);

        foreach ($rows as $row) {
            DB::table('advanced_search_records')->insert($row);
        }
    }

    private function makeRow(string $recordType, int $recordId, ?int $sellerId, string $title, ?string $reference): array
    {
        return [
            'record_type' => $recordType,
            'record_id' => $recordId,
            'business_module' => BusinessModule::RETAIL,
            'seller_id' => $sellerId,
            'title' => $title,
            'search_text' => $this->builder->buildSearchText(
                values: [$title, (string) $reference],
                tokens: $reference === null ? [] : $this->builder->getReferenceTokens(reference: $reference),
                maxLength: self::SEARCH_TEXT_LENGTH,
            ),
            'reference' => $reference === null ? null : $this->builder->normalizeText(text: $reference),
            'updated_at' => now(),
        ];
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

    private function candidateSql(array $statements): string
    {
        return implode(' union all ', array_column(array_slice($statements, 0, 2), 'sql'));
    }

    private function matchBindings(array $statements): array
    {
        $bindings = [];

        foreach ($statements as $statement) {
            foreach ($statement['bindings'] as $binding) {
                if (is_string($binding) && str_starts_with($binding, '+')) {
                    $bindings[] = $binding;
                }
            }
        }

        return $bindings;
    }

    private function recordIdsOf(array $candidates, string $recordType): array
    {
        $recordIds = array_map(
            fn (array $candidate): int => $candidate['record_id'],
            array_filter($candidates, fn (array $candidate): bool => $candidate['record_type'] === $recordType),
        );
        sort($recordIds);

        return $recordIds;
    }

    private function ranksOf(array $candidates): array
    {
        return array_column($candidates, 'title_rank', 'record_id');
    }
}
