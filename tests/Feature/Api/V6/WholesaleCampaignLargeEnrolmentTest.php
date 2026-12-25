<?php

namespace Tests\Feature\Api\V6;

use App\Enums\BusinessModule;
use App\Models\Category;
use App\Models\Seller;
use App\Services\Cache\AppCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Models\CampaignShop;
use Modules\Wholesale\app\Services\Campaign\CampaignParticipationService;
use Modules\Wholesale\app\Services\Campaign\CampaignService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class WholesaleCampaignLargeEnrolmentTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    private const MYSQL_PLACEHOLDER_LIMIT = 65535;

    private const CLONED_PRODUCTS = 70000;

    private const CLONE_SLUG_PREFIX = 'enrolled-wholesale-clone-';

    private int $largestBindingCount = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        AppCache::forgetAll();
    }

    protected function tearDown(): void
    {
        AppCache::forgetAll();
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_list_counts_only_active_enrolled_products_of_approved_shops(): void
    {
        $title = 'Participation totals fixture '.Str::random(8);
        $campaign = $this->createCampaign(title: $title);
        $active = $this->createProduct();
        $inactive = $this->createProduct(state: ['status' => 0]);

        $this->enrol(campaign: $campaign, discountsByProductId: [$active->id => 10.0, $inactive->id => 10.0]);

        $listed = $this->listedCampaign(title: $title, campaignId: $campaign->id);

        $this->assertSame(1, $listed['total_joined']);
        $this->assertSame(1, $listed['total_products']);
    }

    public function test_the_list_of_a_campaign_with_more_enrolled_products_than_the_placeholder_limit_answers(): void
    {
        $title = 'Large enrolment fixture '.Str::random(8);
        $campaign = $this->createCampaign(title: $title);
        $active = $this->createProduct();
        $inactive = $this->createProduct(state: ['status' => 0]);

        $this->enrol(campaign: $campaign, discountsByProductId: [$active->id => 10.0, $inactive->id => 10.0]);
        $this->cloneAndEnrolProducts(campaignId: $campaign->id, sourceProductId: $active->id);

        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            $this->largestBindingCount = max($this->largestBindingCount, count($bindings));
        });

        $listed = $this->listedCampaign(title: $title, campaignId: $campaign->id);

        $this->assertSame(1, $listed['total_joined']);
        $this->assertSame(self::CLONED_PRODUCTS + 1, $listed['total_products']);
        $this->assertLessThanOrEqual(self::MYSQL_PLACEHOLDER_LIMIT, $this->largestBindingCount);
    }

    private function listedCampaign(string $title, int $campaignId): array
    {
        $response = $this->getJson('api/v6/wholesale/campaigns?limit=100&search='.urlencode($title))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');

        $listed = collect($response->json('content.data'))->firstWhere('id', $campaignId);

        $this->assertNotNull($listed);

        return $listed;
    }

    private function cloneAndEnrolProducts(int $campaignId, int $sourceProductId): void
    {
        $columns = array_values(array_diff(DB::getSchemaBuilder()->getColumnListing('products'), ['id', 'name', 'slug']));
        $columnList = implode(', ', array_map(static fn (string $column): string => '`'.$column.'`', $columns));
        $sourceColumns = implode(', ', array_map(static fn (string $column): string => 'p.`'.$column.'`', $columns));

        DB::statement('SET SESSION cte_max_recursion_depth = '.(self::CLONED_PRODUCTS + 1));
        DB::insert(
            'INSERT INTO products (`name`, `slug`, '.$columnList.')
             WITH RECURSIVE sequence (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM sequence WHERE n < ?)
             SELECT CONCAT("Enrolled wholesale clone ", sequence.n), CONCAT(?, sequence.n), '.$sourceColumns.'
             FROM sequence CROSS JOIN products p WHERE p.id = ?',
            [self::CLONED_PRODUCTS, self::CLONE_SLUG_PREFIX, $sourceProductId],
        );

        $campaignShopId = CampaignShop::query()->where('campaign_id', $campaignId)->value('id');

        DB::insert(
            'INSERT INTO campaign_shop_products (`campaign_shop_id`, `product_id`, `discount`, `created_at`, `updated_at`)
             SELECT ?, id, 10, NOW(), NOW() FROM products WHERE slug LIKE ?',
            [$campaignShopId, self::CLONE_SLUG_PREFIX.'%'],
        );
    }

    private function createCampaign(string $title): Model
    {
        return app(CampaignService::class)->create(data: [
            'lang' => ['en'],
            'title' => [$title],
            'description' => ['Wholesale campaign fixture'],
            'min_discount' => 5,
            'max_discount' => 50,
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
        ]);
    }

    private function enrol(Model $campaign, array $discountsByProductId): void
    {
        app(CampaignParticipationService::class)->enrolShop(
            campaignId: $campaign->id,
            sellerId: $this->seller()->id,
            discountsByProductId: $discountsByProductId,
        );
    }

    private function createProduct(array $state = []): Model
    {
        $product = app(ProductWholesaleService::class)->create(data: [
            'lang' => ['en'],
            'name' => ['Wholesale enrolment product fixture'],
            'description' => ['Wholesale enrolment product fixture'],
            'code' => 'WSENR'.random_int(10000, 99999),
            'category_id' => $this->categoryId(),
            'unit' => 'pc',
            'shipping_cost' => 0,
            'minimum_order_qty' => 1,
            'current_stock' => 100,
            'discount' => 0,
            'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
            'tax_model' => ProductWholesaleService::TAX_MODEL_EXCLUDE,
            'quantity_based_price' => 1,
            'tier_min_qty' => [1],
            'tier_max_qty' => [''],
            'tier_unit_price' => [100],
        ]);

        $product->forceFill(['status' => 1, 'request_status' => 1, ...$state])->save();

        return $product;
    }

    private function seller(): Seller
    {
        return $this->requireFixture(Seller::query()->orderBy('id')->first(), 'seller');
    }

    private function categoryId(): int
    {
        return (int) $this->requireFixture(
            Category::query()->where('business_module', BusinessModule::WHOLESALE)->where('position', 0)->value('id'),
            'wholesale category',
        );
    }
}
