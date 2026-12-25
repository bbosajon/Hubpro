<?php

namespace Tests\Feature\Api\V6;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\BaseRequest;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Exceptions\HttpResponseException;
use Modules\Auction\app\Http\Requests\Shared\Pagination\ListRequest as AuctionPaginationListRequest;
use Modules\Auction\app\Http\Requests\Shared\Pagination\TaxonomyListRequest as AuctionTaxonomyListRequest;
use Modules\Auction\app\Http\Requests\Shared\Report\SalesFilterRequest;
use Modules\Auction\app\Http\Requests\Shared\Report\TransactionListRequest;
use Modules\Auction\app\Http\Requests\Vendor\Report\VatReportRequest;
use Modules\TaxModule\app\Http\Requests\Vendor\Tax\ListRequest as TaxModuleTaxListRequest;
use Modules\TaxModule\app\Http\Requests\Vendor\TaxReport\ListRequest as TaxModuleTaxReportListRequest;
use Modules\Wholesale\app\Http\Requests\Customer\Shop\ListRequest as WholesaleShopListRequest;
use Modules\Wholesale\app\Http\Requests\Vendor\Order\ListRequest as WholesaleOrderListRequest;
use Modules\Wholesale\app\Http\Requests\Vendor\Restock\ListRequest as WholesaleRestockListRequest;
use Modules\Wholesale\app\Http\Requests\Vendor\Tax\ListRequest as WholesaleTaxListRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ModuleListLimitClampTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OVERSIZED_LIMIT = 5000;

    private const WHOLESALE_ORDER_LIST_URI = 'api/v6/wholesale/seller/orders';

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
    public static function limitedRequests(): array
    {
        return [
            'auction pagination' => [AuctionPaginationListRequest::class],
            'auction taxonomy' => [AuctionTaxonomyListRequest::class],
            'auction sales report' => [SalesFilterRequest::class],
            'auction transactions' => [TransactionListRequest::class],
            'auction vat report' => [VatReportRequest::class],
            'wholesale restock' => [WholesaleRestockListRequest::class],
            'wholesale shops' => [WholesaleShopListRequest::class],
            'wholesale orders' => [WholesaleOrderListRequest::class],
            'wholesale tax' => [WholesaleTaxListRequest::class],
            'tax module tax' => [TaxModuleTaxListRequest::class],
            'tax module tax report' => [TaxModuleTaxReportListRequest::class],
        ];
    }

    /** @param class-string<BaseRequest> $requestClass */
    #[DataProvider('limitedRequests')]
    public function test_oversized_limit_is_clamped_on_api_requests(string $requestClass): void
    {
        $request = $this->resolveRequest(requestClass: $requestClass, uri: 'api/v6/test', limit: (string) self::OVERSIZED_LIMIT);

        $this->assertSame(BaseApiController::LIST_MAX_LIMIT, (int) $request->validated('limit'));
        $this->assertSame(BaseApiController::LIST_MAX_LIMIT, (int) $request['limit']);
    }

    /** @param class-string<BaseRequest> $requestClass */
    #[DataProvider('limitedRequests')]
    public function test_limit_within_the_bound_is_left_alone(string $requestClass): void
    {
        $request = $this->resolveRequest(requestClass: $requestClass, uri: 'api/v6/test', limit: '25');

        $this->assertSame(25, (int) $request->validated('limit'));
    }

    /** @param class-string<BaseRequest> $requestClass */
    #[DataProvider('limitedRequests')]
    public function test_non_api_requests_keep_their_limit(string $requestClass): void
    {
        $request = $this->resolveRequest(requestClass: $requestClass, uri: 'admin/test', limit: (string) self::OVERSIZED_LIMIT);

        $this->assertSame(self::OVERSIZED_LIMIT, (int) $request->validated('limit'));
    }

    public function test_all_is_rejected_where_it_was_removed(): void
    {
        foreach ([AuctionPaginationListRequest::class, WholesaleTaxListRequest::class, TaxModuleTaxListRequest::class] as $requestClass) {
            try {
                $this->resolveRequest(requestClass: $requestClass, uri: 'api/v6/test', limit: 'all');
                $this->fail($requestClass.' accepted limit=all');
            } catch (HttpResponseException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_all_is_still_accepted_on_the_auction_taxonomy_request(): void
    {
        $request = $this->resolveRequest(requestClass: AuctionTaxonomyListRequest::class, uri: 'api/v6/test', limit: 'all');

        $this->assertSame('all', $request->validated('limit'));
    }

    public function test_wholesale_vendor_order_list_never_pages_past_the_bound(): void
    {
        $seller = Seller::query()
            ->where('status', 'approved')
            ->where('id', '!=', 1)
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->first();

        $this->requireFixture($seller, 'approved vendor seller');

        $response = $this->getJson(
            self::WHOLESALE_ORDER_LIST_URI.'?'.http_build_query(['limit' => self::OVERSIZED_LIMIT]),
            $this->sellerHeaders($seller),
        );

        if ($response->status() === 403) {
            $this->markTestSkipped('Wholesale is not enabled for this seller.');
        }

        $response->assertOk();
        $this->assertLessThanOrEqual(BaseApiController::LIST_MAX_LIMIT, count($response->json('content.data')));
        $this->assertLessThanOrEqual(BaseApiController::LIST_MAX_LIMIT, (int) $response->json('content.pagination.per_page'));
    }

    /** @param class-string<BaseRequest> $requestClass */
    private function resolveRequest(string $requestClass, string $uri, string $limit): BaseRequest
    {
        $request = $requestClass::create($uri, 'GET', ['limit' => $limit]);
        $request->setContainer($this->app)->setRedirector($this->app->make('redirect'));
        $request->validateResolved();

        return $request;
    }
}
