<?php

namespace Tests\Feature\Cache;

use App\Enums\BusinessModule;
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
use App\Models\Product;
use App\Models\ProductRetail;
use App\Models\ProductTag;
use App\Models\PublishingHouse;
use App\Models\RefundRequest;
use App\Models\Review;
use App\Models\RobotsMetaContent;
use App\Models\Seller;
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
use App\Services\Cache\AppCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\AI\app\Models\AISetting;
use Modules\Auction\app\Models\AuctionBid;
use Modules\Auction\app\Models\AuctionCommissionPayment;
use Modules\Auction\app\Models\AuctionParticipant;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionTag;
use Modules\Auction\app\Models\AuctionTransaction;
use Modules\Auction\app\Models\AuctionWithdraw;
use Modules\Blog\app\Models\BlogCategory;
use Modules\Builder\app\Models\TenantDomainConfig;
use Modules\TaxModule\app\Models\SystemTaxSetup;
use Modules\TaxModule\app\Models\Tax;
use Modules\TaxModule\app\Models\Taxable;
use Modules\TaxModule\app\Models\TaxAdditionalSetup;
use Modules\Wholesale\app\Models\Campaign;
use Modules\Wholesale\app\Models\CampaignShop;
use Modules\Wholesale\app\Models\CampaignShopProduct;
use Modules\Wholesale\app\Models\ProductWholesale;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Cache\Concerns\CountsGroupRotations;
use Tests\TestCase;

class GroupObserverWiringTest extends TestCase
{
    use CountsGroupRotations;
    use DatabaseTransactions;

    private const MODEL_EVENTS = ['created', 'updated', 'deleted'];

    private const PROBE_COLUMN = 'cache_wiring_probe';

    public function test_catalog_models_bump_only_their_own_catalog_group_exactly_once_on_create_and_once_on_update(): void
    {
        $this->primeGroupVersions(CacheGroup::CATALOG_GROUPS);

        $product = $this->createProduct();

        $cases = [
            'Attribute' => [fn () => Attribute::create(['name' => $this->uniqueLabel('attribute'), 'business_module' => BusinessModule::RETAIL]), ['name' => $this->uniqueLabel('attribute-updated')]],
            'Author' => [fn () => Author::create(['name' => $this->uniqueLabel('author')]), ['name' => $this->uniqueLabel('author-updated')]],
            'PublishingHouse' => [fn () => PublishingHouse::create(['name' => $this->uniqueLabel('publishing-house')]), ['name' => $this->uniqueLabel('publishing-house-updated')]],
            'Tag' => [fn () => Tag::create(['tag' => $this->uniqueLabel('tag')]), ['tag' => $this->uniqueLabel('tag-updated')]],
            'Color' => [fn () => Color::create(['name' => $this->uniqueLabel('color'), 'code' => '#123456']), ['code' => '#654321']],
            'DigitalProductAuthor' => [fn () => DigitalProductAuthor::create(['author_id' => 1, 'product_id' => $product->id]), ['author_id' => 2]],
            'DigitalProductPublishingHouse' => [fn () => DigitalProductPublishingHouse::create(['publishing_house_id' => 1, 'product_id' => $product->id]), ['publishing_house_id' => 2]],
        ];

        $groupOf = [
            'Attribute' => CacheGroup::ATTRIBUTES,
            'Author' => CacheGroup::TAXONOMY,
            'PublishingHouse' => CacheGroup::TAXONOMY,
            'Tag' => CacheGroup::TAXONOMY,
            'Color' => CacheGroup::ATTRIBUTES,
            'DigitalProductAuthor' => CacheGroup::TAXONOMY,
            'DigitalProductPublishingHouse' => CacheGroup::TAXONOMY,
        ];

        foreach ($cases as $label => [$create, $update]) {
            $this->assertCreateAndUpdateBumpGroupsExactlyOnce([$groupOf[$label]], $create, $update, $label);
        }
    }

