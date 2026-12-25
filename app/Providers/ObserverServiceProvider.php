<?php

namespace App\Providers;

use App\Enums\CacheGroup;
use App\Models\AnalyticScript;
use App\Models\Attachment;
use App\Models\Attribute;
use App\Models\Author;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\BusinessPage;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Color;
use App\Models\Coupon;
use App\Models\Currency;
use App\Models\DealOfTheDay;
use App\Models\DeliveryCountryCode;
use App\Models\DeliveryMan;
use App\Models\DeliveryZipCode;
use App\Models\DigitalProductAuthor;
use App\Models\DigitalProductPublishingHouse;
use App\Models\FlashDeal;
use App\Models\FlashDealProduct;
use App\Models\HelpTopic;
use App\Models\LoginSetup;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderTransaction;
use App\Models\Product;
use App\Models\ProductRetail;
use App\Models\ProductTag;
use App\Models\PublishingHouse;
use App\Models\RefundRequest;
use App\Models\Review;
use App\Models\RobotsMetaContent;
use App\Models\Seller;
use App\Models\SellerWallet;
use App\Models\Setting;
use App\Models\ShippingMethod;
use App\Models\ShippingType;
use App\Models\Shop;
use App\Models\SocialMedia;
use App\Models\StockClearanceProduct;
use App\Models\StockClearanceSetup;
use App\Models\Tag;
use App\Models\User;
use App\Models\Wishlist;
use App\Observers\Cache\CacheGroupObserver;
use App\Observers\Cache\ShopOrderCountCacheObserver;
use App\Observers\Erp\RefundWebhookObserver;
use App\Observers\Erp\VendorWebhookObserver;
use App\Observers\OrderClosingObserver;
use App\Observers\OrderDailySummaryObserver;
use App\Observers\OrderDetailAggregateObserver;
use App\Observers\OrderDetailDailySummaryObserver;
use App\Observers\OrderTransactionDailySummaryObserver;
use App\Observers\ProductDiscountedPriceObserver;
use App\Observers\ProductFacetCountObserver;
use App\Observers\ProductPortfolioCountObserver;
use App\Observers\RefundCommissionShareObserver;
use App\Observers\RefundRequestDailySummaryObserver;
use App\Observers\ReviewAggregateObserver;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class ObserverServiceProvider extends ServiceProvider
{
    private const OBSERVERS = [
        Review::class => ReviewAggregateObserver::class,
        OrderDetail::class => OrderDetailAggregateObserver::class,
        Order::class => OrderClosingObserver::class,
        Product::class => ProductDiscountedPriceObserver::class,
    ];

    public function boot(): void
    {
        foreach (self::OBSERVERS as $model => $observer) {
            $model::observe($observer);
        }

        CacheGroupObserver::watch(model: BusinessSetting::class, groups: [CacheGroup::SETTINGS]);
        CacheGroupObserver::watch(model: Setting::class, groups: [CacheGroup::SETTINGS]);
        CacheGroupObserver::watch(model: LoginSetup::class, groups: [CacheGroup::SETTINGS]);
        CacheGroupObserver::watch(model: SocialMedia::class, groups: [CacheGroup::SETTINGS]);
        CacheGroupObserver::watch(model: AnalyticScript::class, groups: [CacheGroup::SETTINGS]);
        CacheGroupObserver::watch(model: Currency::class, groups: [CacheGroup::SETTINGS]);
        CacheGroupObserver::watch(model: Currency::class, groups: [CacheGroup::REPORTS, CacheGroup::VENDOR_REPORTS, CacheGroup::CATALOG_REPORTS], onlyColumns: ['exchange_rate']);
        CacheGroupObserver::watch(model: Category::class, groups: [CacheGroup::CATEGORIES]);
        CacheGroupObserver::watch(model: Brand::class, groups: [CacheGroup::BRANDS]);
        CacheGroupObserver::watch(model: Brand::class, groups: [CacheGroup::PRODUCTS], onlyColumns: ['status']);
        CacheGroupObserver::watch(model: Attribute::class, groups: [CacheGroup::ATTRIBUTES]);
        CacheGroupObserver::watch(model: Color::class, groups: [CacheGroup::ATTRIBUTES]);
        CacheGroupObserver::watch(model: Tag::class, groups: [CacheGroup::TAXONOMY]);
        CacheGroupObserver::watch(model: ProductTag::class, groups: [CacheGroup::TAXONOMY]);
        CacheGroupObserver::watch(model: Author::class, groups: [CacheGroup::TAXONOMY]);
        CacheGroupObserver::watch(model: PublishingHouse::class, groups: [CacheGroup::TAXONOMY]);
        CacheGroupObserver::watch(model: DigitalProductAuthor::class, groups: [CacheGroup::TAXONOMY]);
        CacheGroupObserver::watch(model: DigitalProductPublishingHouse::class, groups: [CacheGroup::TAXONOMY]);
        CacheGroupObserver::watch(model: Product::class, groups: [CacheGroup::PRODUCTS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS], ignoring: ['updated_at'], vendorIds: self::productVendorIds(...));
        CacheGroupObserver::watch(model: Product::class, groups: [CacheGroup::PANEL], onlyColumns: ['request_status', 'is_shipping_cost_updated']);
        CacheGroupObserver::watch(model: ProductRetail::class, groups: [CacheGroup::PRODUCTS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS], ignoring: ['updated_at'], vendorIds: fn (ProductRetail $productRetail): array => self::vendorIdsOfProducts(productIds: [$productRetail->product_id]));
        CacheGroupObserver::watch(model: Review::class, groups: [CacheGroup::PRODUCTS, CacheGroup::REVIEW_REPORTS], ignoring: ['updated_at'], vendorIds: fn (Review $review): array => self::vendorIdsOfProducts(productIds: [$review->product_id, $review->getOriginal('product_id')]));
        CacheGroupObserver::watch(model: Shop::class, groups: [CacheGroup::SHOPS, CacheGroup::CATALOG_REPORTS], ignoring: ['updated_at']);
        CacheGroupObserver::watch(model: Seller::class, groups: [CacheGroup::SHOPS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS], ignoring: ['updated_at', 'remember_token', 'auth_token', 'cm_firebase_token', 'cm_firebase_token_web', 'verified_notice_seen_at']);
        CacheGroupObserver::watch(model: User::class, groups: [CacheGroup::CUSTOMER_REPORTS], ignoring: ['updated_at', 'remember_token', 'password', 'cm_firebase_token', 'cm_firebase_token_web', 'temporary_token', 'login_hit_count', 'is_temp_blocked', 'temp_block_time', 'app_language', 'payment_card_last_four', 'payment_card_brand', 'payment_card_fawry_token']);
        CacheGroupObserver::watch(model: DeliveryMan::class, groups: [CacheGroup::REPORTS], ignoring: ['updated_at', 'password', 'auth_token', 'auth_token_expires_at', 'fcm_token', 'is_online', 'app_language']);
        CacheGroupObserver::watch(model: Wishlist::class, groups: [CacheGroup::WISHLIST_REPORTS]);
        CacheGroupObserver::watch(model: SellerWallet::class, groups: [CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS], onlyColumns: ['total_earning']);
        CacheGroupObserver::watch(model: FlashDeal::class, groups: [CacheGroup::PROMOTIONS]);
        CacheGroupObserver::watch(model: FlashDealProduct::class, groups: [CacheGroup::PROMOTIONS]);
        CacheGroupObserver::watch(model: DealOfTheDay::class, groups: [CacheGroup::PROMOTIONS]);
        CacheGroupObserver::watch(model: StockClearanceSetup::class, groups: [CacheGroup::PROMOTIONS]);
        CacheGroupObserver::watch(model: StockClearanceProduct::class, groups: [CacheGroup::PROMOTIONS]);
        CacheGroupObserver::watch(model: Coupon::class, groups: [CacheGroup::PROMOTIONS]);
        CacheGroupObserver::watch(model: Banner::class, groups: [CacheGroup::CONTENT]);
        CacheGroupObserver::watch(model: BusinessPage::class, groups: [CacheGroup::CONTENT]);
        CacheGroupObserver::watch(model: RobotsMetaContent::class, groups: [CacheGroup::CONTENT]);
        CacheGroupObserver::watch(model: HelpTopic::class, groups: [CacheGroup::CONTENT]);
        CacheGroupObserver::watch(model: Attachment::class, groups: [CacheGroup::CONTENT]);
        CacheGroupObserver::watch(model: ShippingMethod::class, groups: [CacheGroup::SHIPPING]);
        CacheGroupObserver::watch(model: ShippingType::class, groups: [CacheGroup::SHIPPING]);
        CacheGroupObserver::watch(model: DeliveryCountryCode::class, groups: [CacheGroup::SHIPPING]);
        CacheGroupObserver::watch(model: DeliveryZipCode::class, groups: [CacheGroup::SHIPPING]);
        CacheGroupObserver::watch(model: Order::class, groups: [CacheGroup::REPORTS], ignoring: ['updated_at'], vendorIds: self::sellerOwnedVendorIds(...));
        CacheGroupObserver::watch(model: Order::class, groups: [CacheGroup::PANEL], onlyColumns: ['order_status']);
        CacheGroupObserver::watch(model: OrderDetail::class, groups: [CacheGroup::REPORTS], ignoring: ['updated_at'], vendorIds: fn (OrderDetail $orderDetail): array => self::vendorIdsOfOrders(orderIds: [$orderDetail->order_id]));
        CacheGroupObserver::watch(model: RefundRequest::class, groups: [CacheGroup::REPORTS], ignoring: ['updated_at'], vendorIds: fn (RefundRequest $refundRequest): array => self::vendorIdsOfOrders(orderIds: [$refundRequest->order_id]));
        CacheGroupObserver::watch(model: RefundRequest::class, groups: [CacheGroup::PANEL], onlyColumns: ['status']);
        CacheGroupObserver::watch(model: OrderTransaction::class, groups: [CacheGroup::REPORTS], ignoring: ['updated_at'], vendorIds: self::sellerOwnedVendorIds(...));

        Order::observe(ShopOrderCountCacheObserver::class);
        Order::observe(OrderDailySummaryObserver::class);
        Product::observe(ProductFacetCountObserver::class);
        Product::observe(ProductPortfolioCountObserver::class);
        OrderDetail::observe(OrderDetailDailySummaryObserver::class);
        RefundRequest::observe(RefundRequestDailySummaryObserver::class);
        OrderTransaction::observe(OrderTransactionDailySummaryObserver::class);
        Seller::observe(VendorWebhookObserver::class);
        RefundRequest::observe(RefundCommissionShareObserver::class);
        RefundRequest::observe(RefundWebhookObserver::class);
    }

    private static function sellerOwnedVendorIds(Model $model): array
    {
        return [
            $model->seller_is === OrderService::SELLER_IS_SELLER ? $model->seller_id : null,
            $model->getOriginal('seller_is') === OrderService::SELLER_IS_SELLER ? $model->getOriginal('seller_id') : null,
        ];
    }

    private static function productVendorIds(Product $product): array
    {
        return [
            $product->added_by === ProductRetailService::ADDED_BY_SELLER ? $product->user_id : null,
            $product->getOriginal('added_by') === ProductRetailService::ADDED_BY_SELLER ? $product->getOriginal('user_id') : null,
        ];
    }

    private static function vendorIdsOfOrders(array $orderIds): array
    {
        return app(OrderService::class)->getVendorIdsOfOrders(orderIds: array_values(array_unique(array_filter($orderIds))));
    }

    private static function vendorIdsOfProducts(array $productIds): array
    {
        return app(ProductRetailService::class)->getVendorIdsOfProducts(productIds: array_values(array_unique(array_filter($productIds))));
    }
}
