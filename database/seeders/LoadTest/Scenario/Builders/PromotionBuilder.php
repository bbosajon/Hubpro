<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use App\Enums\DealType;
use App\Services\New\Clearance\StockClearanceSetupService;
use App\Services\New\CouponService;
use App\Services\New\ProductService;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\Registry;

class PromotionBuilder extends Builder
{
    private const COUPON_TYPE_WEIGHTS = [CouponService::TYPE_DISCOUNT_ON_PURCHASE => 70, CouponService::TYPE_FREE_DELIVERY => 20, CouponService::TYPE_FIRST_ORDER => 10];

    private const DEAL_TITLES = ['Mega Weekend Sale', 'Eid Festive Deals', 'Winter Clearance', 'Back to School', 'Black Friday Blast', 'Summer Splash', 'New Year Bonanza', 'Payday Offers'];

    private const ACTIVE_FLASH_DEALS = 3;

    private const RETAIL_BANNER_TYPES = ['Main Banner', 'Popup Banner', 'Footer Banner', 'Top Side Banner', 'Main Section Banner'];

    private const WHOLESALE_BANNER_TYPES = ['Main Banner', 'Main Section Banner'];

    private const BANNER_THEMES = ['default' => 70, 'theme_aster' => 30];

    private const RESTOCK_WINDOW_DAYS = 60;

    private const BANNER_RESOURCE_WEIGHTS = ['product' => 35, 'category' => 30, 'brand' => 15, 'shop' => 10, 'custom' => 10];

    public function name(): string
    {
        return 'promotions';
    }

    public function primaryTable(): string
    {
        return 'coupons';
    }

    public function tables(): array
    {
        return ['coupons', 'flash_deals', 'flash_deal_products', 'deal_of_the_days', 'stock_clearance_setups', 'stock_clearance_products', 'restock_products', 'restock_product_customers', 'banners', 'most_demandeds'];
    }

    public function plannedRowCount(): int
    {
        return $this->volume->count('coupons') + $this->volume->count('banners') + $this->volume->count('most_demanded') + $this->volume->count('flash_deal_products') + $this->volume->count('clearance_products') + $this->volume->count('restock_products') + $this->volume->count('restock_requests');
    }

    public function build(): void
    {
        $this->buildMissingSteps();
    }

    protected function steps(): array
    {
        return [
            'coupons' => fn () => $this->buildCoupons(),
            'flash_deals' => fn () => $this->buildFlashDeals(),
            'deal_of_the_days' => fn () => $this->buildDealsOfTheDay(),
            'stock_clearance_setups' => fn () => $this->buildClearance(),
            'restock_products' => fn () => $this->buildRestockRequests(),
            'banners' => fn () => $this->buildBanners(),
            'most_demandeds' => fn () => $this->buildMostDemanded(),
        ];
    }

    private function buildBanners(): void
    {
        foreach ([BusinessModule::RETAIL => self::RETAIL_BANNER_TYPES, BusinessModule::WHOLESALE => self::WHOLESALE_BANNER_TYPES] as $businessModule => $bannerTypes) {
            $products = $this->registry->sellableProducts($businessModule);
            $categories = $this->registry->categories($businessModule);
            $brandIds = $this->registry->brandIds($businessModule);
            $shopIds = array_column($this->registry->approvedSellers(), 'shop_id');

            for ($index = 0; $index < $this->volume->count('banners'); $index++) {
                $resourceType = (string) $this->random->weighted(self::BANNER_RESOURCE_WEIGHTS);
                $resourceId = match (true) {
                    $resourceType === 'product' && $products !== [] => $this->random->pick($products)['id'],
                    $resourceType === 'category' && $categories !== [] => (int) $this->random->pick($categories)['id'],
                    $resourceType === 'brand' && $brandIds !== [] => $this->random->pick($brandIds),
                    $resourceType === 'shop' && $shopIds !== [] => (int) $this->random->pick($shopIds),
                    default => null,
                };
                $title = $this->random->pick(self::DEAL_TITLES);

                $this->writer->add('banners', [
                    'photo' => $this->images->pick(ImagePool::BANNER),
                    'banner_type' => $this->random->pick($bannerTypes),
                    'theme' => (string) $this->random->weighted(self::BANNER_THEMES),
                    'business_module' => $businessModule,
                    'published' => $this->random->chance(0.6) ? 1 : 0,
                    'url' => $resourceId === null ? 'https://loadtest.test/offers/'.($index + 1) : null,
                    'resource_type' => $resourceId === null ? 'custom' : $resourceType,
                    'resource_id' => $resourceId,
                    'title' => $title,
                    'sub_title' => 'Up to '.$this->random->int(10, 60).'% off',
                    'button_text' => 'Shop now',
                    'background_color' => '#FFF4E5',
                    ...$this->timestamps($this->timeline->moment()),
                ]);
            }
        }
    }

