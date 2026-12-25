<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Console\Commands\RebuildAdvancedSearchRecords;
use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Product;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\BusinessSettingService;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class SearchTokenIndexTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 14;

    private const OTHER_SELLER_ID = 15;

    private const PRODUCT_RECORD_ID = 990000901;

    private const PRODUCT_CODE = 'MIR-01-000451';

    private const NUMERIC_PRODUCT_CODE = '9074511';

    private const CUSTOMER_PHONE = '+8801712394484';

    private const PHONE_LAST_DIGITS = '4484';

    private const PHONE_SUFFIX_MATCH = '+zzp4844*';

    private const PRODUCTS_TYPE = 'products';

    private const CUSTOMERS_TYPE = 'customers';

    private const OWNED_PROBE_TYPE = 'zqx_token_owned';

    private const UNOWNED_PROBE_TYPE = 'zqx_token_unowned';

    private const PHONE_PROBE_TYPE = 'zqx_token_phone';

    private const PHONE_PROBE_RECORD_ID = 990000951;

    private const LOOKUP_TERM_ROW_LIMIT = 1000;

    private const PROBE_TYPE_COUNT = 2;

    private const OLD_INDEX_VERSION = 1;

    private const REFERENCE_RANK = -1;

    private const CODE_TERM_RANK = 0;

    private const PHONE_SUFFIX_TERM_RANK = 1;

    private const LOWEST_TITLE_RANK = 3;

    private const TITLE_CONTAINS_EVERY_WORD_RANK = 2;

    private const TOKEN_MARKERS = ['zzc', 'zzo', 'zzp', 'zzshared'];

    private const HELD_LOCK_SECONDS = 60;

    private const LIKE_WORD_CONDITION = "CONCAT(' ', search_text, ' ') LIKE ?";

    private const SEARCH_TEXT_RECHECK = '`search_text` like';

    private AdvancedSearchRecordService $recordService;

    private bool $isCapturingStatements = false;

    private array $capturedStatements = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        config(['search.driver' => 'like']);

        $this->recordService = app(AdvancedSearchRecordService::class);

        DB::listen(function (QueryExecuted $query): void {
            if ($this->isCapturingStatements && str_contains($query->sql, 'advanced_search_records') && str_contains($query->sql, 'title_rank')) {
                $this->capturedStatements[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });
    }

    public function test_a_seller_record_puts_its_reference_tokens_before_its_text_and_gets_no_owner_token(): void
    {
        $record = $this->recordService->makeRecord(
            definition: Product::getAdvancedSearchDefinition(),
            model: $this->makeProduct(addedBy: ProductRetailService::ADDED_BY_SELLER, code: self::PRODUCT_CODE),
        );

        $this->assertSame('zzcmir01000451 blue shirt mir-01-000451', $record['search_text']);
        $this->assertSame('mir-01-000451', $record['reference']);
        $this->assertSame(self::SELLER_ID, $record['seller_id']);
        $this->assertSame(
            ['record_type', 'record_id', 'business_module', 'seller_id', 'title', 'search_text', 'reference', 'updated_at'],
            array_keys($record),
        );
    }

    public function test_an_in_house_product_of_an_owned_type_gets_no_owner_token(): void
    {
        $record = $this->recordService->makeRecord(
            definition: Product::getAdvancedSearchDefinition(),
            model: $this->makeProduct(addedBy: ProductRetailService::ADDED_BY_ADMIN, code: self::PRODUCT_CODE),
        );

        $this->assertSame('zzcmir01000451 blue shirt mir-01-000451', $record['search_text']);
        $this->assertNull($record['seller_id']);
    }

    public function test_a_record_of_an_unowned_type_and_a_page_row_get_no_scope_token(): void
    {
        $customer = (new User)->forceFill(['id' => self::PRODUCT_RECORD_ID, 'f_name' => 'Rahim', 'l_name' => 'Uddin', 'email' => 'rahim@example.test', 'phone' => self::CUSTOMER_PHONE]);

        $customerRecord = $this->recordService->makeRecord(definition: User::getAdvancedSearchDefinition(), model: $customer);
        $pageRecord = $this->recordService->makePageRecord(
            recordType: 'admin_pages',
            uri: 'admin/business-settings/maintenance-mode',
            title: 'Maintenance Mode',
            heading: null,
            businessModule: BusinessModule::COMMON,
            searchValues: ['Maintenance Mode', 'রক্ষণাবেক্ষণ মোড'],
        );

        $this->assertStringStartsWith('zzp4844932171088 rahim uddin', $customerRecord['search_text']);
        $this->assertSame('maintenance mode রক্ষণাবেক্ষণ মোড', $pageRecord['search_text']);
        $this->assertSame('admin/business-settings/maintenance-mode', $pageRecord['reference']);
    }

    public function test_a_six_digit_order_reference_gets_no_phone_suffix_token(): void
    {
        $record = $this->recordService->makeRecord(
            definition: ['type' => 'orders', 'title' => ['id'], 'reference' => 'id'],
            model: (new Product)->forceFill(['id' => 100262]),
        );

        $this->assertSame('zzc100262 100262', $record['search_text']);
    }

    public function test_a_customer_is_found_by_the_last_four_digits_of_the_phone(): void
    {
        $customerId = $this->createCustomer(phone: self::CUSTOMER_PHONE);

        $candidates = $this->recordService->getMatchingRecords(keyword: self::PHONE_LAST_DIGITS, recordTypes: [self::CUSTOMERS_TYPE], isTokenIndexReady: true);

        $this->assertSame(self::PHONE_SUFFIX_TERM_RANK, $this->rankOf(candidates: $candidates, recordType: self::CUSTOMERS_TYPE, recordId: $customerId));
    }

    public function test_a_row_seen_first_as_a_text_match_ends_at_its_better_phone_rank_and_each_rank_keeps_at_most_the_limit(): void
    {
        DB::table('advanced_search_records')->insert([
            $this->makePhoneProbeRow(recordId: self::PHONE_PROBE_RECORD_ID, title: 'zqxtoken contact', searchText: 'zzp4844932171088 zqxtoken contact '.self::CUSTOMER_PHONE),
            $this->makePhoneProbeRow(recordId: self::PHONE_PROBE_RECORD_ID + 1, title: 'zqxtoken note one', searchText: 'zqxtoken note one '.self::PHONE_LAST_DIGITS),
            $this->makePhoneProbeRow(recordId: self::PHONE_PROBE_RECORD_ID + 2, title: 'zqxtoken note two', searchText: 'zqxtoken note two '.self::PHONE_LAST_DIGITS),
        ]);

        $tightCandidates = $this->recordService->getMatchingRecords(keyword: self::PHONE_LAST_DIGITS, recordTypes: [self::PHONE_PROBE_TYPE], limitPerType: 1, isTokenIndexReady: true);
        $wideCandidates = $this->recordService->getMatchingRecords(keyword: self::PHONE_LAST_DIGITS, recordTypes: [self::PHONE_PROBE_TYPE], limitPerType: 3, isTokenIndexReady: true);

        $this->assertSame([self::PHONE_PROBE_RECORD_ID => self::PHONE_SUFFIX_TERM_RANK], array_column($tightCandidates, 'title_rank', 'record_id'));
        $this->assertSame(
            [[self::PHONE_PROBE_RECORD_ID, self::PHONE_SUFFIX_TERM_RANK], [self::PHONE_PROBE_RECORD_ID + 1, self::LOWEST_TITLE_RANK], [self::PHONE_PROBE_RECORD_ID + 2, self::LOWEST_TITLE_RANK]],
            array_map(fn (array $candidate): array => [$candidate['record_id'], $candidate['title_rank']], $wideCandidates),
        );
    }

    public function test_a_code_typed_with_spaces_or_dashes_finds_the_record(): void
    {
        $this->recordService->upsertRecords(records: [$this->recordService->makeRecord(
            definition: Product::getAdvancedSearchDefinition(),
            model: $this->makeProduct(addedBy: ProductRetailService::ADDED_BY_ADMIN, code: self::PRODUCT_CODE),
        )]);

        foreach (['mir 01 000451', 'MIR01-000451', 'mir.01_000451', 'MIR01000451'] as $keyword) {
            $candidates = $this->recordService->getMatchingRecords(keyword: $keyword, recordTypes: [self::PRODUCTS_TYPE], isTokenIndexReady: true);

            $this->assertSame(self::CODE_TERM_RANK, $this->rankOf(candidates: $candidates, recordType: self::PRODUCTS_TYPE, recordId: self::PRODUCT_RECORD_ID), $keyword);
        }

        $this->assertNull($this->rankOf(
            candidates: $this->recordService->getMatchingRecords(keyword: 'MIR01-000451', recordTypes: [self::PRODUCTS_TYPE]),
            recordType: self::PRODUCTS_TYPE,
            recordId: self::PRODUCT_RECORD_ID,
        ));
    }

    public function test_the_code_branch_never_matches_a_plain_number_in_a_title(): void
    {
        $this->recordService->upsertRecords(records: [$this->recordService->makeRecord(
            definition: Product::getAdvancedSearchDefinition(),
            model: $this->makeProduct(addedBy: ProductRetailService::ADDED_BY_ADMIN, code: '')->forceFill(['name' => 'Zqxtoken model 4844']),
        )]);

        $candidates = $this->recordService->getMatchingRecords(keyword: '4844', recordTypes: [self::PRODUCTS_TYPE], isTokenIndexReady: true);

        $this->assertSame(self::TITLE_CONTAINS_EVERY_WORD_RANK, $this->rankOf(candidates: $candidates, recordType: self::PRODUCTS_TYPE, recordId: self::PRODUCT_RECORD_ID));
    }

    public static function digitsOfEveryScript(): array
    {
        return [
            'bengali' => ['৯০৭৪৫১১', '৪৪৮৪'],
            'arabic indic' => ['٩٠٧٤٥١١', '٤٤٨٤'],
            'persian' => ['۹۰۷۴۵۱۱', '۴۴۸۴'],
            'devanagari' => ['९०७४५११', '४४८४'],
            'fullwidth' => ['９０７４５１１', '４４８４'],
        ];
    }

    #[DataProvider('digitsOfEveryScript')]
    public function test_a_keyword_typed_in_any_scripts_digits_finds_the_record_stored_with_latin_digits(string $codeKeyword, string $phoneKeyword): void
    {
        $this->recordService->upsertRecords(records: [$this->recordService->makeRecord(
            definition: Product::getAdvancedSearchDefinition(),
            model: $this->makeProduct(addedBy: ProductRetailService::ADDED_BY_ADMIN, code: self::NUMERIC_PRODUCT_CODE),
        )]);
        $customerId = $this->createCustomer(phone: self::CUSTOMER_PHONE);

        $productCandidates = $this->recordService->getMatchingRecords(keyword: $codeKeyword, recordTypes: [self::PRODUCTS_TYPE]);
        $customerCandidates = $this->recordService->getMatchingRecords(keyword: $phoneKeyword, recordTypes: [self::CUSTOMERS_TYPE], isTokenIndexReady: true);

        $this->assertSame(self::REFERENCE_RANK, $this->rankOf(candidates: $productCandidates, recordType: self::PRODUCTS_TYPE, recordId: self::PRODUCT_RECORD_ID));
        $this->assertSame(self::PHONE_SUFFIX_TERM_RANK, $this->rankOf(candidates: $customerCandidates, recordType: self::CUSTOMERS_TYPE, recordId: $customerId));
    }

    public function test_without_the_token_index_a_phone_suffix_is_only_a_text_match(): void
    {
        $customerId = $this->createCustomer(phone: self::CUSTOMER_PHONE);
        $statements = $this->captureStatements(callback: fn () => $this->recordService->getMatchingRecords(keyword: self::PHONE_LAST_DIGITS, recordTypes: [self::CUSTOMERS_TYPE]));

        $candidates = $this->recordService->getMatchingRecords(keyword: self::PHONE_LAST_DIGITS, recordTypes: [self::CUSTOMERS_TYPE]);

        $this->assertSame(self::LOWEST_TITLE_RANK, $this->rankOf(candidates: $candidates, recordType: self::CUSTOMERS_TYPE, recordId: $customerId));
        $this->assertSame([], $this->tokenBindings(statements: $statements));
        $this->assertStringNotContainsString(self::LIKE_WORD_CONDITION, $statements[0]['sql']);
    }

    public function test_a_full_rebuild_stores_the_index_version_and_a_single_type_rebuild_does_not(): void
    {
        $this->forgetIndexVersion();

        $this->artisan('advanced-search:rebuild', ['type' => 'shops'])->assertSuccessful();

        $this->assertNull($this->storedIndexVersion());

        $this->artisan('advanced-search:rebuild')->assertSuccessful();

        $this->assertSame(AdvancedSearchRecordService::INDEX_VERSION, $this->storedIndexVersion());
        $this->assertTrue($this->recordService->isCurrentIndexVersion(storedVersion: app(BusinessSettingService::class)->getValueByType(type: BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION)));
    }

    public function test_missing_never_upgrades_the_index_and_only_fills_types_without_rows(): void
    {
        $this->requireFixture(DB::table('coupons')->value('id'), 'coupon');
        $this->artisan('advanced-search:rebuild', ['type' => 'coupons'])->assertSuccessful();
        $this->storeIndexVersion(version: self::OLD_INDEX_VERSION);
        $this->insertStaleShopRow();
        DB::table('advanced_search_records')->where('record_type', 'coupons')->delete();

        $this->artisan('advanced-search:rebuild', ['--missing' => true])->assertSuccessful();

        $this->assertTrue(DB::table('advanced_search_records')->where('record_type', 'shops')->where('record_id', PHP_INT_MAX)->exists());
        $this->assertTrue(DB::table('advanced_search_records')->where('record_type', 'coupons')->exists());
        $this->assertSame(self::OLD_INDEX_VERSION, $this->storedIndexVersion());
    }

    public function test_missing_with_no_index_version_stores_no_version(): void
    {
        $this->forgetIndexVersion();

        $this->artisan('advanced-search:rebuild', ['--missing' => true])->assertSuccessful();

        $this->assertNull($this->storedIndexVersion());
    }

    public function test_missing_with_the_current_index_version_only_fills_missing_types(): void
    {
        $this->requireFixture(DB::table('coupons')->value('id'), 'coupon');
        $this->artisan('advanced-search:rebuild', ['type' => 'coupons'])->assertSuccessful();
        $this->storeIndexVersion(version: AdvancedSearchRecordService::INDEX_VERSION);
        $this->insertStaleShopRow();
        DB::table('advanced_search_records')->where('record_type', 'coupons')->delete();

        $this->artisan('advanced-search:rebuild', ['--missing' => true])->assertSuccessful();

        $this->assertTrue(DB::table('advanced_search_records')->where('record_type', 'shops')->where('record_id', PHP_INT_MAX)->exists());
        $this->assertTrue(DB::table('advanced_search_records')->where('record_type', 'coupons')->exists());
        $this->assertSame(AdvancedSearchRecordService::INDEX_VERSION, $this->storedIndexVersion());
    }

    public function test_a_held_full_rebuild_lock_makes_a_full_run_fail_without_writing(): void
    {
        $this->forgetIndexVersion();
        $this->insertStaleShopRow();
        $heldLock = Cache::lock(AppCache::PREFIX.RebuildAdvancedSearchRecords::FULL_REBUILD_LOCK_KEY, self::HELD_LOCK_SECONDS);
        $this->assertTrue($heldLock->get());

        try {
            $this->artisan('advanced-search:rebuild')->expectsOutputToContain('already running')->assertFailed();
        } finally {
            $heldLock->release();
        }

        $this->assertTrue(DB::table('advanced_search_records')->where('record_type', 'shops')->where('record_id', PHP_INT_MAX)->exists());
        $this->assertNull($this->storedIndexVersion());
    }

    public function test_a_single_type_or_missing_run_does_not_wait_for_the_full_rebuild_lock(): void
    {
        $this->insertStaleShopRow();
        $heldLock = Cache::lock(AppCache::PREFIX.RebuildAdvancedSearchRecords::FULL_REBUILD_LOCK_KEY, self::HELD_LOCK_SECONDS);
        $this->assertTrue($heldLock->get());

        try {
            $this->artisan('advanced-search:rebuild', ['--missing' => true])->doesntExpectOutputToContain('already running')->assertSuccessful();
            $this->artisan('advanced-search:rebuild', ['type' => 'shops'])->assertSuccessful();
        } finally {
            $heldLock->release();
        }

        $this->assertFalse(DB::table('advanced_search_records')->where('record_type', 'shops')->where('record_id', PHP_INT_MAX)->exists());
    }

    public function test_a_finished_full_rebuild_releases_its_lock(): void
    {
        $this->artisan('advanced-search:rebuild')->assertSuccessful();

        $lock = Cache::lock(AppCache::PREFIX.RebuildAdvancedSearchRecords::FULL_REBUILD_LOCK_KEY, self::HELD_LOCK_SECONDS);

        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_the_fulltext_pass_never_uses_token_conditions_until_the_token_index_is_ready(): void
    {
        config(['search.driver' => 'fulltext']);

        $statements = $this->captureStatements(callback: fn () => $this->recordService->getMatchingRecords(
            keyword: self::PHONE_LAST_DIGITS,
            recordTypes: [self::OWNED_PROBE_TYPE, self::UNOWNED_PROBE_TYPE],
            sellerId: self::SELLER_ID,
            unownedRecordTypes: [self::UNOWNED_PROBE_TYPE],
        ));

        $this->assertCount(2, $statements);
        $this->assertSame(['+4484*'], $this->matchBindings(statements: $statements));
        $this->assertSame([], $this->tokenBindings(statements: $statements));
        $this->assertSame(3, substr_count($this->candidateSql(statements: $statements), '`seller_id` = ?'));
        $this->assertSame(self::PROBE_TYPE_COUNT, substr_count($this->candidateSql(statements: $statements), ' limit '));
    }

    public function test_the_ready_fulltext_pass_runs_one_plain_unbounded_vendor_contains_branch_and_bounds_only_the_code_and_phone_branches(): void
    {
        config(['search.driver' => 'fulltext']);

        $statements = $this->captureStatements(callback: fn () => $this->recordService->getMatchingRecords(
            keyword: self::PHONE_LAST_DIGITS,
            recordTypes: [self::OWNED_PROBE_TYPE, self::UNOWNED_PROBE_TYPE],
            sellerId: self::SELLER_ID,
            unownedRecordTypes: [self::UNOWNED_PROBE_TYPE],
            isTokenIndexReady: true,
        ));

        $this->assertCount(2, $statements);
        $this->assertSame(
            ['+4484*', '+zzc4484', self::PHONE_SUFFIX_MATCH],
            $this->matchBindings(statements: $statements),
        );
        $this->assertSame(5, substr_count($this->candidateSql(statements: $statements), '`seller_id` = ?'));
        $this->assertSame(3, substr_count($this->candidateSql(statements: $statements), 'MATCH(shared_text)'));
        $this->assertStringNotContainsString(self::SEARCH_TEXT_RECHECK, $this->candidateSql(statements: $statements));
        $this->assertSame(2, substr_count($this->candidateSql(statements: $statements), ' limit '.self::LOOKUP_TERM_ROW_LIMIT.')'));
        $this->assertSame(self::PROBE_TYPE_COUNT + 2, substr_count($this->candidateSql(statements: $statements), ' limit '));
    }

    public function test_an_admin_search_matches_the_words_only(): void
    {
        config(['search.driver' => 'fulltext']);

        $statements = $this->captureStatements(callback: fn () => $this->recordService->getMatchingRecords(
            keyword: 'jeans',
            recordTypes: [self::OWNED_PROBE_TYPE],
            isTokenIndexReady: true,
        ));

        $this->assertSame(['+jeans*'], $this->matchBindings(statements: $statements));
    }

    public function test_the_controller_passes_the_token_gate_from_the_stored_index_version(): void
    {
        config(['search.driver' => 'fulltext']);
        $this->forgetIndexVersion();
        $admin = $this->requireFixture(Admin::query()->find(1), 'super admin');

        $closedStatements = $this->captureStatements(callback: fn () => $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->getJson(route('admin.v2.advanced-search', ['keyword' => self::PHONE_LAST_DIGITS, 'business_module' => BusinessModule::RETAIL]))
            ->assertOk());

        $this->storeIndexVersion(version: AdvancedSearchRecordService::INDEX_VERSION);

        $openStatements = $this->captureStatements(callback: fn () => $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->getJson(route('admin.v2.advanced-search', ['keyword' => self::PHONE_LAST_DIGITS, 'business_module' => BusinessModule::RETAIL]))
            ->assertOk());

        $this->assertNotContains(self::PHONE_SUFFIX_MATCH, $this->matchBindings(statements: $closedStatements));
        $this->assertContains(self::PHONE_SUFFIX_MATCH, $this->matchBindings(statements: $openStatements));
    }

    private function makeProduct(string $addedBy, string $code): Product
    {
        return (new Product)->forceFill([
            'id' => self::PRODUCT_RECORD_ID,
            'name' => 'Blue Shirt',
            'code' => $code,
            'added_by' => $addedBy,
            'user_id' => $addedBy === ProductRetailService::ADDED_BY_SELLER ? self::SELLER_ID : self::OTHER_SELLER_ID,
            'business_module' => BusinessModule::RETAIL,
        ]);
    }

    private function makePhoneProbeRow(int $recordId, string $title, string $searchText): array
    {
        return [
            'record_type' => self::PHONE_PROBE_TYPE,
            'record_id' => $recordId,
            'business_module' => BusinessModule::COMMON,
            'seller_id' => null,
            'title' => $title,
            'search_text' => $searchText,
            'reference' => self::CUSTOMER_PHONE,
            'updated_at' => now(),
        ];
    }

    private function createCustomer(string $phone): int
    {
        $customerId = DB::table('users')->insertGetId([
            'f_name' => 'Zqxtoken',
            'l_name' => 'Customer',
            'email' => 'zqxtoken-'.Str::lower(Str::random(6)).'@example.test',
            'phone' => $phone,
            'password' => bcrypt('advanced-search-probe'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: User::class, id: $customerId);

        return $customerId;
    }

    private function rankOf(array $candidates, string $recordType, int $recordId): ?int
    {
        foreach ($candidates as $candidate) {
            if ($candidate['record_type'] === $recordType && $candidate['record_id'] === $recordId) {
                return $candidate['title_rank'];
            }
        }

        return null;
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

    private function tokenBindings(array $statements): array
    {
        $bindings = [];

        foreach ($statements as $statement) {
            foreach ($statement['bindings'] as $binding) {
                if (is_string($binding) && $this->containsTokenMarker(text: $binding)) {
                    $bindings[] = $binding;
                }
            }
        }

        return $bindings;
    }

    private function containsTokenMarker(string $text): bool
    {
        foreach (self::TOKEN_MARKERS as $marker) {
            if (str_contains($text, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function insertStaleShopRow(): void
    {
        DB::table('advanced_search_records')->insert([
            'record_type' => 'shops',
            'record_id' => PHP_INT_MAX,
            'business_module' => BusinessModule::COMMON,
            'title' => 'gone',
            'search_text' => 'gone',
            'updated_at' => now()->subDay(),
        ]);
    }

    private function storeIndexVersion(int $version): void
    {
        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION],
            data: ['value' => $version],
        );
    }

    private function forgetIndexVersion(): void
    {
        DB::table('business_settings')->where('type', BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION)->delete();
        Cache::flush();
        RequestMemo::flush();
    }

    private function storedIndexVersion(): ?int
    {
        $value = DB::table('business_settings')->where('type', BusinessSettingService::ADVANCED_SEARCH_INDEX_VERSION)->value('value');

        return $value === null ? null : (int) $value;
    }
}
