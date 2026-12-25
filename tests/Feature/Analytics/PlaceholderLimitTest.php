<?php

namespace Tests\Feature\Analytics;

use App\Enums\LedgerAccount;
use App\Enums\LedgerTag;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Services\Cache\AppCache;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\RestockProductAnalyticsService;
use App\Services\New\Analytics\ReviewAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorEarningsReportBuilder;
use App\Services\New\Analytics\Vendor\VendorReportFigureBuilder;
use App\Services\New\Analytics\WishlistAnalyticsService;
use App\Services\New\Ledger\LedgerReportService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PlaceholderLimitTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const MYSQL_PLACEHOLDER_LIMIT = 65535;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_vendor_earnings_by_order_accept_more_order_ids_than_mysql_placeholders(): void
    {
        $orderIds = range(1, self::MYSQL_PLACEHOLDER_LIMIT + 5000);

        $this->assertIsArray(app(OrderDetailAnalyticsService::class)->getVendorEarningsByOrderAndProductType(orderIds: $orderIds));
    }

    public function test_vendor_earnings_by_order_are_the_same_in_one_batch_or_many(): void
    {
        $orderIds = $this->requireFixture(
            OrderDetail::query()->distinct()->orderBy('order_id')->limit(50)->pluck('order_id')->map(fn (mixed $orderId): int => (int) $orderId)->all() ?: null,
            'order lines',
        );
        $service = app(OrderDetailAnalyticsService::class);

        $padded = $service->getVendorEarningsByOrderAndProductType(orderIds: [...$orderIds, ...range(PHP_INT_MAX - self::MYSQL_PLACEHOLDER_LIMIT, PHP_INT_MAX - 1)]);
        $direct = $service->getVendorEarningsByOrderAndProductType(orderIds: $orderIds);

        ksort($padded);
        ksort($direct);

        $this->assertSame($direct, $padded);
    }

    public function test_seller_scoped_product_figures_equal_the_figures_of_the_seller_product_ids(): void
    {
        $sellerId = $this->requireFixture(Product::query()->where('added_by', 'seller')->value('user_id'), 'vendor products');
        $productIds = Product::query()->ownedBySeller((int) $sellerId)->pluck('id')->all();
        $from = Carbon::now()->subYears(5);
        $to = Carbon::now();
        $reviews = app(ReviewAnalyticsService::class);
        $wishlists = app(WishlistAnalyticsService::class);
        $restocks = app(RestockProductAnalyticsService::class);

        $bySeller = fn (): array => [
            $reviews->getRatingTotals(productSellerId: (int) $sellerId),
            $reviews->getRatingCounts(from: $from, to: $to, productSellerId: (int) $sellerId),
            $wishlists->countBetween(from: $from, to: $to, productSellerId: (int) $sellerId),
            $wishlists->getMostWishlistedProducts(limit: 5, productSellerId: (int) $sellerId),
            $restocks->getRequestCountsByProduct(productSellerId: (int) $sellerId),
        ];
        $byIds = fn (): array => [
            $reviews->getRatingTotals(productIds: $productIds),
            $reviews->getRatingCounts(productIds: $productIds, from: $from, to: $to),
            $wishlists->countBetween(from: $from, to: $to, productIds: $productIds),
            $wishlists->getMostWishlistedProducts(limit: 5, productIds: $productIds),
            $restocks->getRequestCountsByProduct(productIds: $productIds),
        ];

        AppCache::forgetAll();
        $sellerFigures = $bySeller();
        AppCache::forgetAll();

        $this->assertEquals($byIds(), $sellerFigures);
    }

    public function test_vendor_delivered_orders_beyond_mysql_placeholders_give_the_same_earnings_and_list(): void
    {
        $sellerId = (int) $this->requireFixture(
            DB::table('ledger_entries')->where('party_type', LedgerAccount::PARTY_SELLER)->value('party_id'),
            'vendor ledger entries',
        );
        $period = ['start' => Carbon::create(2001), 'end' => Carbon::now()->endOfDay()];
        $builder = app(VendorEarningsReportBuilder::class);
        $deliveredOrderIds = $builder->deliveredOrderIds(sellerId: $sellerId, earnings: ['source' => VendorReportFigureBuilder::SOURCE_LEDGER], period: $period, module: null);
        $deliveredOrderIdQuery = $builder->deliveredOrderIdQuery(sellerId: $sellerId, period: $period, module: null);
        $netArguments = ['accountCode' => LedgerAccount::PAYABLE_TO_VENDORS, 'partyType' => LedgerAccount::PARTY_SELLER, 'partyId' => $sellerId, 'excludedTags' => [LedgerTag::PAYOUT]];
        $ledger = app(LedgerReportService::class);

        $netByIdList = $ledger->getPartyNetByOrder(...$netArguments, orderIds: $deliveredOrderIds);
        $netByPaddedIdList = $ledger->getPartyNetByOrder(...$netArguments, orderIds: [...$deliveredOrderIds, ...range(PHP_INT_MAX - self::MYSQL_PLACEHOLDER_LIMIT, PHP_INT_MAX - 1)]);
        ksort($netByIdList);
        ksort($netByPaddedIdList);

        $expectedIds = Order::query()
            ->where('seller_is', 'seller')
            ->where('seller_id', $sellerId)
            ->where(fn (Builder $query) => $query->whereIn('id', $deliveredOrderIds)
                ->orWhere(fn (Builder $held) => $held->whereNotIn('id', $deliveredOrderIds)->whereHas('orderTransaction', fn (Builder $transaction) => $transaction->where('status', 'hold')->whereBetween('created_at', [$period['start'], $period['end']]))))
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();
        $list = app(OrderAnalyticsService::class)->getVendorSettledAndHeldOrders(
            from: $period['start'],
            to: $period['end'],
            settledOrderIds: $deliveredOrderIdQuery,
            sellerId: $sellerId,
            businessModule: null,
            includesSettled: true,
            includesHeld: true,
            searchValue: null,
            dataLimit: max(count($expectedIds), 1),
            page: 1,
        );

        $this->assertEquals($netByIdList, $netByPaddedIdList);
        $this->assertSame(count($expectedIds), $list->total());
        $this->assertSame($expectedIds, $list->getCollection()->pluck('id')->map(fn (mixed $id): int => (int) $id)->sort()->values()->all());
    }
}