    private function buildMostDemanded(): void
    {
        $products = $this->registry->sellableProducts(BusinessModule::RETAIL);

        for ($index = 0; $index < $this->volume->count('most_demanded') && $products !== []; $index++) {
            $this->writer->add('most_demandeds', [
                'banner' => $this->images->pick(ImagePool::MOST_DEMANDED),
                'product_id' => $this->random->pick($products)['id'],
                'status' => $index === 0 ? 1 : 0,
                ...$this->timestamps($this->timeline->moment()),
            ]);
        }
    }

    private function buildCoupons(): void
    {
        $sellerIds = array_column($this->registry->approvedSellers(), 'id');

        for ($index = 0; $index < $this->volume->count('coupons'); $index++) {
            $isSellerCoupon = $sellerIds !== [] && $this->random->chance(0.55);
            $couponType = (string) $this->random->weighted(self::COUPON_TYPE_WEIGHTS);
            $isPercentage = $this->random->chance(0.6);
            $startsAt = $this->timeline->moment();

            $this->writer->add('coupons', [
                'added_by' => $isSellerCoupon ? CouponService::ADDED_BY_SELLER : CouponService::ADDED_BY_ADMIN,
                'business_module' => $this->random->chance(0.75) ? BusinessModule::RETAIL : BusinessModule::WHOLESALE,
                'coupon_type' => $couponType,
                'coupon_bearer' => $isSellerCoupon ? CouponService::BEARER_SELLER : CouponService::BEARER_INHOUSE,
                'seller_id' => $isSellerCoupon ? $this->random->pick($sellerIds) : null,
                'customer_id' => 0,
                'title' => $this->random->pick(self::DEAL_TITLES).' Coupon',
                'code' => strtoupper($this->random->token(6)).$index,
                'start_date' => $this->timeline->formatDate($startsAt),
                'expire_date' => $this->timeline->formatDate($startsAt + $this->random->int(7, 120) * 86400),
                'min_purchase' => $this->random->int(0, 100),
                'max_discount' => $isPercentage ? $this->random->int(5, 50) : 0,
                'discount' => $isPercentage ? $this->random->int(5, 30) : $this->random->int(2, 20),
                'discount_type' => $isPercentage ? 'percentage' : 'amount',
                'status' => $this->random->chance(0.85) ? 1 : 0,
                ...$this->timestamps($startsAt),
                'limit' => $this->random->int(0, 200),
            ]);
        }
    }

    private function buildFlashDeals(): void
    {
        $products = $this->registry->sellableProducts(BusinessModule::RETAIL);
        $dealIds = [];

        for ($index = 0; $index < $this->volume->count('flash_deals'); $index++) {
            $isActive = $index < self::ACTIVE_FLASH_DEALS;
            $startsAt = $isActive ? $this->timeline->daysAgo($this->random->int(1, 5)) : $this->timeline->moment();
            $title = $this->random->pick(self::DEAL_TITLES).' '.($index + 1);
            $id = $this->writer->nextId('flash_deals');

            $dealIds[] = $this->writer->add('flash_deals', [
                'id' => $id,
                'title' => $title,
                'start_date' => $this->timeline->formatDate($startsAt),
                'end_date' => $this->timeline->formatDate($startsAt + $this->random->int(3, 30) * 86400),
                'status' => $isActive ? 1 : 0,
                'featured' => $isActive && $index === 0 ? 1 : 0,
                'background_color' => '#FFF4E5',
                'text_color' => '#1F2937',
                'banner' => $this->images->pick(ImagePool::PRODUCT),
                'slug' => $this->slugify($title, $id),
                ...$this->timestamps($startsAt),
                'product_id' => null,
                'deal_type' => $index % 5 === 4 ? DealType::FEATURED : DealType::FLASH,
            ]);
        }

        $pairs = [];
        $target = min($this->volume->count('flash_deal_products'), count($products) * count($dealIds));

        while (count($pairs) < $target && $dealIds !== [] && $products !== []) {
            $dealId = $this->random->pick($dealIds);
            $productId = $products[$this->random->skewedIndex(count($products), 1.3)]['id'];

            if (isset($pairs[$dealId.':'.$productId])) {
                continue;
            }

            $pairs[$dealId.':'.$productId] = true;
            $this->writer->add('flash_deal_products', [
                'flash_deal_id' => $dealId,
                'product_id' => $productId,
                'discount' => $this->random->int(5, 40),
                'discount_type' => 'percent',
                ...$this->timestamps($this->timeline->daysAgo($this->random->int(0, 60))),
            ]);
        }
    }

