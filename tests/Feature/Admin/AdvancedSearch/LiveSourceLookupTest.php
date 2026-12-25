<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Contracts\AdvancedSearchLiveSource;
use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\LoyaltyPointTransactionService;
use App\Services\New\WithdrawRequestService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LiveSourceLookupTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SUPER_ADMIN_ID = 1;

    private const ENGLISH_SESSION = ['local' => 'en'];

    private const LIVE_TABLES = ['loyalty_point_transactions', 'withdraw_requests'];

    private const COUNT_QUERY_MARKER = 'count(*)';

    private const TRANSACTION_PREFIX_LENGTH = 8;

    private const WITHDRAW_AMOUNT = '876543.21';

    private const WILDCARD_REFERENCE = 'zqx1_3%';

    private const WILDCARD_LOOKALIKE_REFERENCE = 'zqx1a3b';

    private const MATCH_LIMIT = 9;

    private const LIVE_SOURCE_INDEXES = [
        'loyalty_point_transactions' => ['loyalty_point_transactions_transaction_id_index', 'loyalty_point_transactions_reference_index'],
        'withdraw_requests' => ['withdraw_requests_amount_index'],
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_every_live_source_service_offers_a_count_free_keyword_lookup(): void
    {
        foreach (AdvancedSearchService::PANELS as $panel) {
            $searchService = app(AdvancedSearchService::class)->forPanel(panel: $panel);

            foreach ($searchService->getSources() as $businessModule => $sources) {
                foreach ($sources as $type => $source) {
                    if ($searchService->getRecordDefinition(modelClass: (string) ($source['model'] ?? '')) === null) {
                        $this->assertTrue(is_a($source['service'], AdvancedSearchLiveSource::class, true), "{$panel} {$businessModule}.{$type}");
                    }
                }
            }
        }
    }

    public function test_the_live_lookups_are_backed_by_an_index(): void
    {
        foreach (self::LIVE_SOURCE_INDEXES as $table => $indexes) {
            foreach ($indexes as $index) {
                $this->assertTrue(Schema::hasIndex($table, $index), $table.'.'.$index);
            }
        }
    }

    public function test_a_digit_search_reads_the_live_sources_without_counting_them(): void
    {
        $transactionId = $this->createLoyaltyTransaction(reference: 'zqx order');
        $liveQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$liveQueries): void {
            foreach (self::LIVE_TABLES as $table) {
                if (str_contains($query->sql, $table)) {
                    $liveQueries[] = Str::lower($query->sql);
                }
            }
        });

        $response = $this->search(keyword: $transactionId);

        $this->assertNotEmpty($liveQueries);
        $this->assertSame([], array_values(array_filter($liveQueries, fn (string $sql): bool => str_contains($sql, self::COUNT_QUERY_MARKER))));
        $this->assertContains($transactionId, collect($response->json('result.loyalty_point_transactions'))->pluck('page_title_value')->all());
    }

    public function test_the_loyalty_lookup_matches_a_transaction_id_or_reference_prefix_only(): void
    {
        $transactionId = $this->createLoyaltyTransaction(reference: 'zqx order');
        $service = app(LoyaltyPointTransactionService::class);

        $this->assertContains($transactionId, $this->transactionIds(rows: $service->getKeywordMatches(keyword: substr($transactionId, 0, self::TRANSACTION_PREFIX_LENGTH), limit: self::MATCH_LIMIT)));
        $this->assertNotContains($transactionId, $this->transactionIds(rows: $service->getKeywordMatches(keyword: substr($transactionId, 1, self::TRANSACTION_PREFIX_LENGTH), limit: self::MATCH_LIMIT)));
        $this->assertContains($transactionId, $this->transactionIds(rows: $service->getKeywordMatches(keyword: 'zqx ord', limit: self::MATCH_LIMIT)));
    }

    public function test_the_loyalty_lookup_and_report_search_treat_like_wildcards_literally(): void
    {
        $literalId = $this->createLoyaltyTransaction(reference: self::WILDCARD_REFERENCE);
        $lookalikeId = $this->createLoyaltyTransaction(reference: self::WILDCARD_LOOKALIKE_REFERENCE);
        $service = app(LoyaltyPointTransactionService::class);

        $lookupIds = $this->transactionIds(rows: $service->getKeywordMatches(keyword: self::WILDCARD_REFERENCE, limit: self::MATCH_LIMIT));
        $reportIds = $this->transactionIds(rows: $service->getList(searchValue: self::WILDCARD_REFERENCE, dataLimit: 'all'));

        $this->assertContains($literalId, $lookupIds);
        $this->assertNotContains($lookalikeId, $lookupIds);
        $this->assertContains($literalId, $reportIds);
        $this->assertNotContains($lookalikeId, $reportIds);
    }

    public function test_the_loyalty_report_search_still_matches_the_customer_name(): void
    {
        $customer = $this->requireFixture(DB::table('users')->where('id', '>', 0)->where('f_name', '!=', '')->first(['id', 'f_name']), 'named customer');
        $transactionId = $this->createLoyaltyTransaction(reference: 'zqx order', customerId: (int) $customer->id);

        $reportIds = $this->transactionIds(rows: app(LoyaltyPointTransactionService::class)->getList(searchValue: (string) $customer->f_name, dataLimit: 'all', filters: ['user_id' => (int) $customer->id]));

        $this->assertContains($transactionId, $reportIds);
    }

    public function test_the_withdraw_lookup_matches_the_amount_only_and_the_list_search_escapes_wildcards(): void
    {
        $sellerId = (int) $this->requireFixture(DB::table('sellers')->value('id'), 'vendor');
        $withdrawId = DB::table('withdraw_requests')->insertGetId([
            'seller_id' => $sellerId,
            'amount' => self::WITHDRAW_AMOUNT,
            'approved' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $service = app(WithdrawRequestService::class);

        $this->assertContains($withdrawId, $service->getKeywordMatches(keyword: self::WITHDRAW_AMOUNT, limit: self::MATCH_LIMIT, filters: ['delivery_man_id' => null])->pluck('id')->all());
        $this->assertSame([], $service->getKeywordMatches(keyword: 'zqx'.self::WITHDRAW_AMOUNT, limit: self::MATCH_LIMIT)->all());
        $this->assertNotContains($withdrawId, $service->getList(searchValue: '%', dataLimit: 'all', filters: ['id' => [$withdrawId]])->pluck('id')->all());
    }

    private function createLoyaltyTransaction(string $reference, ?int $customerId = null): string
    {
        $transactionId = (string) Str::uuid();
        DB::table('loyalty_point_transactions')->insert([
            'user_id' => $customerId ?? (int) $this->requireFixture(DB::table('users')->where('id', '>', 0)->value('id'), 'customer'),
            'business_module' => BusinessModule::RETAIL,
            'transaction_id' => $transactionId,
            'credit' => 10,
            'balance' => 10,
            'reference' => $reference,
            'transaction_type' => LoyaltyPointTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $transactionId;
    }

    private function transactionIds(iterable $rows): array
    {
        return collect($rows)->pluck('transaction_id')->map(fn (mixed $id): string => (string) $id)->all();
    }

    private function search(string $keyword): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin');

        return $this->actingAs($admin, 'admin')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('admin.v2.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::RETAIL]))
            ->assertOk();
    }
}
