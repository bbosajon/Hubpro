<?php

namespace Tests\Feature\Api\V6;

use App\Models\Product;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Services\New\Deal\DealOfTheDayService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProductClearancePriceTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CLEARANCE_PERCENT = 15;

    private const PRODUCT_DISCOUNT_PERCENT = 20;

    private Product $product;

    private int $flashDealId;

    private int $featuredDealId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        config(['search.driver' => 'like']);
        Cache::flush();
        AppCache::forgetAll();

        $this->product = $this->requireFixture(
            Product::query()->where('status', 1)->where('request_status', 1)->where('product_type', 'physical')
                ->where('current_stock', '>', 0)->whereNotNull('brand_id')->whereNotNull('category_id')->orderBy('id')->first(),
            'active physical product with a brand and a category',
        );
        $this->product->forceFill(['discount' => self::PRODUCT_DISCOUNT_PERCENT, 'discount_type' => 'percent'])->save();
        $this->startClearanceSale();
        $this->flashDealId = $this->startDeal(dealType: 'flash_deal');
        $this->featuredDealId = $this->startDeal(dealType: 'feature_deal');
        $this->startDealOfTheDay();
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    #[Test]
    public function every_catalogue_endpoint_carries_the_active_clearance_sale_of_each_product(): void
    {
        $missing = [];

        foreach ($this->catalogueEndpoints() as $uri) {
            $products = $this->productsIn(payload: $this->getJson($uri, ['lang' => 'en'])->assertOk()->json());

            foreach ($products as $product) {
                if (! array_key_exists('clearance_sale', $product)) {
                    $missing[$uri] = 'no clearance_sale key';

                    continue 2;
                }

                if ((int) $product['id'] === $this->product->id && $product['clearance_sale'] === null) {
                    $missing[$uri] = 'active clearance sale left out';

                    continue 2;
                }
            }
        }

        $this->assertSame([], $missing);
    }

    #[Test]
    public function the_deal_of_the_day_product_carries_the_same_clearance_discount_the_product_details_carry(): void
    {
        $deal = $this->getJson('api/v6/deal-of-the-day', ['lang' => 'en'])->assertOk()->json('content.data.product.clearance_sale');
        $details = $this->getJson('api/v6/products/'.$this->product->slug, ['lang' => 'en'])->assertOk()->json('content.data.clearance_sale');

        $this->assertNotNull($deal);
        $this->assertSame($details['discount_type'], $deal['discount_type']);
        $this->assertEquals($details['discount_amount'], $deal['discount_amount']);
    }

    #[Test]
    public function the_customer_compare_list_carries_the_active_clearance_sale(): void
    {
        $customer = $this->requireFixture(User::query()->where('is_active', 1)->where('id', '>', 0)->orderBy('id')->first(), 'active customer');
        DB::table('product_compares')->insert(['user_id' => $customer->id, 'product_id' => $this->product->id, 'created_at' => now(), 'updated_at' => now()]);

        $products = $this->productsIn(payload: $this->getJson('api/v6/customer/compare', [...$this->actingAsCustomer($customer), 'lang' => 'en'])->assertOk()->json());
        $compared = collect($products)->firstWhere('id', $this->product->id);

        $this->assertNotNull($compared);
        $this->assertNotNull($compared['clearance_sale'] ?? null);
    }

    private function catalogueEndpoints(): array
    {
        $shopSlug = $this->shopSlug();

        return array_filter([
            'api/v6/deal-of-the-day',
            'api/v6/flash-deals/'.$this->flashDealId.'/products',
            'api/v6/featured-deals/'.$this->featuredDealId.'/products',
            'api/v6/brands/'.$this->product->brand_id.'/products',
            'api/v6/categories/'.$this->product->category_id.'/products',
            'api/v6/categories/home',
            'api/v6/categories/find-what-you-need',
            'api/v6/clearance-sale/products',
            'api/v6/products/best-selling',
            'api/v6/products/discounted',
            'api/v6/products/featured',
            'api/v6/products/just-for-you',
            'api/v6/products/latest',
            'api/v6/products/most-demanded',
            'api/v6/products/most-searched',
            'api/v6/products/new-arrival',
            'api/v6/products/top-rated',
            'api/v6/products/search?name='.urlencode((string) $this->product->getRawOriginal('name')),
            'api/v6/products/suggestions?name='.urlencode((string) $this->product->getRawOriginal('name')),
            'api/v6/products/'.$this->product->slug.'/related',
            $shopSlug === null ? null : 'api/v6/shops/'.$shopSlug.'/products',
            $shopSlug === null ? null : 'api/v6/shops/'.$shopSlug.'/products/best-selling',
            $shopSlug === null ? null : 'api/v6/shops/'.$shopSlug.'/products/featured',
            $shopSlug === null ? null : 'api/v6/shops/'.$shopSlug.'/products/recommended',
        ]);
    }

    private function productsIn(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        $products = isset($payload['unit_price'], $payload['slug'], $payload['product_type']) && array_key_exists('tax_model', $payload) ? [$payload] : [];

        foreach ($payload as $value) {
            $products = [...$products, ...$this->productsIn(payload: $value)];
        }

        return $products;
    }

    private function shopSlug(): ?string
    {
        return $this->product->added_by === 'admin'
            ? DB::table('shops')->where('author_type', 'admin')->value('slug')
            : DB::table('shops')->where('seller_id', $this->product->user_id)->value('slug');
    }

    private function startClearanceSale(): void
    {
        DB::table('stock_clearance_products')->where('product_id', $this->product->id)->delete();
        $setupId = DB::table('stock_clearance_setups')->insertGetId([
            'setup_by' => $this->product->added_by === 'admin' ? 'admin' : 'vendor',
            'user_id' => $this->product->added_by === 'admin' ? null : $this->product->user_id,
            'is_active' => 1,
            'discount_type' => 'product_wise',
            'discount_amount' => 0,
            'offer_active_time' => 'always',
            'show_in_homepage' => 1,
            'show_in_shop' => 1,
            'duration_start_date' => Carbon::now()->subDay(),
            'duration_end_date' => Carbon::now()->addDays(5),
        ]);
        DB::table('stock_clearance_products')->insert([
            'added_by' => $this->product->added_by === 'admin' ? 'admin' : 'vendor',
            'product_id' => $this->product->id,
            'setup_id' => $setupId,
            'user_id' => $this->product->added_by === 'admin' ? null : $this->product->user_id,
            'is_active' => 1,
            'discount_type' => 'percentage',
            'discount_amount' => self::CLEARANCE_PERCENT,
        ]);
    }

    private function startDeal(string $dealType): int
    {
        $dealId = DB::table('flash_deals')->insertGetId([
            'title' => 'Clearance price '.$dealType,
            'deal_type' => $dealType,
            'status' => 1,
            'featured' => 0,
            'start_date' => Carbon::now()->subDay()->toDateString(),
            'end_date' => Carbon::now()->addDays(5)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('flash_deal_products')->insert(['flash_deal_id' => $dealId, 'product_id' => $this->product->id, 'discount' => 0, 'discount_type' => 'percent', 'created_at' => now(), 'updated_at' => now()]);

        return $dealId;
    }

    private function startDealOfTheDay(): void
    {
        DB::table('deal_of_the_days')->update(['status' => 0]);
        $service = app(DealOfTheDayService::class);
        $deal = $service->create(data: ['title' => ['Clearance deal'], 'lang' => ['en']], product: $this->product);
        $service->updateStatus(id: $deal->id, status: true);
    }
}