    private function buildDealsOfTheDay(): void
    {
        $products = $this->registry->sellableProducts(BusinessModule::RETAIL);

        for ($index = 0; $index < $this->volume->count('deals_of_the_day') && $products !== []; $index++) {
            $this->writer->add('deal_of_the_days', [
                'title' => $this->random->pick(self::DEAL_TITLES),
                'product_id' => $this->random->pick($products)['id'],
                'discount' => $this->random->int(5, 35),
                'discount_type' => 'percent',
                'status' => $index === 0 ? 1 : 0,
                ...$this->timestamps($this->timeline->daysAgo($this->random->int(0, 300))),
            ]);
        }
    }

    private function buildClearance(): void
    {
        $productsBySeller = [];

        foreach ($this->registry->sellableProducts(BusinessModule::RETAIL) as $product) {
            $productsBySeller[$product['added_by'] === ProductService::ADDED_BY_ADMIN ? Registry::ADMIN_SELLER_ID : $product['user_id']][] = $product;
        }

        $owners = array_keys($productsBySeller);
        $perSetup = max(intdiv($this->volume->count('clearance_products'), $this->volume->count('clearance_setups')), 1);

        foreach ($this->random->pickMany($owners, $this->volume->count('clearance_setups')) as $ownerId) {
            $this->buildClearanceSetup(ownerId: $ownerId, products: $productsBySeller[$ownerId], productCount: $perSetup);
        }
    }

    private function buildClearanceSetup(int $ownerId, array $products, int $productCount): void
    {
        $isAdmin = $ownerId === Registry::ADMIN_SELLER_ID;
        $shopId = $isAdmin ? 0 : $products[0]['shop_id'];
        $startsAt = $this->timeline->daysAgo($this->random->int(0, 90));
        $isActive = $this->random->chance(0.7) ? 1 : 0;
        $setupId = $this->writer->add('stock_clearance_setups', [
            'setup_by' => $isAdmin ? StockClearanceSetupService::SETUP_BY_ADMIN : StockClearanceSetupService::SETUP_BY_VENDOR,
            'user_id' => $isAdmin ? null : $ownerId,
            'shop_id' => $shopId,
            'is_active' => $isActive,
            'discount_type' => 'product_wise',
            'discount_amount' => 0,
            'offer_active_time' => 'always',
            'offer_active_range_start' => null,
            'offer_active_range_end' => null,
            'show_in_homepage' => $isAdmin ? 1 : 0,
            'show_in_homepage_once' => 0,
            'show_in_shop' => 1,
            'duration_start_date' => $this->stamp($startsAt),
            'duration_end_date' => $this->stamp($startsAt + $this->random->int(15, 120) * 86400),
            ...$this->timestamps($startsAt),
        ]);

        foreach ($this->random->pickMany($products, $productCount) as $product) {
            $this->writer->add('stock_clearance_products', [
                'added_by' => $isAdmin ? StockClearanceSetupService::SETUP_BY_ADMIN : StockClearanceSetupService::SETUP_BY_VENDOR,
                'product_id' => $product['id'],
                'setup_id' => $setupId,
                'user_id' => $isAdmin ? null : $ownerId,
                'shop_id' => $shopId,
                'is_active' => $isActive,
                'discount_type' => 'percentage',
                'discount_amount' => $this->random->int(5, 50),
                ...$this->timestamps($startsAt),
            ]);
        }
    }

    private function buildRestockRequests(): void
    {
        $outOfStock = array_values(array_filter($this->registry->sellableProducts(BusinessModule::RETAIL), static fn (array $product): bool => (int) $product['current_stock'] === 0));
        $customerIds = $this->registry->customerIds();

        if ($outOfStock === [] || $customerIds === []) {
            return;
        }

        $restocks = [];

        foreach ($this->random->pickMany($outOfStock, $this->volume->count('restock_products')) as $product) {
            $requestedAt = $this->timeline->recentMomentAfter(earliest: $product['created_at'], withinDays: self::RESTOCK_WINDOW_DAYS);
            $restocks[] = ['created_at' => $requestedAt, 'id' => $this->writer->add('restock_products', [
                'product_id' => $product['id'],
                'variant' => $product['variants'] === [] ? null : $this->random->pick($product['variants']),
                ...$this->timestamps($requestedAt),
            ])];
        }

        $joinTimes = $this->registry->customerJoinTimes();

        for ($index = 0; $index < $this->volume->count('restock_requests'); $index++) {
            $restock = $restocks[$this->random->skewedIndex(count($restocks))];
            $customerId = $this->random->pick($customerIds);
            $this->writer->add('restock_product_customers', [
                'restock_product_id' => $restock['id'],
                'customer_id' => $customerId,
                'variant' => null,
                ...$this->timestamps($this->timeline->recentMomentAfter(earliest: max($restock['created_at'], $joinTimes[$customerId] ?? 0), withinDays: self::RESTOCK_WINDOW_DAYS)),
            ]);
        }
    }
}