    public function test_content_only_models_bump_the_content_group_exactly_once_on_create_and_once_on_update(): void
    {
        $this->primeGroupVersions([CacheGroup::CONTENT]);

        $cases = [
            'RobotsMetaContent' => [fn () => RobotsMetaContent::create(['page_title' => $this->uniqueLabel('robots-page'), 'page_name' => $this->uniqueLabel('robots-name'), 'page_url' => '/'.$this->uniqueLabel('robots-url')]), ['page_title' => $this->uniqueLabel('robots-page-updated')]],
            'BusinessPage' => [fn () => BusinessPage::create(['title' => $this->uniqueLabel('business-page'), 'slug' => $this->uniqueLabel('business-page-slug'), 'description' => 'cache wiring test', 'status' => 1]), ['title' => $this->uniqueLabel('business-page-updated')]],
        ];

        foreach ($cases as $label => [$create, $update]) {
            $this->assertCreateAndUpdateBumpGroupsExactlyOnce([CacheGroup::CONTENT], $create, $update, $label);
        }
    }

    public function test_settings_only_models_bump_the_settings_group_exactly_once_on_create_and_once_on_update(): void
    {
        $this->primeGroupVersions([CacheGroup::SETTINGS]);

        $cases = [
            'SocialMedia' => [fn () => SocialMedia::create(['name' => $this->uniqueLabel('social'), 'link' => 'https://example.test', 'active_status' => 1, 'status' => 1]), ['status' => 0]],
            'AnalyticScript' => [fn () => AnalyticScript::create(['name' => $this->uniqueLabel('analytics'), 'type' => 'google', 'script_id' => 'GA-TEST', 'script' => '<script></script>', 'is_active' => 1]), ['is_active' => 0]],
            'Currency' => [fn () => Currency::create(['name' => $this->uniqueLabel('currency'), 'symbol' => '$', 'code' => $this->uniqueCode(), 'exchange_rate' => 1, 'status' => 1]), ['exchange_rate' => 2]],
        ];

        foreach ($cases as $label => [$create, $update]) {
            $this->assertCreateAndUpdateBumpGroupsExactlyOnce([CacheGroup::SETTINGS], $create, $update, $label);
        }
    }

    public function test_product_shop_and_promotion_models_rotate_their_own_group_and_leave_catalog_and_content_alone(): void
    {
        $product = $this->createProduct();

        $cases = [
            'Review' => [[CacheGroup::PRODUCTS, CacheGroup::REVIEW_REPORTS], fn () => Review::create(['product_id' => $product->id, 'customer_id' => 1, 'rating' => 5, 'status' => 1]), ['rating' => 4]],
            'Seller' => [[CacheGroup::SHOPS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS], fn () => Seller::create($this->sellerAttributes()), ['status' => 'approved']],
            'Coupon' => [[CacheGroup::PROMOTIONS], fn () => Coupon::create(['added_by' => 'admin', 'business_module' => BusinessModule::RETAIL, 'coupon_type' => 'default', 'coupon_bearer' => 'all', 'title' => $this->uniqueLabel('coupon'), 'code' => $this->uniqueCode(), 'status' => 1]), ['title' => $this->uniqueLabel('coupon-updated')]],
            'StockClearanceSetup' => [[CacheGroup::PROMOTIONS], fn () => StockClearanceSetup::create(['setup_by' => 'admin', 'user_id' => 1, 'shop_id' => 1, 'is_active' => 1, 'discount_type' => 'flat', 'discount_amount' => 10]), ['discount_amount' => 20]],
            'StockClearanceProduct' => [[CacheGroup::PROMOTIONS], fn () => StockClearanceProduct::create(['added_by' => 'admin', 'user_id' => 1, 'is_active' => 1, 'discount_type' => 'flat', 'discount_amount' => 10, 'product_id' => $product->id, 'setup_id' => 1, 'shop_id' => 1]), ['discount_amount' => 25]],
            'Product' => [[CacheGroup::PRODUCTS], fn () => $this->createProduct(), ['name' => $this->uniqueLabel('product-updated')]],
            'Shop' => [[CacheGroup::SHOPS, CacheGroup::CATALOG_REPORTS], fn () => Shop::create($this->shopAttributes()), ['name' => $this->uniqueLabel('shop-updated')]],
        ];

        foreach ($cases as $label => [$groups, $create, $update]) {
            $this->assertCreateAndUpdateBumpGroupsAtLeastOnce($groups, $create, $update, $label);
        }
    }

