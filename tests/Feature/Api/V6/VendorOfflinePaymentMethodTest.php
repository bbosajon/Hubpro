<?php

namespace Tests\Feature\Api\V6;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorOfflinePaymentMethodTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VENDOR_URI = 'api/v6/seller/offline-payment-methods';

    private const CUSTOMER_URI = 'api/v6/customer/offline-payment-methods';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_seller_gets_the_same_active_methods_as_the_customer_endpoint(): void
    {
        $seller = $this->requireFixture(ApiTestData::sellerWithApiToken(), 'seller with an API token');

        $vendorResponse = $this->getJson(self::VENDOR_URI, $this->sellerHeaders($seller))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200');

        $this->assertSame(
            $this->getJson(self::CUSTOMER_URI)->json('content'),
            $vendorResponse->json('content'),
        );
    }

    public function test_the_endpoint_requires_a_seller_token(): void
    {
        $this->getJson(self::VENDOR_URI)->assertUnauthorized();
    }
}
