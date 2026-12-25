<?php

namespace Tests\Feature\Auction;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\TaxModule\app\Models\SystemTaxSetup;
use Modules\TaxModule\app\Models\Tax;
use Modules\TaxModule\app\Models\TaxAdditionalSetup;
use Modules\TaxModule\app\Services\New\SystemTaxSetupService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class ClaimAmountConsistencyTest extends ContractTestCase
{
    use AppliesHttpViewSettings;
    use PinsBusinessSettings;
    use PinsCurrencies;
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private const BID_AMOUNT = 9.5;

    private const SHIPPING_FEE = 0.16;

    private const BID_TAX_RATE = 15;

    private const SHIPPING_TAX_RATE = 8;

    private const CLAIM_TAX = 1.4378;

    private const CLAIM_TOTAL = 11.0978;

    private const BID_TAX = 1.425;

    private const SHIPPING_TAX = 0.0128;

    private const CHECKOUT_FIGURES = ['total' => self::CLAIM_TOTAL, 'tax' => self::BID_TAX, 'tax on delivery charge' => self::SHIPPING_TAX];

    private const THEMES = ['default', 'theme_aster'];

    private static int $claimCustomerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->pinBusinessSettings(settings: [
            'auction_entry_fee_amount_status' => 0,
            'auction_winner_claim_time_limit' => ['status' => 0, 'value' => 0, 'unit' => 'hour'],
            'currency_symbol_position' => 'left',
        ]);
    }

    public static function decimalPlaces(): array
    {
        return [
            'two decimals' => [2],
            'three decimals' => [3],
            'no decimals' => [0],
        ];
    }

    #[Test]
    #[DataProvider('decimalPlaces')]
    public function the_admin_auction_view_shows_the_claim_tax_total_and_payment_amount_rounded_half_up(int $decimals): void
    {
        $this->pinSingleUsdCurrency(decimals: $decimals);
        $admin = $this->requireRow(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
        $this->applyHttpViewSettings();
        $auction = $this->claimedAuction(ownerType: OwnerType::ADMIN, ownerId: 1);

        $html = $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.auction.products.view', ['id' => $auction['id']]))
            ->assertOk()
            ->getContent();

        $this->assertShowsBidFourteenFigures(html: $html, decimals: $decimals, portal: 'admin auction view');
    }

    #[Test]
    #[DataProvider('decimalPlaces')]
    public function the_vendor_auction_view_shows_the_claim_tax_and_total_rounded_half_up(int $decimals): void
    {
        $this->pinSingleUsdCurrency(decimals: $decimals);
        $vendor = $this->requireRow(Seller::query()->where('status', 'approved')->where('id', '!=', 1)->orderBy('id')->first(), 'approved vendor');
        $this->applyHttpViewSettings();
        $auction = $this->claimedAuction(ownerType: OwnerType::SELLER, ownerId: (int) $vendor->id);

        $html = $this->actingAs($vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.auction.products.view', ['id' => $auction['id']]))
            ->assertOk()
            ->getContent();

        $this->assertShowsBidFourteenFigures(html: $html, decimals: $decimals, portal: 'vendor auction view');
    }

    #[Test]
    #[DataProvider('decimalPlaces')]
    public function the_claim_checkout_computes_and_shows_the_same_tax_and_total_on_every_theme(int $decimals): void
    {
        if (! addon_published_status('TaxModule')) {
            $this->markTestSkipped('TaxModule is not published.');
        }

        $this->pinSingleUsdCurrency(decimals: $decimals);
        $this->pinBidAndShippingTax();
        $this->bootStorefrontTheme(theme: 'default');
        $winner = $this->claimCustomer();
        $auctionId = $this->seedAuction([
            'shipping_fee' => self::SHIPPING_FEE,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subMinute(),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
            'starting_price' => self::BID_AMOUNT,
            'current_highest_bid_amount' => self::BID_AMOUNT,
            'total_bids' => 1,
        ])->id;
        $this->placeBid(auctionId: $auctionId, userId: (int) $winner->id);

        $response = $this->actingAs($winner, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('auction.claim.checkout', ['auctionProductId' => $auctionId]))
            ->assertOk();

        $this->assertEqualsWithDelta(self::CLAIM_TOTAL, (float) $response->original->getData()['totalPayable'], 0.0000001);
        $this->assertShowsBidFourteenFigures(html: $response->getContent(), decimals: $decimals, portal: 'claim checkout', figures: self::CHECKOUT_FIGURES);

        foreach (self::THEMES as $theme) {
            $this->bootStorefrontTheme(theme: $theme);

            $this->assertShowsBidFourteenFigures(
                html: view(auctionThemeView('web-views.product.details._claim-checkout'), $response->original->getData())->render(),
                decimals: $decimals,
                portal: "claim checkout ({$theme})",
                figures: self::CHECKOUT_FIGURES,
            );
        }
    }

    #[Test]
    public function the_v6_seller_and_customer_endpoints_return_the_stored_claim_figures_unrounded(): void
    {
        $this->pinSingleUsdCurrency(decimals: 2);
        $seller = $this->seedV6Seller();
        $customerId = $this->actingAsApiCustomer();
        $auction = $this->claimedAuction(ownerType: OwnerType::SELLER, ownerId: $seller['id'], winnerId: $customerId, overrides: ['shop_id' => $seller['shop_id']]);

        $sellerDetail = $this->apiGet("auction/seller/products/{$auction['id']}", $this->bearer($seller['token']))->assertOk()->json('content.data');
        $this->assertEqualsWithDelta(self::CLAIM_TAX, (float) $sellerDetail['total_tax_amount'], 0.0000001);

        $board = collect($this->apiGet('auction/products/my-bids?status=all&limit=10&offset=1')->assertOk()->json('content.data'))->keyBy('id');
        $this->assertEqualsWithDelta(self::CLAIM_TAX, (float) $board[$auction['id']]['total_tax_amount'], 0.0000001);
        $this->assertSame('1.44', number_format(round((float) $board[$auction['id']]['total_tax_amount'], 2), 2));
    }

    private function assertShowsBidFourteenFigures(string $html, int $decimals, string $portal, ?array $figures = null): void
    {
        foreach ($figures ?? ['tax' => self::CLAIM_TAX, 'total' => self::CLAIM_TOTAL] as $figure => $storedAmount) {
            $halfUp = number_format(round($storedAmount, $decimals), $decimals);
            $roundedDown = number_format(floor(round($storedAmount * (10 ** $decimals), 6)) / (10 ** $decimals), $decimals);

            $this->assertStringContainsString('USD'.$halfUp, $html, "The {$portal} shows the {$figure} as {$halfUp}.");

            if ($roundedDown !== $halfUp) {
                $this->assertStringNotContainsString('USD'.$roundedDown, $html, "The {$portal} must not show the {$figure} rounded down to {$roundedDown}.");
            }
        }
    }

    private function claimedAuction(string $ownerType, int $ownerId, ?int $winnerId = null, array $overrides = []): array
    {
        $winnerId ??= (int) $this->claimCustomer()->id;
        $auctionId = $this->seedAuction([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'shipping_fee' => self::SHIPPING_FEE,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'starting_price' => self::BID_AMOUNT,
            'current_highest_bid_amount' => self::BID_AMOUNT,
            'total_bids' => 1,
            'winner_user_id' => $winnerId,
            'total_tax_amount' => self::CLAIM_TAX,
            ...$overrides,
        ])->id;
        $bidId = $this->placeBid(auctionId: $auctionId, userId: $winnerId);

        DB::table('auction_products')->where('id', $auctionId)->update(['winning_bid_id' => $bidId]);
        DB::table('auction_transactions')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $winnerId,
            'bid_id' => $bidId,
            'type' => 'auction_payment',
            'amount' => self::CLAIM_TOTAL,
            'payment_method' => 'cash_on_delivery',
            'payment_status' => 'unpaid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['id' => $auctionId, 'bid_id' => $bidId];
    }

    private function placeBid(int $auctionId, int $userId): int
    {
        return (int) DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => self::BID_AMOUNT,
            'is_withdraw_bid' => 0,
            'bid_time' => now()->subDays(2)->subHour(),
            'created_at' => now()->subDays(2)->subHour(),
            'updated_at' => now()->subDays(2)->subHour(),
        ]);
    }

    private function claimCustomer(): User
    {
        $batch = ++self::$claimCustomerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Claim Amount Customer',
            'f_name' => 'Claim',
            'l_name' => 'Amount',
            'email' => "claim.amount.{$batch}.".uniqid().'@example.test',
            'phone' => '+1700300'.str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'wallet_balance' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function pinBidAndShippingTax(): void
    {
        SystemTaxSetup::query()->where('business_module', BusinessModule::AUCTION)->delete();
        Tax::query()->where('business_module', BusinessModule::AUCTION)->update(['is_default' => 0]);

        $bidTax = Tax::query()->create(['name' => 'Claim VAT', 'tax_rate' => self::BID_TAX_RATE, 'is_default' => 1, 'is_active' => 1, 'business_module' => BusinessModule::AUCTION]);
        $shippingTax = Tax::query()->create(['name' => 'Claim shipping VAT', 'tax_rate' => self::SHIPPING_TAX_RATE, 'is_default' => 1, 'is_active' => 1, 'business_module' => BusinessModule::AUCTION]);

        $setup = SystemTaxSetup::query()->create([
            'tax_type' => 'order_wise',
            'country_code' => null,
            'tax_payer' => SystemTaxSetupService::TAX_PAYER_VENDOR,
            'business_module' => BusinessModule::AUCTION,
            'is_default' => 1,
            'is_active' => 1,
            'is_included' => 0,
            'tax_ids' => [(string) $bidTax->id],
        ]);

        TaxAdditionalSetup::query()->create([
            'name' => 'tax_on_shipping_charge',
            'system_tax_setup_id' => $setup->id,
            'tax_ids' => [(string) $shippingTax->id],
            'is_active' => 1,
        ]);

        AppCache::forgetAll();
        RequestMemo::flush();
    }

    private function bootStorefrontTheme(string $theme): void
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

    private function pinSingleUsdCurrency(int $decimals): void
    {
        $this->pinCurrencies(rates: ['USD' => 1], defaultCode: 'USD', currencyModel: 'single_currency', decimals: $decimals);
    }

    private function requireRow(mixed $row, string $description): mixed
    {
        if ($row === null) {
            $this->markTestSkipped("The test database has no {$description}.");
        }

        return $row;
    }
}