    public static function watchedModels(): array
    {
        return [
            'BusinessSetting' => [BusinessSetting::class, [CacheGroup::SETTINGS]],
            'Setting' => [Setting::class, [CacheGroup::SETTINGS]],
            'LoginSetup' => [LoginSetup::class, [CacheGroup::SETTINGS]],
            'SocialMedia' => [SocialMedia::class, [CacheGroup::SETTINGS]],
            'AnalyticScript' => [AnalyticScript::class, [CacheGroup::SETTINGS]],
            'Currency' => [Currency::class, [CacheGroup::SETTINGS]],
            'AISetting' => [AISetting::class, [CacheGroup::SETTINGS]],
            'Tax' => [Tax::class, [CacheGroup::SETTINGS]],
            'SystemTaxSetup' => [SystemTaxSetup::class, [CacheGroup::SETTINGS]],
            'TaxAdditionalSetup' => [TaxAdditionalSetup::class, [CacheGroup::SETTINGS]],
            'Taxable' => [Taxable::class, [CacheGroup::SETTINGS]],
            'Category' => [Category::class, [CacheGroup::CATEGORIES]],
            'Brand' => [Brand::class, [CacheGroup::BRANDS]],
            'Attribute' => [Attribute::class, [CacheGroup::ATTRIBUTES]],
            'Color' => [Color::class, [CacheGroup::ATTRIBUTES]],
            'Tag' => [Tag::class, [CacheGroup::TAXONOMY]],
            'ProductTag' => [ProductTag::class, [CacheGroup::TAXONOMY]],
            'Author' => [Author::class, [CacheGroup::TAXONOMY]],
            'PublishingHouse' => [PublishingHouse::class, [CacheGroup::TAXONOMY]],
            'DigitalProductAuthor' => [DigitalProductAuthor::class, [CacheGroup::TAXONOMY]],
            'DigitalProductPublishingHouse' => [DigitalProductPublishingHouse::class, [CacheGroup::TAXONOMY]],
            'Product' => [Product::class, [CacheGroup::PRODUCTS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS]],
            'ProductRetail' => [ProductRetail::class, [CacheGroup::PRODUCTS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS]],
            'ProductWholesale' => [ProductWholesale::class, [CacheGroup::PRODUCTS]],
            'Review' => [Review::class, [CacheGroup::PRODUCTS, CacheGroup::REVIEW_REPORTS]],
            'Shop' => [Shop::class, [CacheGroup::SHOPS, CacheGroup::CATALOG_REPORTS]],
            'Seller' => [Seller::class, [CacheGroup::SHOPS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS]],
            'TenantDomainConfig' => [TenantDomainConfig::class, [CacheGroup::SHOPS]],
            'FlashDeal' => [FlashDeal::class, [CacheGroup::PROMOTIONS]],
            'FlashDealProduct' => [FlashDealProduct::class, [CacheGroup::PROMOTIONS]],
            'DealOfTheDay' => [DealOfTheDay::class, [CacheGroup::PROMOTIONS]],
            'StockClearanceSetup' => [StockClearanceSetup::class, [CacheGroup::PROMOTIONS]],
            'StockClearanceProduct' => [StockClearanceProduct::class, [CacheGroup::PROMOTIONS]],
            'Coupon' => [Coupon::class, [CacheGroup::PROMOTIONS]],
            'Banner' => [Banner::class, [CacheGroup::CONTENT]],
            'BusinessPage' => [BusinessPage::class, [CacheGroup::CONTENT]],
            'RobotsMetaContent' => [RobotsMetaContent::class, [CacheGroup::CONTENT]],
            'HelpTopic' => [HelpTopic::class, [CacheGroup::CONTENT]],
            'Attachment' => [Attachment::class, [CacheGroup::CONTENT]],
            'BlogCategory' => [BlogCategory::class, [CacheGroup::CONTENT]],
            'ShippingMethod' => [ShippingMethod::class, [CacheGroup::SHIPPING]],
            'ShippingType' => [ShippingType::class, [CacheGroup::SHIPPING]],
            'DeliveryCountryCode' => [DeliveryCountryCode::class, [CacheGroup::SHIPPING]],
            'DeliveryZipCode' => [DeliveryZipCode::class, [CacheGroup::SHIPPING]],
            'Order' => [Order::class, [CacheGroup::REPORTS]],
            'User' => [User::class, [CacheGroup::CUSTOMER_REPORTS]],
            'DeliveryMan' => [DeliveryMan::class, [CacheGroup::REPORTS]],
            'Wishlist' => [Wishlist::class, [CacheGroup::WISHLIST_REPORTS]],
            'OrderDetail' => [OrderDetail::class, [CacheGroup::REPORTS]],
            'RefundRequest' => [RefundRequest::class, [CacheGroup::REPORTS]],
            'Campaign' => [Campaign::class, [CacheGroup::WHOLESALE]],
            'CampaignShop' => [CampaignShop::class, [CacheGroup::WHOLESALE]],
            'CampaignShopProduct' => [CampaignShopProduct::class, [CacheGroup::WHOLESALE]],
            'AuctionProduct' => [AuctionProduct::class, [CacheGroup::AUCTION, CacheGroup::AUCTION_REPORTS]],
            'AuctionTag' => [AuctionTag::class, [CacheGroup::AUCTION]],
            'AuctionBid' => [AuctionBid::class, [CacheGroup::AUCTION_REPORTS]],
            'AuctionParticipant' => [AuctionParticipant::class, [CacheGroup::AUCTION_REPORTS]],
            'AuctionTransaction' => [AuctionTransaction::class, [CacheGroup::AUCTION_REPORTS]],
            'AuctionWithdraw' => [AuctionWithdraw::class, [CacheGroup::AUCTION_REPORTS]],
            'AuctionCommissionPayment' => [AuctionCommissionPayment::class, [CacheGroup::AUCTION_REPORTS]],
        ];
    }

