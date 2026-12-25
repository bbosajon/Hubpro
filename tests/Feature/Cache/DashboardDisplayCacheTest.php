<?php

namespace Tests\Feature\Cache;

use App\Models\DeliveryMan;
use App\Models\Shop;
use App\Models\User;
use App\Services\New\CustomerService;
use App\Services\New\DeliveryManService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Models\AuctionBid;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\DashboardService as AuctionDashboardService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DashboardDisplayCacheTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        Cache::flush();
    }

    public function test_a_cached_top_customer_list_shows_the_customers_current_name_and_keeps_its_figures(): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $cachedCustomer = unserialize(serialize($customer))->setAttribute('orders_count', 7);
        $cachedList = new Collection([$cachedCustomer]);

        DB::table('users')->where('id', $customer->id)->update(['f_name' => 'Renamed customer', 'image' => 'renamed-customer.png']);

        $refreshedList = app(CustomerService::class)->withCurrentDisplayFields(records: $cachedList);

        $this->assertSame('Renamed customer', $refreshedList->first()->f_name);
        $this->assertSame('renamed-customer.png', $refreshedList->first()->image);
        $this->assertSame(7, $refreshedList->first()->orders_count);
    }

    public function test_a_cached_top_delivery_man_page_shows_the_delivery_mans_current_name_and_keeps_its_figures(): void
    {
        $deliveryMan = $this->requireFixture(DeliveryMan::query()->orderBy('id')->first(), 'delivery man');
        $cachedDeliveryMan = unserialize(serialize($deliveryMan))->setAttribute('delivered_orders_count', 12);
        $cachedPage = new LengthAwarePaginator(items: [$cachedDeliveryMan], total: 1, perPage: 10);

        DB::table('delivery_men')->where('id', $deliveryMan->id)->update(['f_name' => 'Renamed', 'l_name' => 'Rider']);

        $refreshedPage = app(DeliveryManService::class)->withCurrentDisplayFields(records: $cachedPage);

        $this->assertSame($cachedPage, $refreshedPage);
        $this->assertSame('Renamed', $refreshedPage->items()[0]->f_name);
        $this->assertSame('Rider', $refreshedPage->items()[0]->l_name);
        $this->assertSame(12, $refreshedPage->items()[0]->delivered_orders_count);
    }

    public function test_the_cached_auction_top_seller_list_shows_the_shops_current_name(): void
    {
        $auctionProduct = $this->requireFixture(
            AuctionProduct::query()->withoutGlobalScopes()
                ->where('owner_type', OwnerType::SELLER)
                ->whereIn('owner_id', Shop::query()->select('seller_id'))
                ->orderBy('id')
                ->first(),
            'vendor auction product with a shop',
        );
        $bid = $this->requireFixture(AuctionBid::query()->orderBy('id')->first(), 'auction bid');

        DB::table('auction_products')->where('id', $auctionProduct->id)->update([
            'winning_bid_id' => $bid->id,
            'delivery_status' => DeliveryStatus::DELIVERED,
        ]);

        $service = app(AuctionDashboardService::class);
        $this->assertSame($auctionProduct->owner_id, $this->topSellerShop(service: $service, ownerId: $auctionProduct->owner_id)?->seller_id);

        DB::table('shops')->where('seller_id', $auctionProduct->owner_id)->update(['name' => 'Renamed auction shop']);
        RequestMemo::flush();

        $this->assertSame('Renamed auction shop', $this->topSellerShop(service: $service, ownerId: $auctionProduct->owner_id)?->name);
    }

    private function topSellerShop(AuctionDashboardService $service, int $ownerId): ?Shop
    {
        foreach ($service->getCachedTopSellers(limit: 100) as $topSeller) {
            if ($topSeller['auction']?->owner_type === OwnerType::SELLER && (int) $topSeller['auction']->owner_id === $ownerId) {
                return $topSeller['auction']->seller?->shop;
            }
        }

        return null;
    }
}
