<?php

namespace Tests\Feature\Auction;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\TestCase;

class CodCommissionPaidAmountViewTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;

    private const COMMISSION = 17.11;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
    }

    public function test_the_vendor_panel_shows_the_commission_note_and_a_wallet_link_without_amount_rows(): void
    {
        $html = view('auction::vendor-views.auction.products.partials._commission-withdraw-panel', $this->paidCodCommissionData())->render();

        $this->assertStringContainsString(translate('The admin commission for this auction is fully paid.'), $html);
        $this->assertSame(0, substr_count($html, $this->panelAmount(self::COMMISSION)));
        $this->assertStringContainsString(route('vendor.business-settings.withdraw.index'), $html);
        $this->assertStringNotContainsString('btn--primary', $html);
    }

    public function test_the_customer_website_shows_the_commission_that_was_paid(): void
    {
        $html = view('auction::themes.default.web-views.user-profile.partials._product-details._commission-withdraw-panel', $this->paidCodCommissionData())->render();

        $this->assertStringContainsString(translate('The admin commission for this auction is fully paid.'), $html);
        $this->assertSame(2, substr_count($html, webCurrencyConverter(amount: self::COMMISSION)));
    }

    private function paidCodCommissionData(): array
    {
        return [
            'auctionCommission' => [
                'total' => self::COMMISSION,
                'paid' => self::COMMISSION,
                'due' => 0.0,
                'is_collected_by_owner' => true,
            ],
            'auctionWalletUrl' => '#',
            'vendorWithdrawRequest' => null,
            'customerWithdrawRequest' => null,
        ];
    }

    private function panelAmount(float $amount): string
    {
        return setCurrencySymbol(amount: usdToDefaultCurrency(amount: $amount), currencyCode: getCurrencyCode());
    }
}
