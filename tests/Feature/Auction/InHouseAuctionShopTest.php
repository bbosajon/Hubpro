<?php

namespace Tests\Feature\Auction;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\Shop;
use App\Services\New\ShopService;
use App\Utils\Helpers;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Modules\Auction\app\Enums\OwnerType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class InHouseAuctionShopTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const SHOP_CLOSED_NOTICE = 'This shop is temporarily closed or on vacation';

    private const SHOP_CLOSED_BID_REFUSAL = 'This shop is temporarily closed or on vacation and is not accepting bids right now';

    private const SUB_ADMIN_OWNER_ID = 987654;

    private array $languageFiles = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->putAuctionSetting(type: 'auction_temporary_close', value: ['status' => 0]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function themes(): array
    {
        return ['default' => ['default'], 'theme_aster' => ['theme_aster']];
    }

    #[Test]
    public function the_admin_in_house_shop_page_links_the_auction_button_to_the_auction_shop_route(): void
    {
        $admin = Admin::query()->orderBy('id')->first();
        $shop = $this->inHouseShop();

        if ($admin === null) {
            $this->markTestSkipped('The test database has no admin.');
        }

        $this->applyHttpViewSettings();

        $response = $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.settings.business-settings.inhouse-shop'));

        $response->assertOk();
        $this->assertContains(
            route('auction.shop', ['slug' => $shop->slug]),
            array_column($response->viewData('storefrontLinks'), 'url'),
        );
    }

    #[Test]
    public function the_in_house_auction_shop_route_opens_the_in_house_auction_shop_page(): void
    {
        $shop = $this->inHouseShop();

        $this->get(route('auction.shop', ['slug' => $shop->slug]))
            ->assertRedirect(route('auction.products.author', ['author_type' => OwnerType::ADMIN, 'author_id' => $shop->id]));
    }

    #[Test]
    public function a_vendor_auction_shop_route_still_opens_that_vendors_auction_page(): void
    {
        $shop = $this->vendorShop();

        $this->get(route('auction.shop', ['slug' => $shop->slug]))
            ->assertRedirect(route('auction.products.author', ['author_type' => OwnerType::SELLER, 'author_id' => $shop->seller_id]));
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function the_in_house_auction_shop_page_lists_auctions_created_by_every_admin(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $shop = $this->inHouseShop();
        $subAdminAuction = $this->seedAuction(['owner_type' => OwnerType::ADMIN, 'owner_id' => self::SUB_ADMIN_OWNER_ID]);

        $response = $this->withSession(['local' => 'en'])
            ->get(route('auction.products.author', ['author_type' => OwnerType::ADMIN, 'author_id' => $shop->id]));

        $response->assertOk();
        $this->assertContains($subAdminAuction->id, $response->viewData('products')->pluck('id')->all());
        $this->assertSame(OwnerType::ADMIN, $response->viewData('authorContext')['owner_type']);
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function the_in_house_auction_shop_page_shows_the_closed_notice_while_in_house_auctions_are_closed(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $shop = $this->inHouseShop();
        $this->seedAuction();
        $url = route('auction.products.author', ['author_type' => OwnerType::ADMIN, 'author_id' => $shop->id]);

        $this->withSession(['local' => 'en'])->get($url)->assertOk()->assertDontSee(self::SHOP_CLOSED_NOTICE);

        $this->putAuctionSetting(type: 'auction_temporary_close', value: ['status' => 1]);

        $this->withSession(['local' => 'en'])->get($url)->assertOk()->assertSee(self::SHOP_CLOSED_NOTICE);
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function a_vendor_auction_shop_page_shows_the_closed_notice_while_the_vendor_closes_auctions(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $shop = $this->vendorShop();
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $shop->seller_id, 'shop_id' => $shop->id]);
        $url = route('auction.products.author', ['author_type' => OwnerType::SELLER, 'author_id' => $shop->seller_id]);

        $shop->forceFill(['auction_temporary_close' => 0, 'vacation_status' => 0])->save();
        $this->withSession(['local' => 'en'])->get($url)->assertOk()->assertDontSee(self::SHOP_CLOSED_NOTICE);

        $shop->forceFill(['auction_temporary_close' => 1])->save();
        $this->withSession(['local' => 'en'])->get($url)->assertOk()->assertSee(self::SHOP_CLOSED_NOTICE);
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    public function a_closed_in_house_shop_keeps_its_auctions_listed_but_refuses_new_bids(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $shop = $this->inHouseShop();
        $auction = $this->seedAuction();
        $this->putAuctionSetting(type: 'auction_temporary_close', value: ['status' => 1]);

        $listing = $this->withSession(['local' => 'en'])
            ->get(route('auction.products.author', ['author_type' => OwnerType::ADMIN, 'author_id' => $shop->id]));

        $listing->assertOk();
        $this->assertContains($auction->id, $listing->viewData('products')->pluck('id')->all());

        $this->withSession(['local' => 'en'])
            ->getJson(route('auction.product.bid-modal-content', ['id' => $auction->id]))
            ->assertForbidden()
            ->assertJsonPath('error', self::SHOP_CLOSED_BID_REFUSAL);
    }

    #[Test]
    public function the_auction_availability_help_text_promises_only_what_closing_does(): void
    {
        session(['local' => 'en']);

        $auctionRow = collect(app(ShopService::class)->getAvailabilityModules(
            moduleLabels: [BusinessModule::AUCTION => 'Auction'],
            availability: [BusinessModule::AUCTION => true],
        ))->firstWhere('key', BusinessModule::AUCTION);

        $this->assertSame(
            'Disable auctions to temporarily stop new bids and participation. Your auction listings stay visible and existing bids remain unaffected.',
            $auctionRow['description_on'],
        );
        $this->assertStringNotContainsString('hide', $auctionRow['description_on']);
    }

    private function inHouseShop(): Shop
    {
        $shop = Shop::query()->where('author_type', 'admin')->first();

        if ($shop === null || blank($shop->slug)) {
            $this->markTestSkipped('The test database has no in-house shop.');
        }

        return $shop;
    }

    private function vendorShop(): Shop
    {
        $sellerIds = Seller::query()->where('status', 'approved')->pluck('id');
        $shop = Shop::query()->whereIn('seller_id', $sellerIds)->whereNotNull('slug')->orderBy('id')->first();

        if ($shop === null) {
            $this->markTestSkipped('The test database has no approved vendor shop.');
        }

        return $shop;
    }

    private function bootTheme(string $theme): void
    {
        config(['app.theme' => $theme]);

        $themePath = base_path('resources/themes/'.$theme);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{messages,new-messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}
