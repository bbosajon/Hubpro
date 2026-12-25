<?php

namespace App\Services\New\Analytics;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\CustomerService;
use App\Services\New\DeliveryManService;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\ShopService;
use App\Services\New\VendorService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AdminDashboardBuilder
{
    public const DEFAULT_STATISTICS_TYPE = OrderService::DATE_TYPE_THIS_YEAR;

    public const ORDER_STATUS_CACHE_KEY = 'dashboard-statistics.order-status';

    public const ORDER_STATUS_CACHE_GROUPS = [CacheGroup::REPORTS, CacheGroup::CUSTOMER_REPORTS];

    public const TOP_SELLING_RANKS_CACHE_KEY = 'dashboard-statistics.top-selling-ranks';

    public const TOP_SELLING_RANKS_CACHE_GROUPS = [CacheGroup::REPORTS];

    public const MOST_RATED_RANKS_CACHE_KEY = 'dashboard-statistics.most-rated-ranks';

    public const MOST_RATED_RANKS_CACHE_GROUPS = [CacheGroup::CATALOG_REPORTS, CacheGroup::REVIEW_REPORTS];

    public const TOP_CUSTOMERS_CACHE_KEY = 'dashboard-statistics.top-customers';

    public const TOP_CUSTOMERS_CACHE_GROUPS = [CacheGroup::REPORTS, CacheGroup::CUSTOMER_REPORTS];

    public const TOP_DELIVERY_MEN_CACHE_KEY = 'dashboard-statistics.top-delivery-men';

    public const TOP_DELIVERY_MEN_CACHE_GROUPS = [CacheGroup::REPORTS, CacheGroup::REVIEW_REPORTS];

    public const TOP_VENDORS_CACHE_KEY = 'dashboard-statistics.top-vendors';

    public const TOP_VENDORS_CACHE_GROUPS = [CacheGroup::CATALOG_REPORTS, CacheGroup::WISHLIST_REPORTS];

    private const TOP_PRODUCT_LIST_KEYS = ['topSellProduct', 'mostRatedProducts', 'vendorTopSellProduct', 'vendorMostRatedProducts'];

    private const TOP_VENDOR_LIST_KEYS = ['topVendorByEarning', 'topVendorListByWishlist'];

    public function __construct(
        private readonly OrderService $orderService,
        private readonly VendorService $vendorService,
        private readonly ShopService $shopService,
        private readonly ProductRetailService $productService,
        private readonly CustomerService $customerService,
        private readonly DeliveryManService $deliveryManService,
    ) {}

    public static function orderStatusCacheParams(string $statisticsType): array
    {
        return ['statistics_type' => $statisticsType, 'as_of' => Carbon::today()->toDateString()];
    }

    public function getOrderStatusFigures(string $statisticsType): array
    {
        return AppCache::rememberStale(
            group: self::ORDER_STATUS_CACHE_GROUPS,
            key: self::ORDER_STATUS_CACHE_KEY,
            params: self::orderStatusCacheParams(statisticsType: $statisticsType),
            build: fn (): array => $this->buildOrderStatusFigures(statisticsType: $statisticsType),
        );
    }

    public function getTopLists(): array
    {
        $topSellingRanks = AppCache::rememberStale(group: self::TOP_SELLING_RANKS_CACHE_GROUPS, key: self::TOP_SELLING_RANKS_CACHE_KEY, build: fn (): array => $this->buildTopSellingRanks());
        $mostRatedRanks = AppCache::rememberStale(group: self::MOST_RATED_RANKS_CACHE_GROUPS, key: self::MOST_RATED_RANKS_CACHE_KEY, build: fn (): array => $this->buildMostRatedRanks());
        $topLists = [
            'topSellProduct' => $topSellingRanks['topSellProduct'],
            'mostRatedProducts' => $mostRatedRanks['mostRatedProducts'],
            'vendorTopSellProduct' => $topSellingRanks['vendorTopSellProduct'],
            'vendorMostRatedProducts' => $mostRatedRanks['vendorMostRatedProducts'],
            'top_customer' => AppCache::rememberStale(group: self::TOP_CUSTOMERS_CACHE_GROUPS, key: self::TOP_CUSTOMERS_CACHE_KEY, build: fn (): Collection => $this->buildTopCustomers()),
            'topRatedDeliveryMan' => AppCache::rememberStale(group: self::TOP_DELIVERY_MEN_CACHE_GROUPS, key: self::TOP_DELIVERY_MEN_CACHE_KEY, build: fn (): Collection|LengthAwarePaginator => $this->buildTopDeliveryMen()),
        ];

        foreach (self::TOP_PRODUCT_LIST_KEYS as $listKey) {
            $topLists[$listKey] = $this->productService->getRankedDisplayProducts(rankedRows: $topLists[$listKey]);
        }

        $topLists['top_customer'] = $this->customerService->withCurrentDisplayFields(records: $topLists['top_customer']);
        $topLists['topRatedDeliveryMan'] = $this->deliveryManService->withCurrentDisplayFields(records: $topLists['topRatedDeliveryMan']);

        return $topLists;
    }

    public function getTopVendors(): array
    {
        $topVendors = AppCache::rememberStale(group: self::TOP_VENDORS_CACHE_GROUPS, key: self::TOP_VENDORS_CACHE_KEY, build: fn (): array => $this->buildTopVendors());

        foreach (self::TOP_VENDOR_LIST_KEYS as $listKey) {
            $topVendors[$listKey] = $this->vendorService->withCurrentDisplayFields(records: $topVendors[$listKey]);
            $this->shopService->withCurrentDisplayFields(records: $topVendors[$listKey]->pluck('shop')->filter()->values());
        }

        return $topVendors;
    }

    private function buildOrderStatusFigures(string $statisticsType): array
    {
        $createdBetween = $this->statisticsDateRange(statisticsType: $statisticsType);
        $statusCounts = $this->orderService->getStatusCounts(filters: [OrderService::FILTER_DATE_TYPE => $statisticsType]);

        return [
            'order' => array_sum($statusCounts),
            'failed' => $statusCounts[OrderService::STATUS_FAILED] ?? 0,
            'pending' => $statusCounts[OrderService::STATUS_PENDING] ?? 0,
            'returned' => $statusCounts[OrderService::STATUS_RETURNED] ?? 0,
            'canceled' => $statusCounts[OrderService::STATUS_CANCELED] ?? 0,
            'confirmed' => $statusCounts[OrderService::STATUS_CONFIRMED] ?? 0,
            'delivered' => $statusCounts[OrderService::STATUS_DELIVERED] ?? 0,
            'processing' => $statusCounts[OrderService::STATUS_PROCESSING] ?? 0,
            'out_for_delivery' => $statusCounts[OrderService::STATUS_OUT_FOR_DELIVERY] ?? 0,
            'store' => $this->vendorService->count(filters: [VendorService::FILTER_JOINED_BETWEEN => $createdBetween]),
            'product' => $this->productService->count(filters: [ProductRetailService::FILTER_CREATED_BETWEEN => $createdBetween]),
            'customer' => $this->customerService->count(filters: [
                CustomerService::FILTER_EXCLUDE_WALKING_CUSTOMER => true,
                CustomerService::FILTER_JOINED_BETWEEN => $createdBetween,
            ]),
        ];
    }

    private function buildTopSellingRanks(): array
    {
        return [
            'topSellProduct' => $this->productService->getSellerTopSellingRanks(
                sellerId: null,
                limit: DASHBOARD_TOP_SELL_DATA_LIMIT,
                addedBy: ProductRetailService::ADDED_BY_IN_HOUSE,
            ),
            'vendorTopSellProduct' => $this->productService->getSellerTopSellingRanks(
                sellerId: null,
                limit: DASHBOARD_TOP_SELL_DATA_LIMIT,
            ),
        ];
    }

    private function buildMostRatedRanks(): array
    {
        return [
            'mostRatedProducts' => $this->productService->getSellerMostPopularRanks(
                sellerId: null,
                limit: DASHBOARD_DATA_LIMIT,
                addedBy: ProductRetailService::ADDED_BY_IN_HOUSE,
            ),
            'vendorMostRatedProducts' => $this->productService->getSellerMostPopularRanks(
                sellerId: null,
                limit: DASHBOARD_DATA_LIMIT,
            ),
        ];
    }

    private function buildTopCustomers(): Collection
    {
        return $this->customerService->getTopSpenders(
            limit: DASHBOARD_DATA_LIMIT,
            filters: ['is_active' => 1, CustomerService::FILTER_EXCLUDE_WALKING_CUSTOMER => true],
        );
    }

    private function buildTopDeliveryMen(): Collection|LengthAwarePaginator
    {
        return $this->deliveryManService->getList(
            dataLimit: DASHBOARD_DATA_LIMIT,
            withCount: ['deliveredOrders'],
            filters: ['seller_id' => DeliveryManService::SELLER_ADMIN, DeliveryManService::FILTER_HAS_DELIVERED_ORDERS => true],
            sortBy: DeliveryManService::SORT_TOP_RATED,
        );
    }

    private function buildTopVendors(): array
    {
        return [
            'topVendorByEarning' => $this->vendorsHavingShop(vendors: $this->vendorService->getList(
                dataLimit: DASHBOARD_DATA_LIMIT,
                relations: ['shop'],
                filters: [VendorService::FILTER_HAS_EARNING => true],
                sortBy: VendorService::SORT_TOTAL_EARNING,
            )),
            'topVendorListByWishlist' => $this->vendorsHavingShop(vendors: $this->vendorService->getList(
                dataLimit: DASHBOARD_DATA_LIMIT,
                relations: ['shop'],
                withCount: ['product as wishlist_count' => fn (Builder $product) => $product->whereHas('wishList')],
                filters: [VendorService::FILTER_HAS_WISHLISTED_PRODUCTS => true],
                sortBy: VendorService::SORT_WISHLIST_COUNT,
            )),
        ];
    }

    private function vendorsHavingShop(LengthAwarePaginator $vendors): Collection
    {
        return collect($vendors->items())->filter(fn ($vendor) => $vendor->shop !== null)->values();
    }

    private function statisticsDateRange(string $statisticsType): array
    {
        return match ($statisticsType) {
            OrderService::DATE_TYPE_TODAY => [now()->startOfDay(), now()->endOfDay()],
            OrderService::DATE_TYPE_THIS_WEEK => [now()->startOfWeek(), now()->endOfWeek()],
            OrderService::DATE_TYPE_THIS_MONTH => [now()->startOfMonth(), now()->endOfMonth()],
            OrderService::DATE_TYPE_THIS_YEAR => [now()->startOfYear(), now()->endOfYear()],
            default => [],
        };
    }
}
