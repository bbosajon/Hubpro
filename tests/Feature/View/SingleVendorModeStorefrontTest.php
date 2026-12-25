<?php

namespace Tests\Feature\View;

use App\Enums\BusinessModule;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Shop;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Services\New\CouponService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Models\AuctionProduct;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class SingleVendorModeStorefrontTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const MODE_SINGLE = 'single';

    private const MODE_MULTI = 'multi';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include base_path('resources/themes/default/file_names.php'));
        }

        $this->applyHttpViewSettings();
        $this->pinBusinessSetting(type: 'wholesale_feature_status', value: 1);
        $this->pinBusinessSetting(type: 'auction_feature_status', value: 1);
    }

    public function test_the_wholesale_manufacturer_directory_is_closed_in_single_vendor_mode(): void
    {
        $this->skipUnlessPublished(moduleName: 'Wholesale');
        $this->useBusinessMode(mode: self::MODE_SINGLE);

        foreach (['wholesale.manufacturers.index', 'wholesale.manufacturers.list'] as $routeName) {
            $this->get(route($routeName))->assertRedirect(route('wholesale.products.index'));
        }

        $this->getJson(route('wholesale.manufacturers.suggestions', ['name' => 'a']))->assertNotFound();
    }

    public function test_the_wholesale_manufacturer_directory_stays_open_in_multi_vendor_mode(): void
    {
        $this->skipUnlessPublished(moduleName: 'Wholesale');
        $this->useBusinessMode(mode: self::MODE_MULTI);

        $this->withSession(['local' => 'en'])->get(route('wholesale.manufacturers.list'))->assertOk();
    }

    public function test_a_vendor_wholesale_shop_is_refused_and_the_in_house_shop_stays_open_in_single_vendor_mode(): void
    {
        $this->skipUnlessPublished(moduleName: 'Wholesale');
        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $this->get(route('wholesale.shop', ['slug' => $this->vendorShop()->slug]))
            ->assertRedirect(route('wholesale.products.index'));

        $this->withSession(['local' => 'en'])->get(route('wholesale.shop', ['slug' => $this->inHouseShop()->slug]))->assertOk();
    }

    public function test_the_wholesale_home_links_no_manufacturer_in_single_vendor_mode(): void
    {
        $this->skipUnlessPublished(moduleName: 'Wholesale');
        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $html = (string) $this->withSession(['local' => 'en'])->get(route('wholesale.products.index'))->assertOk()->getContent();

        $this->assertStringNotContainsString(route('wholesale.manufacturers.list'), $html);
        $this->assertStringNotContainsString(route('wholesale.shop', ['slug' => $this->vendorShop()->slug]), $html);
    }

    public function test_a_coupon_for_one_vendor_shop_is_hidden_from_shoppers_only_in_single_vendor_mode(): void
    {
        $coupon = $this->createVendorScopedAdminCoupon();
        $filters = [CouponService::FILTER_STOREFRONT_VISIBLE => true, CouponService::FILTER_RUNNING => true];

        $this->useBusinessMode(mode: self::MODE_SINGLE);
        $this->assertNotContains($coupon->id, app(CouponService::class)->getList(dataLimit: 'all', filters: $filters)->pluck('id')->all());

        $this->useBusinessMode(mode: self::MODE_MULTI);
        $this->assertContains($coupon->id, app(CouponService::class)->getList(dataLimit: 'all', filters: $filters)->pluck('id')->all());
    }

    public function test_vendor_auctions_leave_the_storefront_in_single_vendor_mode(): void
    {
        $this->skipUnlessPublished(moduleName: 'Auction');
        $this->useBusinessMode(mode: self::MODE_MULTI);
        $this->requireFixture(AuctionProduct::query()->active()->where('owner_type', OwnerType::SELLER)->value('id'), 'visible vendor auction');

        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $this->assertFalse(AuctionProduct::query()->active()->where('owner_type', OwnerType::SELLER)->exists());
        $this->get(route('auction.shop', ['slug' => $this->vendorShop()->slug]))->assertRedirect(route('auction.index'));
        $this->get(route('auction.products.author', ['author_type' => OwnerType::SELLER, 'author_id' => $this->vendorShop()->seller_id]))
            ->assertRedirect(route('auction.index'));
    }

    public function test_customer_auctions_leave_the_storefront_in_single_vendor_mode(): void
    {
        $this->skipUnlessPublished(moduleName: 'Auction');
        $this->useBusinessMode(mode: self::MODE_MULTI);
        $customerId = $this->requireFixture(AuctionProduct::query()->active()->where('owner_type', OwnerType::CUSTOMER)->value('owner_id'), 'visible customer auction');

        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $this->assertSame([OwnerType::ADMIN], AuctionProduct::query()->active()->distinct()->pluck('owner_type')->all());
        $this->get(route('auction.products.author', ['author_type' => OwnerType::CUSTOMER, 'author_id' => $customerId]))
            ->assertRedirect(route('auction.index'));
    }

    public function test_customers_cannot_create_auctions_in_single_vendor_mode(): void
    {
        $this->skipUnlessPublished(moduleName: 'Auction');
        $this->pinBusinessSetting(type: 'active_auction_for_customer', value: 1);
        $settings = app(BusinessSettingService::class);

        $this->useBusinessMode(mode: self::MODE_MULTI);
        $this->assertTrue($settings->isCustomerAuctionListingOpen());

        $this->useBusinessMode(mode: self::MODE_SINGLE);
        $this->assertFalse($settings->isCustomerAuctionListingOpen());

        $customer = $this->requireFixture(User::query()->where('is_active', 1)->orderBy('id')->first(), 'active customer');
        $this->actingAs($customer, 'customer')
            ->postJson(route('auction.acution-create-product.add'))
            ->assertForbidden();
    }

    public function test_a_vendor_order_has_no_vendor_info_tab_in_single_vendor_mode(): void
    {
        $order = $this->requireFixture(
            Order::query()->where('seller_is', 'seller')->where('business_module', BusinessModule::RETAIL)->whereHas('customer')->orderBy('id')->first(),
            'retail vendor order',
        );
        $customer = User::query()->find($order->customer_id);
        $vendorInfoUrl = route('account-order-details-vendor-info', ['id' => $order->id]);

        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $this->actingAs($customer, 'customer')->get($vendorInfoUrl)
            ->assertRedirect(route('account-order-details', ['id' => $order->id]));
        $this->actingAs($customer, 'customer')->get(route('account-order-details', ['id' => $order->id]))
            ->assertOk()
            ->assertDontSee($vendorInfoUrl, escape: false);
    }

    public function test_a_wholesale_vendor_order_has_no_vendor_info_tab_in_single_vendor_mode(): void
    {
        $this->skipUnlessPublished(moduleName: 'Wholesale');
        $order = $this->requireFixture(
            Order::query()->where('seller_is', 'seller')->where('business_module', BusinessModule::WHOLESALE)->whereHas('customer')->orderBy('id')->first(),
            'wholesale vendor order',
        );
        $customer = User::query()->find($order->customer_id);

        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $this->actingAs($customer, 'customer')->get(route('wholesale.orders.details.vendor-info', ['id' => $order->id]))
            ->assertRedirect(route('wholesale.orders.details', ['id' => $order->id]));
    }

    public function test_a_vendor_shop_cannot_be_followed_or_checked_in_single_vendor_mode(): void
    {
        $customer = $this->requireFixture(User::query()->where('is_active', 1)->orderBy('id')->first(), 'active customer');
        $shop = $this->vendorShop();

        $followerCount = DB::table('shop_followers')->where('shop_id', $shop->id)->count();

        $this->useBusinessMode(mode: self::MODE_SINGLE);

        $this->actingAs($customer, 'customer')
            ->postJson(route('vendor-shop.follow'), ['shop_id' => $shop->id])
            ->assertOk()
            ->assertJson(['value' => 0]);
        $this->assertSame($followerCount, DB::table('shop_followers')->where('shop_id', $shop->id)->count());
        $this->postJson(route('vendor-shop.vacation-status'), ['id' => 1, 'added_by' => 'seller', 'user_id' => $shop->seller_id])
            ->assertOk()
            ->assertJson(['status' => 0]);
    }

    private function useBusinessMode(string $mode): void
    {
        $this->pinBusinessSetting(type: 'business_mode', value: $mode);
        Cache::flush();
        RequestMemo::flush();
    }

    private function skipUnlessPublished(string $moduleName): void
    {
        if (! addon_published_status(moduleName: $moduleName)) {
            $this->markTestSkipped($moduleName.' addon is not published.');
        }
    }

    private function vendorShop(): Shop
    {
        return $this->requireFixture(
            Shop::query()->where('author_type', '!=', 'admin')->whereNotNull('slug')->whereHas('seller', fn ($seller) => $seller->where('status', 'approved'))->orderBy('id')->first(),
            'approved vendor shop',
        );
    }

    private function inHouseShop(): Shop
    {
        return $this->requireFixture(Shop::query()->where('author_type', 'admin')->first(), 'in-house shop');
    }

    private function createVendorScopedAdminCoupon(): Coupon
    {
        return Coupon::query()->create([
            'added_by' => 'admin',
            'business_module' => BusinessModule::RETAIL,
            'coupon_type' => 'discount_on_purchase',
            'coupon_bearer' => 'seller',
            'seller_id' => $this->vendorShop()->seller_id,
            'customer_id' => 0,
            'title' => 'Single vendor mode fixture',
            'code' => 'SVM'.random_int(100000, 999999),
            'start_date' => now()->subDay()->toDateString(),
            'expire_date' => now()->addDay()->toDateString(),
            'min_purchase' => 0,
            'max_discount' => 0,
            'discount' => 5,
            'discount_type' => 'amount',
            'status' => 1,
            'limit' => 10,
        ]);
    }
}