    #[DataProvider('watchedModels')]
    public function test_creating_updating_and_deleting_a_watched_model_rotates_its_groups(string $model, array $groups): void
    {
        foreach (self::MODEL_EVENTS as $event) {
            $before = $this->groupRotationCounts();

            $this->fireModelEvent(model: $model, event: $event, changedColumns: [self::PROBE_COLUMN]);

            $after = $this->groupRotationCounts();

            foreach ($groups as $group) {
                $this->assertGreaterThan($before[$group], $after[$group], class_basename($model)." {$event} did not rotate [{$group}].");
            }
        }
    }

    public static function modelsWithIgnoredColumns(): array
    {
        return [
            'Product' => [Product::class, CacheGroup::PRODUCTS, ['updated_at']],
            'ProductRetail' => [ProductRetail::class, CacheGroup::PRODUCTS, ['updated_at']],
            'ProductWholesale' => [ProductWholesale::class, CacheGroup::PRODUCTS, ['updated_at']],
            'Review' => [Review::class, CacheGroup::PRODUCTS, ['updated_at']],
            'Product reports' => [Product::class, CacheGroup::REPORTS, ['updated_at']],
            'Order' => [Order::class, CacheGroup::REPORTS, ['updated_at']],
            'Seller reports' => [Seller::class, CacheGroup::REPORTS, ['updated_at', 'remember_token', 'auth_token', 'cm_firebase_token', 'cm_firebase_token_web', 'verified_notice_seen_at']],
            'User' => [User::class, CacheGroup::CUSTOMER_REPORTS, ['updated_at', 'remember_token', 'password', 'cm_firebase_token', 'cm_firebase_token_web', 'temporary_token', 'login_hit_count', 'is_temp_blocked', 'temp_block_time', 'app_language']],
            'DeliveryMan' => [DeliveryMan::class, CacheGroup::REPORTS, ['updated_at', 'password', 'auth_token', 'auth_token_expires_at', 'fcm_token', 'is_online', 'app_language']],
            'OrderDetail' => [OrderDetail::class, CacheGroup::REPORTS, ['updated_at']],
            'RefundRequest' => [RefundRequest::class, CacheGroup::REPORTS, ['updated_at']],
            'Shop' => [Shop::class, CacheGroup::SHOPS, ['updated_at']],
            'Seller' => [Seller::class, CacheGroup::SHOPS, ['updated_at', 'remember_token', 'auth_token', 'cm_firebase_token', 'cm_firebase_token_web', 'verified_notice_seen_at']],
            'TenantDomainConfig' => [TenantDomainConfig::class, CacheGroup::SHOPS, ['updated_at']],
            'AuctionProduct' => [AuctionProduct::class, CacheGroup::AUCTION, ['current_highest_bid_amount', 'total_bids', 'total_participants', 'total_views', 'updated_at']],
            'AuctionProduct reports' => [AuctionProduct::class, CacheGroup::AUCTION_REPORTS, ['current_highest_bid_amount', 'total_bids', 'total_participants', 'total_views', 'updated_at']],
            'AuctionTag' => [AuctionTag::class, CacheGroup::AUCTION, ['updated_at']],
            'AuctionParticipant' => [AuctionParticipant::class, CacheGroup::AUCTION_REPORTS, ['updated_at']],
            'AuctionTransaction' => [AuctionTransaction::class, CacheGroup::AUCTION_REPORTS, ['updated_at']],
            'AuctionWithdraw' => [AuctionWithdraw::class, CacheGroup::AUCTION_REPORTS, ['updated_at']],
            'AuctionCommissionPayment' => [AuctionCommissionPayment::class, CacheGroup::AUCTION_REPORTS, ['updated_at']],
        ];
    }

