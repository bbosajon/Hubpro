<?php

namespace Tests\Feature\Api\V6;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\BaseRequest;
use App\Http\Requests\Customer\Brand\ProductListRequest as BrandProductListRequest;
use App\Http\Requests\Customer\Category\ProductListRequest as CategoryProductListRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Http\Requests\Shared\Pagination\ListRequest as AuctionPaginationListRequest;
use Modules\Auction\app\Http\Requests\Shared\Pagination\TaxonomyListRequest as AuctionTaxonomyListRequest;
use Modules\TaxModule\app\Http\Requests\Vendor\Tax\ListRequest as TaxModuleTaxListRequest;
use Modules\Wholesale\app\Http\Requests\Vendor\Tax\ListRequest as WholesaleTaxListRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class GatedLimitBehaviourTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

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

    /** @return array<string, array{class-string<BaseRequest>}> */
    public static function productListRequests(): array
    {
        return [
            'category products' => [CategoryProductListRequest::class],
            'brand products' => [BrandProductListRequest::class],
        ];
    }

    /** @return array<string, array{class-string<BaseRequest>}> */
    public static function allRemovedRequests(): array
    {
        return [
            'auction pagination' => [AuctionPaginationListRequest::class],
            'wholesale tax' => [WholesaleTaxListRequest::class],
            'tax module tax' => [TaxModuleTaxListRequest::class],
        ];
    }

    /** @param class-string<BaseRequest> $requestClass */
    #[DataProvider('productListRequests')]
    public function test_missing_limit_falls_back_to_the_default_page_size(string $requestClass): void
    {
        $request = $this->resolveRequest(requestClass: $requestClass, limit: null);

        $this->assertSame(DEFAULT_DATA_LIMIT, $request->dataLimit());
    }

    /** @param class-string<BaseRequest> $requestClass */
    #[DataProvider('productListRequests')]
    public function test_oversized_product_limit_is_silently_clamped(string $requestClass): void
    {
        $request = $this->resolveRequest(requestClass: $requestClass, limit: '5000');

        $this->assertSame(BaseApiController::LIST_MAX_LIMIT, $request->dataLimit());
    }

    public function test_customer_restock_requests_page_by_default_when_limit_is_missing(): void
    {
        $customer = $this->requireFixture(ApiTestData::customer(), 'customer');

        $response = $this->getJson('api/v6/customer/restock-requests', $this->actingAsCustomer($customer));

        $response->assertOk();
        $this->assertNotNull($response->json('content.pagination'));
        $this->assertSame(DEFAULT_DATA_LIMIT, (int) $response->json('content.pagination.per_page'));
    }

    /** @param class-string<BaseRequest> $requestClass */
    #[DataProvider('allRemovedRequests')]
    public function test_limit_all_is_rejected_where_it_was_removed(string $requestClass): void
    {
        $this->expectException(HttpResponseException::class);

        $this->resolveRequest(requestClass: $requestClass, limit: 'all');
    }

    /** @param class-string<BaseRequest> $requestClass */
    #[DataProvider('allRemovedRequests')]
    public function test_numeric_limit_is_still_accepted_where_all_was_removed(string $requestClass): void
    {
        $request = $this->resolveRequest(requestClass: $requestClass, limit: '25');

        $this->assertSame(25, $request->dataLimit());
    }

    public function test_tax_module_v1_list_clamps_an_oversized_limit(): void
    {
        $limits = [];
        DB::listen(function ($query) use (&$limits): void {
            if (str_contains($query->sql, 'from `taxes`') && str_contains($query->sql, 'limit')) {
                $limits[] = $query->sql;
            }
        });

        $this->getJson('api/v1/vat-tax/get-taxVat-list?limit=5000')->assertOk();

        $this->assertNotEmpty($limits);
        $this->assertMatchesRegularExpression('/limit '.BaseApiController::LIST_MAX_LIMIT.' offset/', $limits[0]);
    }

    public function test_tax_module_v1_list_keeps_a_small_limit(): void
    {
        $limits = [];
        DB::listen(function ($query) use (&$limits): void {
            if (str_contains($query->sql, 'from `taxes`') && str_contains($query->sql, 'limit')) {
                $limits[] = $query->sql;
            }
        });

        $this->getJson('api/v1/vat-tax/get-taxVat-list?limit=7')->assertOk();

        $this->assertNotEmpty($limits);
        $this->assertMatchesRegularExpression('/limit 7 offset/', $limits[0]);
    }

    public function test_taxonomy_request_keeps_all_and_clamps_oversized_limits(): void
    {
        $all = $this->resolveRequest(requestClass: AuctionTaxonomyListRequest::class, limit: 'all');
        $clamped = $this->resolveRequest(requestClass: AuctionTaxonomyListRequest::class, limit: '5000');

        $this->assertSame('all', $all->dataLimit());
        $this->assertSame(BaseApiController::LIST_MAX_LIMIT, (int) $clamped->dataLimit());
    }

    public function test_deliveryman_and_restock_controllers_no_longer_accept_all(): void
    {
        $sources = [
            base_path('app/Http/Controllers/RestAPI/v6/Deliveryman/OrderController.php'),
            base_path('app/Http/Controllers/RestAPI/v6/Deliveryman/NotificationController.php'),
            base_path('Modules/Wholesale/app/Http/Controllers/RestAPI/v6/Deliveryman/OrderController.php'),
            base_path('Modules/Wholesale/app/Http/Controllers/RestAPI/v6/Customer/RestockRequestController.php'),
        ];

        foreach ($sources as $source) {
            $this->assertStringNotContainsString('listArgsAllowingAll', file_get_contents($source), $source);
        }
    }

    public function test_customer_restock_requests_ignore_limit_all(): void
    {
        $customer = $this->requireFixture(ApiTestData::customer(), 'customer');

        $response = $this->getJson('api/v6/customer/restock-requests?limit=all', $this->actingAsCustomer($customer));

        $response->assertOk();
        $this->assertSame(DEFAULT_DATA_LIMIT, (int) $response->json('content.pagination.per_page'));
    }

    /** @param class-string<BaseRequest> $requestClass */
    private function resolveRequest(string $requestClass, ?string $limit): BaseRequest
    {
        $request = $requestClass::create('api/v6/test', 'GET', $limit === null ? [] : ['limit' => $limit]);
        $request->setContainer($this->app)->setRedirector($this->app->make('redirect'));
        $request->validateResolved();

        return $request;
    }
}
