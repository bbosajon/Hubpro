<?php

namespace Tests\Feature\Api\V6;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\TestCase;

class ListLimitClampTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;

    private const OVERSIZED_LIMIT = 100000;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_the_maximum_limit_is_one_hundred(): void
    {
        $this->assertSame(100, BaseApiController::LIST_MAX_LIMIT);
    }

    public function test_product_filter_clamps_an_oversized_limit(): void
    {
        $response = $this->postJson('api/v6/products/filter?limit='.self::OVERSIZED_LIMIT, [], $this->guestParams());

        $response->assertOk();
        $this->assertLessThanOrEqual(BaseApiController::LIST_MAX_LIMIT, count($response->json('content.data.products') ?? $response->json('content.data') ?? []));
        $this->assertLessThanOrEqual(BaseApiController::LIST_MAX_LIMIT, (int) $response->json('content.pagination.per_page', BaseApiController::LIST_MAX_LIMIT));
    }

    public function test_customer_orders_clamp_an_oversized_limit(): void
    {
        $customer = $this->requireFixture(ApiTestData::customerWithDeliveredOrder(), 'customer with a delivered order');

        $response = $this->getJson('api/v6/customer/orders?limit='.self::OVERSIZED_LIMIT, $this->actingAsCustomer($customer));

        $response->assertOk()->assertJsonPath('content.pagination.per_page', BaseApiController::LIST_MAX_LIMIT);
        $this->assertLessThanOrEqual(BaseApiController::LIST_MAX_LIMIT, count($response->json('content.data')));
    }

    public function test_deliveryman_orders_clamp_an_oversized_limit(): void
    {
        $deliveryMan = $this->createDeliveryMan();

        $response = $this->getJson('api/v6/delivery-man/orders?limit='.self::OVERSIZED_LIMIT, $this->deliveryManHeaders($deliveryMan));

        $response->assertOk();
        $this->assertLessThanOrEqual(BaseApiController::LIST_MAX_LIMIT, count($response->json('content.data')));
        $this->assertLessThanOrEqual(BaseApiController::LIST_MAX_LIMIT, (int) $response->json('content.pagination.per_page', BaseApiController::LIST_MAX_LIMIT));
    }

    public function test_categories_and_brands_clamp_an_oversized_limit_instead_of_rejecting_it(): void
    {
        foreach (['categories', 'brands'] as $resource) {
            $response = $this->getJson("api/v6/{$resource}?limit=500", $this->guestParams());

            $response->assertOk();
            $this->assertLessThanOrEqual(BaseApiController::LIST_MAX_LIMIT, count($response->json('content.data') ?? []));
        }
    }

    public function test_a_non_digit_limit_is_left_for_the_rules_to_judge(): void
    {
        $customer = $this->requireFixture(ApiTestData::customerWithDeliveredOrder(), 'customer with a delivered order');

        foreach (['1e5', '5000.5'] as $limit) {
            $this->getJson('api/v6/customer/orders?limit='.$limit, $this->actingAsCustomer($customer))->assertStatus(422);
        }
    }

    public function test_a_limit_below_the_maximum_is_untouched(): void
    {
        $customer = $this->requireFixture(ApiTestData::customerWithDeliveredOrder(), 'customer with a delivered order');

        $this->getJson('api/v6/customer/orders?limit=7', $this->actingAsCustomer($customer))
            ->assertOk()
            ->assertJsonPath('content.pagination.per_page', 7);
    }
}
