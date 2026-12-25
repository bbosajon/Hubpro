<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class PanelStatusBadgeTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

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
    public function a_delivered_sale_is_badged_and_listed_as_delivered(): void
    {
        $auction = $this->seedSoldAuction(deliveryStatus: DeliveryStatus::DELIVERED);

        $this->assertSame(DeliveryStatus::DELIVERED, $this->panelStatusOf(auctionId: $auction->id));
        $this->assertTrue($this->isListedUnder(auctionId: $auction->id, pageStatus: DeliveryStatus::DELIVERED));
        $this->assertFalse($this->isListedUnder(auctionId: $auction->id, pageStatus: AuctionStatus::PURCHASE_COMPLETE));
    }

    #[Test]
    public function every_delivery_stage_is_badged_as_that_stage(): void
    {
        foreach ([DeliveryStatus::READY_TO_DELIVERY, DeliveryStatus::ON_THE_WAY] as $deliveryStatus) {
            $auction = $this->seedSoldAuction(deliveryStatus: $deliveryStatus);

            $this->assertSame($deliveryStatus, $this->panelStatusOf(auctionId: $auction->id));
            $this->assertTrue($this->isListedUnder(auctionId: $auction->id, pageStatus: $deliveryStatus));
        }
    }

    #[Test]
    public function a_sale_not_yet_in_delivery_is_badged_as_purchase_complete(): void
    {
        $auction = $this->seedSoldAuction(deliveryStatus: null);

        $this->assertSame(AuctionStatus::PURCHASE_COMPLETE, $this->panelStatusOf(auctionId: $auction->id));
        $this->assertTrue($this->isListedUnder(auctionId: $auction->id, pageStatus: AuctionStatus::PURCHASE_COMPLETE));
    }

    #[Test]
    public function a_cancelled_auction_is_badged_as_canceled(): void
    {
        $auction = $this->seedAuction(['is_canceled' => 1]);

        $this->assertSame(AuctionStatus::CANCELED, $this->panelStatusOf(auctionId: $auction->id));
        $this->assertTrue($this->isListedUnder(auctionId: $auction->id, pageStatus: AuctionStatus::CANCELED));
    }

    #[Test]
    public function the_admin_detail_header_shows_the_delivered_label(): void
    {
        $admin = Admin::query()->orderBy('id')->first();

        if ($admin === null) {
            $this->markTestSkipped('The test database has no admin.');
        }

        $this->applyHttpViewSettings();
        $auction = $this->seedSoldAuction(deliveryStatus: DeliveryStatus::DELIVERED);

        $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.auction.products.view', ['id' => $auction->id]))
            ->assertOk()
            ->assertViewHas('statusLabel', 'Delivered')
            ->assertViewHas('statusBadgeColor', AuctionStatus::getBadgeColor(DeliveryStatus::DELIVERED));
    }

    #[Test]
    public function the_vendor_detail_header_shows_the_delivered_label(): void
    {
        $vendor = Seller::query()->where('status', 'approved')->orderBy('id')->first();

        if ($vendor === null) {
            $this->markTestSkipped('The test database has no approved vendor.');
        }

        $this->applyHttpViewSettings();
        $auction = $this->seedSoldAuction(deliveryStatus: DeliveryStatus::DELIVERED, overrides: ['owner_type' => OwnerType::SELLER, 'owner_id' => $vendor->id]);

        $this->actingAs($vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.auction.products.view', ['id' => $auction->id]))
            ->assertOk()
            ->assertViewHas('statusLabel', 'Delivered');
    }

    private function seedSoldAuction(?string $deliveryStatus, array $overrides = []): object
    {
        return $this->seedAuction([
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'delivery_status' => $deliveryStatus,
            ...$overrides,
        ]);
    }

    private function panelStatusOf(int $auctionId): string
    {
        $productService = app(ProductService::class);

        return $productService->getPanelStatus(product: $productService->findBy(params: ['id' => $auctionId]));
    }

    private function isListedUnder(int $auctionId, string $pageStatus): bool
    {
        $productService = app(ProductService::class);
        $filters = $productService->getAdminFilters(
            query: ['searchValue' => (string) $auctionId, 'filter_sort_by' => ''],
            type: ProductService::OWNER_INHOUSE,
            pageStatus: $pageStatus,
        );

        $page = $productService->getAdminPaginated(filters: $filters, perPage: 100, page: 1);

        return collect($page->items())->contains(fn (mixed $product): bool => (int) $product->id === $auctionId);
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