    #[DataProvider('modelsWithIgnoredColumns')]
    public function test_an_update_touching_only_ignored_columns_leaves_the_group_alone(string $model, string $group, array $ignoredColumns): void
    {
        $before = $this->groupRotationCounts();

        $this->fireModelEvent(model: $model, event: 'updated', changedColumns: $ignoredColumns);

        $this->assertSame($before[$group], $this->groupRotationCounts()[$group], class_basename($model).' rotated ['.$group.'] for an ignored-column update.');

        $this->fireModelEvent(model: $model, event: 'updated', changedColumns: [...$ignoredColumns, self::PROBE_COLUMN]);

        $this->assertGreaterThan($before[$group], $this->groupRotationCounts()[$group], class_basename($model).' did not rotate ['.$group.'] once a cached column changed.');
    }

    public static function modelsPreviouslyObservedByLegacyObservers(): array
    {
        return [
            'BusinessSetting' => [BusinessSetting::class, [CacheGroup::SETTINGS]],
            'Setting' => [Setting::class, [CacheGroup::SETTINGS]],
            'LoginSetup' => [LoginSetup::class, [CacheGroup::SETTINGS]],
            'SocialMedia' => [SocialMedia::class, [CacheGroup::SETTINGS]],
            'AnalyticScript' => [AnalyticScript::class, [CacheGroup::SETTINGS]],
            'Currency' => [Currency::class, [CacheGroup::SETTINGS]],
            'Category' => [Category::class, [CacheGroup::CATEGORIES]],
            'Brand' => [Brand::class, [CacheGroup::BRANDS]],
            'Attribute' => [Attribute::class, [CacheGroup::ATTRIBUTES]],
            'Author' => [Author::class, [CacheGroup::TAXONOMY]],
            'PublishingHouse' => [PublishingHouse::class, [CacheGroup::TAXONOMY]],
            'Tag' => [Tag::class, [CacheGroup::TAXONOMY]],
            'Color' => [Color::class, [CacheGroup::ATTRIBUTES]],
            'DigitalProductAuthor' => [DigitalProductAuthor::class, [CacheGroup::TAXONOMY]],
            'DigitalProductPublishingHouse' => [DigitalProductPublishingHouse::class, [CacheGroup::TAXONOMY]],
            'ProductTag' => [ProductTag::class, [CacheGroup::TAXONOMY]],
            'Review' => [Review::class, [CacheGroup::PRODUCTS, CacheGroup::REVIEW_REPORTS]],
            'Product' => [Product::class, [CacheGroup::PRODUCTS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS]],
            'ProductRetail' => [ProductRetail::class, [CacheGroup::PRODUCTS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS]],
            'ProductWholesale' => [ProductWholesale::class, [CacheGroup::PRODUCTS]],
            'Shop' => [Shop::class, [CacheGroup::SHOPS, CacheGroup::CATALOG_REPORTS]],
            'Seller' => [Seller::class, [CacheGroup::SHOPS, CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS]],
            'Banner' => [Banner::class, [CacheGroup::CONTENT]],
            'FlashDeal' => [FlashDeal::class, [CacheGroup::PROMOTIONS]],
            'FlashDealProduct' => [FlashDealProduct::class, [CacheGroup::PROMOTIONS]],
            'DealOfTheDay' => [DealOfTheDay::class, [CacheGroup::PROMOTIONS]],
            'StockClearanceSetup' => [StockClearanceSetup::class, [CacheGroup::PROMOTIONS]],
            'StockClearanceProduct' => [StockClearanceProduct::class, [CacheGroup::PROMOTIONS]],
            'Coupon' => [Coupon::class, [CacheGroup::PROMOTIONS]],
            'RobotsMetaContent' => [RobotsMetaContent::class, [CacheGroup::CONTENT]],
            'BusinessPage' => [BusinessPage::class, [CacheGroup::CONTENT]],
            'BlogCategory' => [BlogCategory::class, [CacheGroup::CONTENT]],
            'Campaign' => [Campaign::class, [CacheGroup::WHOLESALE]],
            'CampaignShop' => [CampaignShop::class, [CacheGroup::WHOLESALE]],
            'CampaignShopProduct' => [CampaignShopProduct::class, [CacheGroup::WHOLESALE]],
            'TenantDomainConfig' => [TenantDomainConfig::class, [CacheGroup::SHOPS]],
            'ShippingMethod' => [ShippingMethod::class, [CacheGroup::SHIPPING]],
            'ShippingType' => [ShippingType::class, [CacheGroup::SHIPPING]],
            'DeliveryCountryCode' => [DeliveryCountryCode::class, [CacheGroup::SHIPPING]],
            'DeliveryZipCode' => [DeliveryZipCode::class, [CacheGroup::SHIPPING]],
        ];
    }

