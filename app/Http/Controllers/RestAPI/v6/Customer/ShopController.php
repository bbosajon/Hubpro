<?php

namespace App\Http\Controllers\RestAPI\v6\Customer;

use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Resources\V6\Customer\ShopResource;
use App\Services\New\BusinessSettingService;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\ReviewService;
use App\Services\New\ShopService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class ShopController extends BaseApiController
{
    private const MAX_RATING = 5;

    private const TYPE_ALL = 'all';

    private const TYPE_TOP = 'top';

    private const TYPE_NEW = 'new';

    private const TYPE_RANDOM = 'random';

    private const TYPES = [self::TYPE_ALL, self::TYPE_TOP, self::TYPE_NEW, self::TYPE_RANDOM];

    private const PRIORITY_SETTINGS = [
        self::TYPE_ALL => BusinessSettingService::VENDOR_LIST_PRIORITY,
        self::TYPE_TOP => BusinessSettingService::TOP_VENDOR_LIST_PRIORITY,
    ];

    public function __construct(
        private readonly ShopService $shopService,
        private readonly ProductRetailService $productService,
        private readonly ReviewService $reviewService,
        private readonly OrderService $orderService,
        private readonly BusinessSettingService $businessSettingService,
    ) {}

    #[ApiDoc(
        summary: 'Shop list',
        tag: 'Shop',
        query: [
            'limit' => 'nullable|string',
            'offset' => 'nullable|integer',
            'search' => 'nullable|string',
            'type' => 'nullable|string|in:all,top,new,random',
        ],
        auth: false,
        guard: 'api',
    )]
    public function getList(Request $request): JsonResponse
    {
        $args = [
            'search' => $request->query('search'),
            'type' => $request->query('type'),
        ];
        ['limit' => $limit, 'offset' => $offset] = $this->listArgsAllowingAll(request: $request, defaultLimit: DEFAULT_DATA_LIMIT);
        $type = in_array($args['type'], self::TYPES, true) ? $args['type'] : self::TYPE_ALL;
        $args['type'] = $type;

        $plan = $this->listPlan($type);

        $shops = $this->shopService->getList(
            searchValue: $args['search'],
            dataLimit: $limit,
            page: $offset,
            relations: ['seller'],
            filters: $plan['filters'],
            sortBy: $plan['sort_by'],
        );

        $this->attachSummaries($shops);

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: [
                'data' => ShopResource::collection($shops),
                'params' => $this->paramsFormatter($args),
                'pagination' => $this->paginateFormatter($shops),
            ],
        );
    }

    #[ApiDoc(
        summary: 'Shop details by slug',
        tag: 'Shop',
        status: [404],
        auth: false,
        guard: 'api',
    )]
    public function find(string $slug): JsonResponse
    {
        $shop = $this->shopService->findBy(params: ['slug' => $slug], relations: ['seller']);

        if ($shop === null) {
            return $this->responseFormatter(config: config('response.shop_not_found'));
        }

        $this->attachSummaries(collect([$shop]));

        return $this->responseFormatter(
            config: config('response.data_fetched'),
            content: ['data' => new ShopResource($shop)],
        );
    }

    /** @return array{filters: array<string, mixed>, sort_by: string} */
    private function listPlan(string $type): array
    {
        $filters = [ShopService::FILTER_VISIBLE => true];

        if ($type === self::TYPE_TOP) {
            $filters[ShopService::FILTER_OWNERS] = $this->orderService->getOwnersWithOrders();
        }

        if ($type === self::TYPE_NEW) {
            return ['filters' => $filters, 'sort_by' => ShopService::SORT_LATEST];
        }

        if ($type === self::TYPE_RANDOM) {
            return ['filters' => $filters, 'sort_by' => ShopService::SORT_RANDOM];
        }

        $priority = $this->prioritySetup(settingType: self::PRIORITY_SETTINGS[$type]);

        if (($priority['custom_sorting_status'] ?? 0) != 1) {
            return ['filters' => $filters, 'sort_by' => ShopService::SORT_LATEST];
        }

        return [
            'filters' => $filters + [ShopService::FILTER_PRIORITY_SETUP => $priority],
            'sort_by' => ShopService::SORT_PRIORITY,
        ];
    }

    /** @return array<string, mixed> */
    private function prioritySetup(string $settingType): array
    {
        $value = $this->businessSettingService->getValuesByTypes(types: [$settingType])[$settingType] ?? null;

        return json_decode((string) $value, true) ?: [];
    }

    private function attachSummaries(mixed $shops): void
    {
        $summaries = $this->summariesFor($shops);
        $minimumOrderSettings = $this->businessSettingService->getValuesByTypes(types: [
            BusinessSettingService::MINIMUM_ORDER_AMOUNT_STATUS,
            BusinessSettingService::MINIMUM_ORDER_AMOUNT_BY_SELLER,
            BusinessSettingService::MINIMUM_ORDER_AMOUNT,
        ]);

        foreach ($shops as $shop) {
            foreach ($summaries[$shop->id] as $key => $value) {
                $shop->{$key} = $value;
            }

            $shop->temporary_close_now = $this->shopService->isTemporarilyClosed(shop: $shop);
            $shop->is_vacation_mode_now = $this->shopService->isOnVacationNow(shop: $shop);
            $shop->minimum_order_amount = $this->minimumOrderAmount(shop: $shop, settings: $minimumOrderSettings);
        }
    }

    /** @return array<int, array{avg_rating: float, rating_percentage: int, total_review: int, total_product: int, orders_count: int}> */
    private function summariesFor(mixed $shops): array
    {
        $sellerIds = [];
        $includeInHouse = false;
        foreach ($shops as $shop) {
            $shop->author_type === ShopService::AUTHOR_TYPE_ADMIN
                ? $includeInHouse = true
                : $sellerIds[] = (int) $shop->seller_id;
        }

        $ratings = $this->reviewService->getCachedRatingSummaryByOwners(
            productOwnerQueries: $this->productService->getActiveOwnerQueries(sellerIds: $sellerIds, includeInHouse: $includeInHouse),
        );
        $productCounts = $this->productService->getCachedActiveCountsByOwners(sellerIds: $sellerIds, includeInHouse: $includeInHouse);
        $orders = $this->orderService->getCachedCountsBySellers(sellerIds: $sellerIds, includeInHouse: $includeInHouse);

        $summaries = [];
        foreach ($shops as $shop) {
            $owner = $shop->author_type === ShopService::AUTHOR_TYPE_ADMIN
                ? ProductRetailService::OWNER_IN_HOUSE
                : (int) $shop->seller_id;
            $rating = $ratings[$owner] ?? ['avg_rating' => 0.0, 'total_review' => 0];

            $summaries[$shop->id] = [
                'avg_rating' => $rating['avg_rating'],
                'rating_percentage' => (int) round(($rating['avg_rating'] * 100) / self::MAX_RATING),
                'total_review' => $rating['total_review'],
                'total_product' => $productCounts[$owner] ?? 0,
                'orders_count' => $orders[$owner] ?? 0,
            ];
        }

        return $summaries;
    }

    private function minimumOrderAmount(Model $shop, array $settings): float
    {
        if (! (int) ($settings[BusinessSettingService::MINIMUM_ORDER_AMOUNT_STATUS] ?? 0)) {
            return 0.0;
        }

        if ($shop->author_type === ShopService::AUTHOR_TYPE_ADMIN) {
            return (float) ($settings[BusinessSettingService::MINIMUM_ORDER_AMOUNT] ?? 0);
        }

        return (int) ($settings[BusinessSettingService::MINIMUM_ORDER_AMOUNT_BY_SELLER] ?? 0)
            ? (float) ($shop->seller?->minimum_order_amount ?? 0)
            : 0.0;
    }
}
