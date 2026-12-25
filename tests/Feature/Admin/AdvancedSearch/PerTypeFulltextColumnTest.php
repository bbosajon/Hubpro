<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Traits\SearchTextTrait;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PerTypeFulltextColumnTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const PROBE_TYPE = 'zqx_pt_notes';

    private const PRODUCT_TYPE = 'products';

    private const ORDER_TYPE = 'orders';

    private const KEYWORD = 'zqxpt';

    private const SELLER_ID = 990101;

    private const OTHER_SELLER_ID = 990102;

    private const OWN_PRODUCT_ID = 990101001;

    private const OTHER_PRODUCT_ID = 990101002;

    private const IN_HOUSE_PRODUCT_ID = 990101003;

    private const OWN_ORDER_ID = 990101004;

    private const PROBE_RECORD_ID = 990101005;

    private const SEARCH_TEXT_LENGTH = 10000;

    private const OPTIMIZABLE_ROW_LIMIT = 10000;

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
                buildSearchText as public;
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

    public function test_a_large_record_type_fills_only_its_own_fulltext_column_with_its_seller_marker(): void
    {
        $productRow = DB::table('advanced_search_records')->where('record_type', self::PRODUCT_TYPE)->where('record_id', self::OWN_PRODUCT_ID)->first();
        $probeRow = DB::table('advanced_search_records')->where('record_type', self::PROBE_TYPE)->where('record_id', self::PROBE_RECORD_ID)->first();

        $this->assertSame($productRow->search_text.' '.AdvancedSearchRecordService::SELLER_MARKER.self::SELLER_ID, $productRow->products_text);
        $this->assertNull($productRow->shared_text);
        $this->assertNull($productRow->orders_text);
        $this->assertSame($probeRow->search_text, $probeRow->shared_text);
        $this->assertNull($probeRow->products_text);
    }

    public function test_an_admin_contains_search_reads_each_large_type_through_its_own_column(): void
    {
        $search = fn () => $this->recordService->getMatchingRecords(keyword: self::KEYWORD, recordTypes: [self::PRODUCT_TYPE, self::ORDER_TYPE, self::PROBE_TYPE]);
        $statements = $this->captureStatements(callback: $search);
        $candidates = $search();
        $sql = implode(' ', array_column($statements, 'sql'));

        $this->assertSame([self::OWN_PRODUCT_ID, self::OTHER_PRODUCT_ID, self::IN_HOUSE_PRODUCT_ID], $this->recordIdsOf(candidates: $candidates, recordType: self::PRODUCT_TYPE));
        $this->assertSame([self::OWN_ORDER_ID], $this->recordIdsOf(candidates: $candidates, recordType: self::ORDER_TYPE));
        $this->assertSame([self::PROBE_RECORD_ID], $this->recordIdsOf(candidates: $candidates, recordType: self::PROBE_TYPE));
        $this->assertSame(1, substr_count($sql, 'MATCH(products_text)'));
        $this->assertSame(1, substr_count($sql, 'MATCH(orders_text)'));
        $this->assertSame(1, substr_count($sql, 'MATCH(shared_text)'));
        $this->assertSame(['+'.self::KEYWORD.'*', '+'.self::KEYWORD.'*', '+'.self::KEYWORD.'*'], $this->matchBindings(statements: $statements));
    }

    public function test_a_vendor_contains_search_narrows_each_owned_large_type_to_its_seller_marker(): void
    {
        $search = fn () => $this->recordService->getMatchingRecords(
            keyword: self::KEYWORD,
            recordTypes: [self::PRODUCT_TYPE, self::ORDER_TYPE, self::PROBE_TYPE],
            sellerId: self::SELLER_ID,
            unownedRecordTypes: [self::PROBE_TYPE],
        );
        $statements = $this->captureStatements(callback: $search);
        $candidates = $search();
        $sellerTerm = ' +'.AdvancedSearchRecordService::SELLER_MARKER.self::SELLER_ID;

        $this->assertSame([self::OWN_PRODUCT_ID], $this->recordIdsOf(candidates: $candidates, recordType: self::PRODUCT_TYPE));
        $this->assertSame([self::OWN_ORDER_ID], $this->recordIdsOf(candidates: $candidates, recordType: self::ORDER_TYPE));
        $this->assertSame([self::PROBE_RECORD_ID], $this->recordIdsOf(candidates: $candidates, recordType: self::PROBE_TYPE));
        $this->assertSame(['+'.self::KEYWORD.'*'.$sellerTerm, '+'.self::KEYWORD.'*'.$sellerTerm, '+'.self::KEYWORD.'*'], $this->matchBindings(statements: $statements));
    }

    public function test_a_keyword_shaped_like_a_seller_marker_never_matches_the_marker(): void
    {
        $candidates = $this->recordService->getMatchingRecords(keyword: AdvancedSearchRecordService::SELLER_MARKER.self::SELLER_ID, recordTypes: [self::PRODUCT_TYPE, self::ORDER_TYPE]);

        $this->assertSame([], $candidates);
    }

    private function insertProbeRows(): void
    {
        $rows = [
            $this->makeRow(recordType: self::PRODUCT_TYPE, recordId: self::OWN_PRODUCT_ID, sellerId: self::SELLER_ID, title: 'blue '.self::KEYWORD.' kettle own'),
            $this->makeRow(recordType: self::PRODUCT_TYPE, recordId: self::OTHER_PRODUCT_ID, sellerId: self::OTHER_SELLER_ID, title: 'blue '.self::KEYWORD.' kettle other'),
            $this->makeRow(recordType: self::PRODUCT_TYPE, recordId: self::IN_HOUSE_PRODUCT_ID, sellerId: null, title: 'blue '.self::KEYWORD.' kettle house'),
            $this->makeRow(recordType: self::ORDER_TYPE, recordId: self::OWN_ORDER_ID, sellerId: self::SELLER_ID, title: 'order '.self::KEYWORD.' own'),
            $this->makeRow(recordType: self::PROBE_TYPE, recordId: self::PROBE_RECORD_ID, sellerId: null, title: 'note '.self::KEYWORD.' open'),
        ];

        foreach ($rows as $row) {
            DB::table('advanced_search_records')->insert($row);
        }
    }

    private function makeRow(string $recordType, int $recordId, ?int $sellerId, string $title): array
    {
        return [
            'record_type' => $recordType,
            'record_id' => $recordId,
            'business_module' => BusinessModule::RETAIL,
            'seller_id' => $sellerId,
            'title' => $title,
            'search_text' => $this->builder->buildSearchText(values: [$title], tokens: [], maxLength: self::SEARCH_TEXT_LENGTH),
            'reference' => null,
            'updated_at' => now(),
        ];
    }

    private function deleteProbeRows(): void
    {
        DB::table('advanced_search_records')
            ->where(fn ($probe) => $probe
                ->where('record_type', self::PROBE_TYPE)
                ->orWhere(fn ($large) => $large->whereIn('record_type', [self::PRODUCT_TYPE, self::ORDER_TYPE])->whereBetween('record_id', [self::OWN_PRODUCT_ID, self::PROBE_RECORD_ID])))
            ->delete();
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
            array_values(array_filter($candidates, fn (array $candidate): bool => $candidate['record_type'] === $recordType)),
        );
        sort($recordIds);

        return $recordIds;
    }
}
