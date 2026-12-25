<?php

namespace Tests\Feature\Api\V6;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Mockery;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\ProductService as AuctionProductService;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class ListLimitControllerClampTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;

    private const OVERSIZED_LIMIT = 100000;

    protected function setUp(): void
    {
        $this->loadModuleJsonWithoutDeprecationOutput();
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    private function loadModuleJsonWithoutDeprecationOutput(): void
    {
        @class_exists(Json::class);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_customer_addresses_clamp_an_oversized_limit(): void
    {
        $customer = $this->requireFixture(ApiTestData::customerWithShippingAddress(), 'customer with a shipping address');

        $response = $this->getJson('api/v6/customer/addresses?limit='.self::OVERSIZED_LIMIT, $this->actingAsCustomer($customer));

        $this->assertClampedPage(response: $response);
    }

    public function test_customer_addresses_still_return_every_row_for_limit_all(): void
    {
        $customer = $this->requireFixture(ApiTestData::customerWithShippingAddress(), 'customer with a shipping address');
        $headers = $this->actingAsCustomer($customer);

        $total = $this->getJson('api/v6/customer/addresses', $headers)->assertOk()->json('content.pagination.total');
        $response = $this->getJson('api/v6/customer/addresses?limit=all', $headers);

        $response->assertOk()->assertJsonPath('content.pagination', null);
        $this->assertCount($total, $response->json('content.data'));
    }

    public function test_vendor_reviews_clamp_an_oversized_limit(): void
    {
        $seller = $this->requireFixture(ApiTestData::sellerWithApiToken(), 'seller with an api token');

        $response = $this->getJson('api/v6/seller/reviews?limit='.self::OVERSIZED_LIMIT, $this->sellerHeaders($seller));

        $this->assertClampedPage(response: $response);
    }

    public function test_vendor_coupons_still_accept_limit_all(): void
    {
        $seller = $this->requireFixture(ApiTestData::sellerWithApiToken(), 'seller with an api token');
        $headers = $this->sellerHeaders($seller);

        $this->assertClampedPage(response: $this->getJson('api/v6/seller/coupons?limit='.self::OVERSIZED_LIMIT, $headers));

        $this->getJson('api/v6/seller/coupons?limit=all', $headers)
            ->assertOk()
            ->assertJsonPath('content.pagination', null);
    }

    public function test_deliveryman_current_orders_clamp_an_oversized_limit(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $this->createRetailOrder($deliveryMan);

        $response = $this->getJson('api/v6/delivery-man/orders/current?limit='.self::OVERSIZED_LIMIT, $this->deliveryManHeaders($deliveryMan));

        $this->assertClampedPage(response: $response);
    }

    public function test_deliveryman_withdraws_clamp_an_oversized_limit_and_still_accept_limit_all(): void
    {
        $deliveryMan = $this->createDeliveryMan();
        $headers = $this->deliveryManHeaders($deliveryMan);

        $this->assertClampedPage(response: $this->getJson('api/v6/delivery-man/withdraws?limit='.self::OVERSIZED_LIMIT, $headers));

        $this->getJson('api/v6/delivery-man/withdraws?limit=all', $headers)
            ->assertOk()
            ->assertJsonPath('content.pagination', null);
    }

    public function test_auction_suggestions_pass_a_clamped_limit_to_the_service(): void
    {
        if (! addon_published_status(moduleName: 'Auction')) {
            $this->markTestSkipped('Auction addon is not published.');
        }

        $productService = Mockery::mock(AuctionProductService::class, [app(AuctionProduct::class)])->makePartial();
        $productService->shouldReceive('getSearchSuggestions')
            ->once()
            ->with('lamp', BaseApiController::LIST_MAX_LIMIT)
            ->andReturn(Collection::make());
        $this->instance(AuctionProductService::class, $productService);

        $this->getJson('api/v6/auction/products/suggestions?search=lamp&limit='.self::OVERSIZED_LIMIT)->assertOk();
    }

    private function assertClampedPage(mixed $response): void
    {
        $response->assertOk()->assertJsonPath('content.pagination.per_page', BaseApiController::LIST_MAX_LIMIT);

        $this->assertLessThanOrEqual(BaseApiController::LIST_MAX_LIMIT, count($response->json('content.data')));
        $this->assertSame(
            min((int) $response->json('content.pagination.total'), BaseApiController::LIST_MAX_LIMIT),
            count($response->json('content.data')),
        );
    }
}