    public static function reportWriters(): array
    {
        return [
            'Order' => [Order::class, [CacheGroup::REPORTS]],
            'OrderDetail' => [OrderDetail::class, [CacheGroup::REPORTS]],
            'RefundRequest' => [RefundRequest::class, [CacheGroup::REPORTS]],
            'DeliveryMan' => [DeliveryMan::class, [CacheGroup::REPORTS]],
            'User' => [User::class, [CacheGroup::CUSTOMER_REPORTS]],
            'Wishlist' => [Wishlist::class, [CacheGroup::WISHLIST_REPORTS]],
        ];
    }

    #[DataProvider('reportWriters')]
    public function test_a_report_source_write_rotates_only_the_report_groups_that_read_it(string $model, array $groups): void
    {
        $reportGroups = [CacheGroup::REPORTS, CacheGroup::CATALOG_REPORTS, CacheGroup::REVIEW_REPORTS, CacheGroup::CUSTOMER_REPORTS, CacheGroup::WISHLIST_REPORTS];

        foreach (self::MODEL_EVENTS as $event) {
            $before = $this->groupRotationCounts();

            $this->fireModelEvent(model: $model, event: $event, changedColumns: [self::PROBE_COLUMN]);

            $after = $this->groupRotationCounts();

            foreach ($groups as $group) {
                $this->assertGreaterThan($before[$group], $after[$group], class_basename($model)." {$event} did not rotate [{$group}].");
            }

            foreach (array_diff($reportGroups, $groups) as $untouchedGroup) {
                $this->assertSame($before[$untouchedGroup], $after[$untouchedGroup], class_basename($model)." {$event} must not rotate [{$untouchedGroup}].");
            }
        }
    }

    #[DataProvider('modelsPreviouslyObservedByLegacyObservers')]
    public function test_a_model_the_legacy_observers_watched_rotates_only_its_new_group(string $model, array $groups): void
    {
        $this->assertEveryEventRotatesOnly(model: $model, groups: $groups);
    }

    private function assertEveryEventRotatesOnly(string $model, array $groups): void
    {
        foreach (self::MODEL_EVENTS as $event) {
            $before = $this->groupRotationCounts();

            $this->fireModelEvent(model: $model, event: $event, changedColumns: [self::PROBE_COLUMN]);

            $after = $this->groupRotationCounts();

            foreach ($groups as $group) {
                $this->assertSame(1, $after[$group] - $before[$group], class_basename($model)." {$event} must rotate [{$group}] once.");
            }

            foreach (array_diff(CacheGroup::ALL, $groups) as $untouchedGroup) {
                $this->assertSame($before[$untouchedGroup], $after[$untouchedGroup], class_basename($model)." {$event} must not rotate [{$untouchedGroup}].");
            }
        }
    }

