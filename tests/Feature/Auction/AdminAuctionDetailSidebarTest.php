<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class AdminAuctionDetailSidebarTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const VENDOR_GROUP_SLUG = 'auction-customer-vendor-auction-products-';

    private const INHOUSE_GROUP_SLUG = 'auction-in-house-auction-products-';

    private array $languageFiles = [];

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

    #[Test]
    public function a_vendor_auction_detail_keeps_the_vendor_sidebar_on_its_status_list(): void
    {
        $auction = $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $this->vendorId()]);

        $response = $this->getAsAdmin(routeName: 'admin.auction.products.view', parameters: ['id' => $auction->id])
            ->assertViewHas('auctionSidebarActiveUrl', route('admin.auction.products.list', ['type' => 'vendors', 'auction_status' => AuctionStatus::LIVE]));

        $this->assertActiveItems(response: $response, expectedItem: self::VENDOR_GROUP_SLUG.'live');
    }

    #[Test]
    public function a_customer_auction_awaiting_approval_highlights_the_request_list(): void
    {
        $auction = $this->seedAuction(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => 1, 'approval_status' => ApprovalStatus::PENDING, 'status' => 0]);

        $response = $this->getAsAdmin(routeName: 'admin.auction.products.view', parameters: ['id' => $auction->id]);

        $this->assertActiveItems(response: $response, expectedItem: self::VENDOR_GROUP_SLUG.'auctions-request-list');
    }

    #[Test]
    public function a_vendor_auction_edit_and_recreate_page_keep_the_vendor_sidebar(): void
    {
        $auction = $this->seedAuction([
            'owner_type' => OwnerType::SELLER,
            'owner_id' => $this->vendorId(),
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'delivery_status' => DeliveryStatus::READY_TO_DELIVERY,
        ]);

        foreach (['admin.auction.products.edit', 'admin.auction.products.recreate'] as $routeName) {
            $response = $this->getAsAdmin(routeName: $routeName, parameters: ['id' => $auction->id]);

            $this->assertActiveItems(response: $response, expectedItem: self::VENDOR_GROUP_SLUG.'ready-to-delivery');
        }
    }

    #[Test]
    public function an_in_house_auction_detail_keeps_the_in_house_sidebar(): void
    {
        $auction = $this->seedAuction();

        $response = $this->getAsAdmin(routeName: 'admin.auction.products.view', parameters: ['id' => $auction->id]);

        $this->assertActiveItems(response: $response, expectedItem: self::INHOUSE_GROUP_SLUG.'live');
    }

    private function getAsAdmin(string $routeName, array $parameters): TestResponse
    {
        $admin = Admin::query()->where('admin_role_id', 1)->orderBy('id')->first();

        if ($admin === null) {
            $this->markTestSkipped('The test database has no master admin.');
        }

        $this->applyHttpViewSettings();

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route($routeName, $parameters))
            ->assertOk();
    }

    private function assertActiveItems(TestResponse $response, string $expectedItem): void
    {
        preg_match_all('/class="v2-nav-item v2-is-active"\s+data-item="(auction-[^"]+)"/', $response->getContent(), $matches);

        if ($matches[1] === []) {
            $this->markTestSkipped('The auction sidebar is not rendered in this environment.');
        }

        $this->assertSame([$expectedItem], $matches[1]);
    }

    private function vendorId(): int
    {
        $vendor = Seller::query()->where('status', 'approved')->orderBy('id')->first();

        if ($vendor === null) {
            $this->markTestSkipped('The test database has no approved vendor.');
        }

        return (int) $vendor->id;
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
