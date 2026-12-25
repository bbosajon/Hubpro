<?php

namespace Tests\Feature\Auction;

use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\View;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Services\New\InvoiceService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class InvoiceSellerBuyerTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->applyHttpViewSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_invoice_prints_the_seller_then_the_buyer_between_the_summary_and_the_payment_row(): void
    {
        $seller = Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();
        $seller->forceFill(['email' => 'invoice-seller@example.com', 'phone' => '+8801700000001'])->save();
        $winner = $this->winner(phone: '+15550000002');

        $html = $this->renderInvoice(owner: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller->id], winner: $winner);

        $claimedDate = strpos($html, translate('Claimed Date'));
        $sellerHeading = strpos($html, '<h5>'.translate('Seller').'</h5>');
        $buyerHeading = strpos($html, '<h5>'.translate('Buyer').'</h5>');
        $paymentHeading = strpos($html, '<h5>'.translate('Payment Information').'</h5>');

        $this->assertNotFalse($sellerHeading);
        $this->assertNotFalse($buyerHeading);
        $this->assertTrue($claimedDate < $sellerHeading && $sellerHeading < $buyerHeading && $buyerHeading < $paymentHeading);
        $this->assertStringContainsString('invoice-seller@example.com', $html);
        $this->assertStringContainsString('+8801700000001', $html);
        $this->assertStringContainsString(e($winner->email), $html);
        $this->assertStringContainsString('+15550000002', $html);
    }

    public function test_an_in_house_auction_invoice_names_the_in_house_shop_as_seller_and_leaves_out_empty_rows(): void
    {
        $winner = $this->winner(phone: null);

        $data = $this->buildInvoiceData(owner: ['owner_type' => OwnerType::ADMIN, 'owner_id' => 1], winner: $winner);
        $html = View::make('auction::web-views.invoice', $data)->render();

        $this->assertSame(getInHouseShopConfig(key: 'name'), $data['invoiceSeller']['name']);
        $this->assertArrayNotHasKey('phone', $data['invoiceBuyer']);
        $this->assertStringContainsString(e($data['invoiceSeller']['name']), $html);
        $this->assertNull($data['claimBillingInfo']);
        $this->assertNull($data['claimShippingInfo']);
        $this->assertSame(isset($data['invoiceSeller']['phone']) ? 1 : 0, substr_count($html, '>'.translate('Phone').'</td>'));
    }

    private function winner(?string $phone): User
    {
        $winner = User::query()->where('is_active', 1)->orderBy('id')->firstOrFail();
        $winner->forceFill(['email' => 'invoice-buyer@example.com', 'phone' => $phone])->save();

        return $winner;
    }

    private function renderInvoice(array $owner, User $winner): string
    {
        return View::make('auction::web-views.invoice', $this->buildInvoiceData(owner: $owner, winner: $winner))->render();
    }

    private function buildInvoiceData(array $owner, User $winner): array
    {
        $auction = $this->seedAuction([
            ...$owner,
            'winner_user_id' => $winner->id,
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
        ]);

        return app(InvoiceService::class)->buildViewData(id: $auction->id, currencyCode: 'USD');
    }
}