    private function createProduct(): Product
    {
        return Product::create([
            'business_module' => BusinessModule::RETAIL,
            'added_by' => 'admin',
            'user_id' => 1,
            'shop_id' => 1,
            'name' => $this->uniqueLabel('product'),
            'slug' => $this->uniqueLabel('product-slug'),
            'category_id' => 1,
            'unit' => 'pc',
            'product_type' => 'physical',
            'unit_price' => 10,
            'current_stock' => 10,
            'minimum_order_qty' => 1,
            'status' => 1,
        ]);
    }

    /** @return array<string, mixed> */
    private function shopAttributes(): array
    {
        return [
            'seller_id' => 1,
            'name' => $this->uniqueLabel('shop'),
            'slug' => $this->uniqueLabel('shop-slug'),
            'address' => 'Cache wiring test address',
            'contact' => '0123456789',
            'banner' => 'default.png',
        ];
    }

    /** @return array<string, mixed> */
    private function sellerAttributes(): array
    {
        return [
            'f_name' => 'Cache',
            'l_name' => 'Wiring',
            'phone' => $this->uniqueCode(),
            'email' => $this->uniqueLabel('seller').'@example.test',
            'password' => bcrypt('cache-wiring-secret'),
            'status' => 'pending',
        ];
    }

    /** @param  array<int, string>  $groups */
    private function assertCreateAndUpdateBumpGroupsExactlyOnce(array $groups, callable $create, array $update, string $label): void
    {
        $before = $this->groupVersions($groups);
        $model = $create();
        $after = $this->groupVersions($groups);

        foreach ($groups as $group) {
            $this->assertSame($before[$group] + 1, $after[$group], "{$label} create did not bump the [{$group}] group exactly once.");
        }

        $before = $this->groupVersions($groups);
        $model->fill($update)->save();
        $after = $this->groupVersions($groups);

        foreach ($groups as $group) {
            $this->assertSame($before[$group] + 1, $after[$group], "{$label} update did not bump the [{$group}] group exactly once.");
        }
    }

    /** @param  array<int, string>  $groups */
    private function assertCreateAndUpdateBumpGroupsAtLeastOnce(array $groups, callable $create, array $update, string $label): void
    {
        $before = $this->groupRotationCounts();
        $model = $create();
        $after = $this->groupRotationCounts();

        foreach ($groups as $group) {
            $this->assertGreaterThan($before[$group], $after[$group], "{$label} create did not bump the [{$group}] group.");
        }

        foreach ([...CacheGroup::CATALOG_GROUPS, CacheGroup::CONTENT] as $untouchedGroup) {
            $this->assertSame($before[$untouchedGroup], $after[$untouchedGroup], "{$label} create must not bump the [{$untouchedGroup}] group.");
        }

        $before = $this->groupRotationCounts();
        $model->fill($update)->save();
        $after = $this->groupRotationCounts();

        foreach ($groups as $group) {
            $this->assertGreaterThan($before[$group], $after[$group], "{$label} update did not bump the [{$group}] group.");
        }

        foreach ([...CacheGroup::CATALOG_GROUPS, CacheGroup::CONTENT] as $untouchedGroup) {
            $this->assertSame($before[$untouchedGroup], $after[$untouchedGroup], "{$label} update must not bump the [{$untouchedGroup}] group.");
        }
    }

    private function fireModelEvent(string $model, string $event, array $changedColumns): void
    {
        $instance = new $model;
        $instance->setRawAttributes([$instance->getKeyName() => PHP_INT_MAX], true);

        foreach ($changedColumns as $column) {
            $instance->setRawAttributes([...$instance->getAttributes(), $column => str_ends_with($column, '_at') ? now()->toDateTimeString() : 'cache-wiring-'.uniqid()]);
        }

        $instance->syncChanges();

        $instance::getEventDispatcher()->dispatch("eloquent.{$event}: {$model}", $instance);
    }

    /** @param  array<int, string>  $groups */
    private function primeGroupVersions(array $groups): void
    {
        foreach ($groups as $group) {
            AppCache::forgetGroup($group);
        }
    }

    /**
     * @param  array<int, string>  $groups
     * @return array<string, int>
     */
    private function groupVersions(array $groups): array
    {
        return array_intersect_key($this->groupRotationCounts(), array_flip($groups));
    }

    private function uniqueLabel(string $prefix): string
    {
        return $prefix.'-'.str_replace('.', '', uniqid('', true));
    }

    private function uniqueCode(): string
    {
        return strtoupper(substr(md5(uniqid('', true)), 0, 8));
    }
}
