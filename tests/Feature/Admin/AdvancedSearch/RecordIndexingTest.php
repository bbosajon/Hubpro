<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Jobs\ReindexAdvancedSearchChildrenJob;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Services\BaseService;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\AdvancedSearch\RecordIndexer;
use App\Services\New\ProductRetailService;
use App\Services\New\TranslationService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Admin\AdvancedSearch\Support\IndexingProbe;
use Tests\Feature\Admin\AdvancedSearch\Support\RecordingValueResolver;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class RecordIndexingTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const PROBE = 'Zqxindexprobe';

    private const ORDER_PROBE_TYPE = 'zqx_index_orders';

    private const ORDER_ID = 100262;

    private const TRACKING_CODE = 'SN6N 390859';

    private const CUSTOMER_PHONE = '+8801712394484';

    private const PHONE_LAST_DIGITS = '4484';

    private const CODE_TERM_RANK = 0;

    private const PHONE_SUFFIX_TERM_RANK = 1;

    private const SHARED_SELLER_ID = 0;

    private const SUPER_ADMIN_ID = 1;

    private const CHUNK_SIZE = 2;

    private const CREATE_PROBE_TABLE = 'CREATE TEMPORARY TABLE IF NOT EXISTS '.IndexingProbe::TABLE.' (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(191) NULL,
        reference VARCHAR(191) NULL,
        tracking_code VARCHAR(191) NULL,
        phone VARCHAR(191) NULL,
        status TINYINT NOT NULL DEFAULT 1,
        created_at TIMESTAMP NULL,
        updated_at TIMESTAMP NULL
    )';

    private AdvancedSearchRecordService $recordService;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        config(['search.driver' => 'like']);

        DB::statement(self::CREATE_PROBE_TABLE);
        RecordingValueResolver::$calls = [];

        $this->recordService = app(AdvancedSearchRecordService::class);
    }

    public function test_extra_codes_and_phones_get_the_hidden_tokens_a_reference_gets(): void
    {
        $record = $this->recordService->makeRecord(definition: $this->orderProbeDefinition(), model: $this->makeOrder());

        $this->assertSame('zzc100262 zzcsn6n390859 zzp4844932171088 100262 sn6n 390859 +8801712394484', $record['search_text']);
        $this->assertSame('100262', $record['reference']);
    }

    public function test_an_order_is_found_by_its_extra_code_and_by_the_last_digits_of_its_customers_phone(): void
    {
        $this->recordService->upsertRecords(records: [$this->recordService->makeRecord(definition: $this->orderProbeDefinition(), model: $this->makeOrder())]);

        foreach (['SN6N-390859', 'sn6n390859'] as $keyword) {
            $this->assertSame(self::CODE_TERM_RANK, $this->rankOf(keyword: $keyword, recordType: self::ORDER_PROBE_TYPE, recordId: self::ORDER_ID), $keyword);
        }

        $this->assertSame(self::PHONE_SUFFIX_TERM_RANK, $this->rankOf(keyword: self::PHONE_LAST_DIGITS, recordType: self::ORDER_PROBE_TYPE, recordId: self::ORDER_ID));
    }

    public function test_a_marker_word_inside_an_extra_value_is_stripped_from_the_text(): void
    {
        $order = $this->makeOrder()->forceFill(['tracking_code' => 'zzp99887766']);

        $record = $this->recordService->makeRecord(definition: $this->orderProbeDefinition(), model: $order);

        $this->assertNotContains('zzp99887766', explode(' ', $record['search_text']));
    }

    public function test_the_value_resolver_runs_once_per_batch_and_its_values_are_searchable(): void
    {
        $ids = array_map(fn (int $index): int => $this->insertProbe(name: self::PROBE.' batch '.$index), [1, 2, 3]);

        $written = app(RecordIndexer::class)->indexModels(
            models: IndexingProbe::query()->whereIn('id', $ids)->orderBy('id')->get(),
            definition: IndexingProbe::getAdvancedSearchDefinition(),
        );

        $this->assertSame(3, $written);
        $this->assertSame([$ids], RecordingValueResolver::$calls);
        $this->assertStringContainsString(RecordingValueResolver::RESOLVED_WORD, $this->probeSearchText(id: $ids[0]));
        $this->assertSame(self::CODE_TERM_RANK, $this->rankOf(
            keyword: Str::lower(RecordingValueResolver::makeTrackingCode(id: $ids[1])),
            recordType: IndexingProbe::RECORD_TYPE,
            recordId: $ids[1],
        ));
    }

    public function test_the_observer_resolves_values_once_for_the_saved_row(): void
    {
        $probe = IndexingProbe::query()->create(['name' => self::PROBE.' saved', 'status' => IndexingProbe::ACTIVE_STATUS]);

        $this->assertSame([[$probe->id]], RecordingValueResolver::$calls);
        $this->assertStringStartsWith('zzc'.Str::lower(str_replace('-', '', RecordingValueResolver::makeTrackingCode(id: $probe->id))), $this->probeSearchText(id: $probe->id));
    }

    public function test_each_chunk_by_id_reads_only_the_rows_matching_its_filters(): void
    {
        $activeIds = [$this->insertProbe(name: self::PROBE.' one'), $this->insertProbe(name: self::PROBE.' two'), $this->insertProbe(name: self::PROBE.' three')];
        $this->insertProbe(name: self::PROBE.' off', status: IndexingProbe::INACTIVE_STATUS);
        $service = new class(new IndexingProbe) extends BaseService {};
        $readIds = [];

        $service->eachChunkById(
            chunkSize: self::CHUNK_SIZE,
            callback: function (Collection $models) use (&$readIds): void {
                array_push($readIds, ...$models->pluck('id')->all());
            },
            filters: ['status' => IndexingProbe::ACTIVE_STATUS],
        );

        $this->assertSame($activeIds, $readIds);
    }

    public function test_a_shared_row_keeps_the_zero_seller_sentinel(): void
    {
        $probe = IndexingProbe::query()->create(['name' => self::PROBE.' shared', 'status' => IndexingProbe::ACTIVE_STATUS]);

        $this->assertSame(self::SHARED_SELLER_ID, $this->recordService->makeRecord(definition: IndexingProbe::getAdvancedSearchDefinition(), model: $probe)['seller_id']);
        $this->assertSame(self::SHARED_SELLER_ID, (int) DB::table('advanced_search_records')
            ->where('record_type', IndexingProbe::RECORD_TYPE)
            ->where('record_id', $probe->id)
            ->whereNotNull('seller_id')
            ->value('seller_id'));
    }

    public function test_renaming_a_product_rewrites_the_index_rows_of_its_reviews(): void
    {
        $product = $this->createProduct();
        $reviewId = $this->createReview(product: $product);

        $this->assertSame(Str::lower(self::PROBE.' product'), $this->reviewRecord(reviewId: $reviewId)?->title);

        $product->update(['name' => self::PROBE.' renamed']);

        $this->assertSame(Str::lower(self::PROBE.' renamed'), $this->reviewRecord(reviewId: $reviewId)?->title);
    }

    public function test_moving_a_product_to_a_vendor_moves_its_reviews_to_that_vendor(): void
    {
        $sellerId = (int) $this->requireFixture(DB::table('sellers')->where('status', 'approved')->value('id'), 'approved seller');
        $product = $this->createProduct();
        $reviewId = $this->createReview(product: $product);

        $this->assertNull($this->reviewRecord(reviewId: $reviewId)?->seller_id);

        $product->update(['added_by' => ProductRetailService::ADDED_BY_SELLER, 'user_id' => $sellerId]);

        $this->assertSame($sellerId, (int) $this->reviewRecord(reviewId: $reviewId)?->seller_id);
    }

    public function test_only_a_change_in_a_column_the_children_read_queues_them_on_the_low_queue(): void
    {
        $product = $this->createProduct();
        Queue::fake();

        $product->update(['unit_price' => 150]);

        Queue::assertNotPushed(ReindexAdvancedSearchChildrenJob::class);

        $product->update(['name' => self::PROBE.' queued']);

        Queue::assertPushedOn(ReindexAdvancedSearchChildrenJob::QUEUE, ReindexAdvancedSearchChildrenJob::class, fn (ReindexAdvancedSearchChildrenJob $job): bool => $job->childModelClass === Review::class
            && $job->parentModelClass === Product::class
            && $job->parentId === $product->id);
    }

    public function test_a_failing_child_reindex_never_breaks_the_parent_save(): void
    {
        $product = $this->createProduct();
        $this->createReview(product: $product);
        $this->app->instance(RecordIndexer::class, new class(app(AdvancedSearchRecordService::class), app(TranslationService::class)) extends RecordIndexer
        {
            public function indexModels(SupportCollection $models, array $definition): int
            {
                throw new RuntimeException('The search index is unavailable');
            }
        });

        $product->update(['name' => self::PROBE.' still saved']);

        $this->assertSame(self::PROBE.' still saved', DB::table('products')->where('id', $product->id)->value('name'));
    }

    private function orderProbeDefinition(): array
    {
        return [
            'type' => self::ORDER_PROBE_TYPE,
            'title' => ['id'],
            'reference' => 'id',
            'codes' => ['tracking_code'],
            'phones' => ['customer.phone'],
        ];
    }

    private function makeOrder(): Order
    {
        $order = (new Order)->forceFill(['id' => self::ORDER_ID, 'tracking_code' => self::TRACKING_CODE]);
        $order->setRelation('customer', (new User)->forceFill(['phone' => self::CUSTOMER_PHONE]));

        return $order;
    }

    private function rankOf(string $keyword, string $recordType, int $recordId): ?int
    {
        foreach ($this->recordService->getMatchingRecords(keyword: $keyword, recordTypes: [$recordType], isTokenIndexReady: true) as $candidate) {
            if ($candidate['record_id'] === $recordId) {
                return $candidate['title_rank'];
            }
        }

        return null;
    }

    private function insertProbe(string $name, int $status = IndexingProbe::ACTIVE_STATUS): int
    {
        return DB::table(IndexingProbe::TABLE)->insertGetId(['name' => $name, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function probeSearchText(int $id): string
    {
        return (string) DB::table('advanced_search_records')->where('record_type', IndexingProbe::RECORD_TYPE)->where('record_id', $id)->value('search_text');
    }

    private function createProduct(): Product
    {
        return Product::query()->create([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => ProductRetailService::ADDED_BY_ADMIN,
            'user_id' => self::SUPER_ADMIN_ID,
            'shop_id' => 0,
            'name' => self::PROBE.' product',
            'slug' => Str::slug(self::PROBE).'-'.uniqid(),
            'code' => Str::upper(Str::random(10)),
            'category_id' => (int) DB::table('categories')->where('position', 0)->where('business_module', BusinessModule::RETAIL)->value('id'),
            'category_ids' => json_encode([]),
            'unit' => 'pc',
            'product_type' => ProductRetailService::PRODUCT_TYPE_PHYSICAL,
            'details' => self::PROBE,
            'colors' => json_encode([]),
            'choice_options' => json_encode([]),
            'attributes' => json_encode([]),
            'images' => json_encode([]),
            'unit_price' => 100,
            'discount' => 0,
            'discount_type' => 'flat',
            'current_stock' => 5,
            'minimum_order_qty' => 1,
            'shipping_cost' => 0,
            'status' => 1,
            'request_status' => ProductRetailService::REQUEST_STATUS_APPROVED,
        ]);
    }

    private function createReview(Product $product): int
    {
        $customerId = (int) $this->requireFixture(DB::table('users')->where('id', '>', 0)->value('id'), 'customer');
        $reviewId = DB::table('reviews')->insertGetId([
            'product_id' => $product->id,
            'customer_id' => $customerId,
            'comment' => self::PROBE.' review',
            'rating' => 5,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->indexAdvancedSearchRecord(modelClass: Review::class, id: $reviewId);

        return $reviewId;
    }

    private function reviewRecord(int $reviewId): ?object
    {
        return DB::table('advanced_search_records')->where('record_type', 'reviews')->where('record_id', $reviewId)->first();
    }
}
