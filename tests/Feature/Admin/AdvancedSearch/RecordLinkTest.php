<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Jobs\ReindexAdvancedSearchChildrenJob;
use App\Models\Product;
use App\Models\RefundRequest;
use App\Models\RestockProduct;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Services\New\AdvancedSearch\AdvancedSearchService;
use App\Services\New\AdvancedSearch\RecordIndexer;
use App\Services\New\BrandService;
use App\Services\New\RestockProductService;
use App\Services\New\TranslationService;
use App\Utils\RequestMemo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\WithdrawStatus;
use Modules\Auction\app\Models\AuctionWithdraw;
use Modules\Blog\app\Models\Blog;
use Modules\Blog\app\Models\BlogCategory;
use Modules\Blog\app\Services\New\BlogCategoryService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\TestCase;

class RecordLinkTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;

    private const PROBE = 'Zqxrecordlink';

    private const BLOG_TRANSLATIONS_TABLE = 'blog_translations';

    private const RESTOCK_TYPE = 'restock_requests';

    private const BLOG_TYPE = 'blogs';

    private const WILDCARD_TRANSLATION = 'zqxlink1_3';

    private const WILDCARD_LOOKALIKE_TRANSLATION = 'zqxlink1a3';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        config(['search.driver' => 'like']);
    }

    public function test_the_child_link_map_comes_from_the_model_definitions_and_carries_the_link_filters(): void
    {
        $userLinks = app(AdvancedSearchService::class)->getChildRecordLinks(parentModelClass: User::class);
        $productLinks = app(AdvancedSearchService::class)->getChildRecordLinks(parentModelClass: Product::class);

        $this->assertSame('product_id', $productLinks[RefundRequest::class]['foreign_key'] ?? null);
        $this->assertSame([], $productLinks[RefundRequest::class]['filters']);
        $this->assertArrayHasKey(RestockProduct::class, $productLinks);

        if (class_exists(AuctionWithdraw::class) && isset($userLinks[AuctionWithdraw::class])) {
            $this->assertSame(['owner_type' => OwnerType::CUSTOMER], $userLinks[AuctionWithdraw::class]['filters']);
            $this->assertSame(['owner_type' => OwnerType::SELLER], app(AdvancedSearchService::class)->getChildRecordLinks(parentModelClass: Seller::class)[AuctionWithdraw::class]['filters']);
        }
    }

    public function test_every_parent_link_reads_its_children_through_an_index(): void
    {
        foreach ([...AdvancedSearchService::PANELS] as $panel) {
            foreach (app(AdvancedSearchService::class)->forPanel(panel: $panel)->getRecordDefinitions() as $childModelClass => $definition) {
                $table = (new $childModelClass)->getTable();

                foreach ((array) ($definition['parents'] ?? []) as $parentModelClass => $link) {
                    $this->assertTrue($this->hasLeadingIndex(table: $table, columns: [...array_keys((array) ($link['filters'] ?? [])), $link['foreign_key']]), "{$childModelClass} → {$parentModelClass} on {$table}.{$link['foreign_key']}");
                }
            }
        }
    }

    public function test_saving_an_indexed_parent_never_builds_the_panel_source_definitions(): void
    {
        $product = Product::query()->where('business_module', BusinessModule::RETAIL)->first();
        $this->requireFixture($product, 'retail product');
        $sourceReads = 0;
        $this->app->instance(AdvancedSearchService::class, new class($sourceReads) extends AdvancedSearchService
        {
            public function __construct(private int &$sourceReads) {}

            public function getSources(): array
            {
                $this->sourceReads++;

                return parent::getSources();
            }
        });
        Queue::fake();

        $product->update(['unit_price' => (float) $product->unit_price + 1]);
        $product->update(['name' => self::PROBE.' renamed']);

        $this->assertSame(0, $sourceReads);
        Queue::assertPushed(ReindexAdvancedSearchChildrenJob::class, fn (ReindexAdvancedSearchChildrenJob $job): bool => $job->parentModelClass === Product::class && $job->childModelClass === RefundRequest::class);
    }

    public function test_the_child_job_reads_only_the_children_matching_the_link_filters(): void
    {
        if (! class_exists(AuctionWithdraw::class) || ! Schema::hasTable('auction_withdraws')) {
            $this->markTestSkipped('The Auction module tables are not installed.');
        }

        $ownerId = (int) $this->requireFixture(DB::table('users')->where('id', '>', 0)->value('id'), 'customer');
        $customerWithdrawId = $this->insertAuctionWithdraw(ownerType: OwnerType::CUSTOMER, ownerId: $ownerId);
        $sellerWithdrawId = $this->insertAuctionWithdraw(ownerType: OwnerType::SELLER, ownerId: $ownerId);
        $indexedIds = [];
        $this->app->instance(RecordIndexer::class, new class(app(AdvancedSearchRecordService::class), app(TranslationService::class), $indexedIds) extends RecordIndexer
        {
            public function __construct(AdvancedSearchRecordService $advancedSearchRecordService, TranslationService $translationService, private array &$indexedIds)
            {
                parent::__construct(advancedSearchRecordService: $advancedSearchRecordService, translationService: $translationService);
            }

            public function indexModels(Collection $models, array $definition): int
            {
                array_push($this->indexedIds, ...$models->map(fn ($model): int => (int) $model->getKey())->all());

                return $models->count();
            }
        });

        if (! isset(app(AdvancedSearchService::class)->getRecordServicesOfEveryPanel()[AuctionWithdraw::class])) {
            $this->markTestSkipped('No panel source reads auction withdraws.');
        }

        app()->call([new ReindexAdvancedSearchChildrenJob(childModelClass: AuctionWithdraw::class, parentModelClass: User::class, parentId: $ownerId), 'handle']);

        $this->assertContains($customerWithdrawId, $indexedIds);
        $this->assertNotContains($sellerWithdrawId, $indexedIds);
    }

    public function test_a_source_needs_the_permissions_of_every_route_it_can_link_to(): void
    {
        $service = app(AdvancedSearchService::class)->forPanel(panel: AdvancedSearchService::PANEL_ADMIN);
        $mainPermissions = $service->getRoutePermissionsByName(routeName: 'admin.retail.coupon.update');
        $rowPermissions = $service->getRoutePermissionsByName(routeName: 'admin.people.customer.list');

        $this->assertNotSame([], $mainPermissions);
        $this->assertNotSame([], $rowPermissions);

        $permissions = $service->getSourceRoutePermissions(source: [
            'route' => 'admin.retail.coupon.update',
            'row_routes' => [['when' => ['id' => 1], 'route' => 'admin.people.customer.list']],
        ]);

        foreach ([...$mainPermissions, ...$rowPermissions] as $permission) {
            $this->assertContains($permission, $permissions);
        }
    }

    public function test_renaming_a_blog_category_rewrites_the_entries_of_its_blogs(): void
    {
        if (! Schema::hasTable(self::BLOG_TRANSLATIONS_TABLE)) {
            $this->markTestSkipped('The Blog module tables are not installed.');
        }

        $category = app(BlogCategoryService::class)->create(data: ['name' => [getSystemDefaultLanguage() => self::PROBE.' category']]);
        $blogId = DB::table('blogs')->insertGetId([
            'slug' => Str::slug(self::PROBE).'-'.uniqid(),
            'title' => self::PROBE.' post',
            'category_id' => $category->id,
            'status' => 1,
            'is_published' => 1,
            'is_draft' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->indexAdvancedSearchRecord(modelClass: Blog::class, id: $blogId);

        app(BlogCategoryService::class)->update(id: $category->id, data: ['name' => [getSystemDefaultLanguage() => self::PROBE.' renamed']]);

        $searchText = (string) DB::table('advanced_search_records')->where('record_type', self::BLOG_TYPE)->where('record_id', $blogId)->value('search_text');
        $this->assertStringContainsString(Str::lower(self::PROBE.' renamed'), $searchText);
    }

    public function test_the_blog_resolvers_read_every_published_translation_of_a_batch_in_one_query(): void
    {
        if (! Schema::hasTable(self::BLOG_TRANSLATIONS_TABLE)) {
            $this->markTestSkipped('The Blog module tables are not installed.');
        }

        $blogIds = [$this->insertBlog(title: self::PROBE.' first'), $this->insertBlog(title: self::PROBE.' second')];
        $this->insertBlogTranslation(type: Blog::class, id: $blogIds[0], locale: 'bn', key: 'title', value: 'জেডকিউলিংক প্রথম');
        $this->insertBlogTranslation(type: Blog::class, id: $blogIds[0], locale: 'ar', key: 'title', value: 'زقلينك الأول');
        $this->insertBlogTranslation(type: Blog::class, id: $blogIds[0], locale: 'ar', key: 'title', value: 'zqxlinkdraft', isDraft: 1);
        $this->insertBlogTranslation(type: Blog::class, id: $blogIds[1], locale: 'bn', key: 'description', value: 'zqxlinkdescription');
        $this->insertBlogTranslation(type: Blog::class, id: $blogIds[1], locale: 'bn', key: 'title', value: 'জেডকিউলিংক দ্বিতীয়');
        $categoryId = DB::table('blog_categories')->insertGetId(['name' => self::PROBE.' cat '.uniqid(), 'slug' => Str::slug(self::PROBE).'-'.uniqid(), 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->insertBlogTranslation(type: BlogCategory::class, id: $categoryId, locale: 'bn', key: 'name', value: 'জেডকিউবিভাগ');
        $translationQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$translationQueries): void {
            if (str_contains($query->sql, self::BLOG_TRANSLATIONS_TABLE) && str_contains($query->sql, '`value`')) {
                $translationQueries++;
            }
        });

        app(RecordIndexer::class)->indexModels(models: Blog::query()->withoutGlobalScopes()->with(['category', 'translations'])->whereIn('id', $blogIds)->orderBy('id')->get(), definition: Blog::getAdvancedSearchDefinition());

        $texts = DB::table('advanced_search_records')->where('record_type', self::BLOG_TYPE)->whereIn('record_id', $blogIds)->orderBy('record_id')->pluck('search_text')->all();

        $this->assertSame(1, $translationQueries);
        $this->assertStringContainsString('জেডকিউলিংক প্রথম', $texts[0]);
        $this->assertStringContainsString('زقلينك الأول', $texts[0]);
        $this->assertStringNotContainsString('zqxlinkdraft', $texts[0]);
        $this->assertStringContainsString('জেডকিউলিংক দ্বিতীয়', $texts[1]);
        $this->assertStringNotContainsString('zqxlinkdescription', $texts[1]);

        app(RecordIndexer::class)->indexModels(models: BlogCategory::query()->withoutGlobalScopes()->whereKey($categoryId)->get(), definition: BlogCategory::getAdvancedSearchDefinition());

        $this->assertStringContainsString('জেডকিউবিভাগ', (string) DB::table('advanced_search_records')->where('record_type', 'blog_categories')->where('record_id', $categoryId)->value('search_text'));
    }

    public function test_deleting_restock_requests_in_bulk_removes_their_index_rows(): void
    {
        $productId = (int) $this->requireFixture(DB::table('products')->where('business_module', BusinessModule::RETAIL)->value('id'), 'retail product');
        $byIdRequest = $this->insertRestockRequest(productId: $productId, variant: self::PROBE.'-one');
        $orphanRequest = $this->insertRestockRequest(productId: $productId, variant: self::PROBE.'-two');

        $this->assertSame(1, app(RestockProductService::class)->deleteBy(params: ['id' => $byIdRequest]));
        app(RestockProductService::class)->deleteWithoutCustomers();

        $this->assertFalse(DB::table('advanced_search_records')->where('record_type', self::RESTOCK_TYPE)->whereIn('record_id', [$byIdRequest, $orphanRequest])->exists());
        $this->assertFalse(DB::table('restock_products')->whereIn('id', [$byIdRequest, $orphanRequest])->exists());
    }

    public function test_the_translated_name_match_treats_like_wildcards_literally(): void
    {
        $literalId = $this->insertBrandWithTranslation(translation: self::WILDCARD_TRANSLATION);
        $lookalikeId = $this->insertBrandWithTranslation(translation: self::WILDCARD_LOOKALIKE_TRANSLATION);

        $matchedIds = app(BrandService::class)->getList(searchValue: self::WILDCARD_TRANSLATION, dataLimit: 'all', filters: ['id' => [$literalId, $lookalikeId]])
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $this->assertSame([$literalId], $matchedIds);
    }

    private function hasLeadingIndex(string $table, array $columns): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (array_slice($index['columns'], 0, count($columns)) === $columns) {
                return true;
            }
        }

        return false;
    }

    private function insertAuctionWithdraw(string $ownerType, int $ownerId): int
    {
        return DB::table('auction_withdraws')->insertGetId([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'auction_product_id' => null,
            'amount' => 20,
            'request_time' => now(),
            'status' => WithdrawStatus::PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBlog(string $title): int
    {
        return DB::table('blogs')->insertGetId([
            'slug' => Str::slug($title).'-'.uniqid(),
            'title' => $title,
            'status' => 1,
            'is_published' => 1,
            'is_draft' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBlogTranslation(string $type, int $id, string $locale, string $key, string $value, int $isDraft = 0): void
    {
        DB::table(self::BLOG_TRANSLATIONS_TABLE)->insert([
            'translation_type' => $type,
            'translation_id' => $id,
            'locale' => $locale,
            'key' => $key,
            'value' => $value,
            'is_draft' => $isDraft,
        ]);
    }

    private function insertRestockRequest(int $productId, string $variant): int
    {
        $id = DB::table('restock_products')->insertGetId([
            'product_id' => $productId,
            'business_module' => BusinessModule::RETAIL,
            'variant' => $variant,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->indexAdvancedSearchRecord(modelClass: RestockProduct::class, id: $id);

        return $id;
    }

    private function insertBrandWithTranslation(string $translation): int
    {
        $brandId = DB::table('brands')->insertGetId([
            'name' => self::PROBE.' brand '.uniqid(),
            'business_module' => BusinessModule::RETAIL,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('translations')->insert([
            'translationable_type' => 'App\\Models\\Brand',
            'translationable_id' => $brandId,
            'locale' => 'bn',
            'key' => 'name',
            'value' => $translation,
        ]);

        return $brandId;
    }
}
