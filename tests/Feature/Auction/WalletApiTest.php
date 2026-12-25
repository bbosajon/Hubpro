<?php

namespace Tests\Feature\Auction;

use App\Models\Seller;
use App\Models\User;
use App\Utils\Helpers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\WalletTransactionType;
use Modules\Auction\app\Enums\WithdrawStatus;
use Modules\Auction\app\Events\AuctionWalletWithdrawSubmittedEvent;
use Modules\Auction\app\Services\New\Wallet\WalletService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class WalletApiTest extends ContractTestCase
{
    use AppliesHttpViewSettings;
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private static int $customerBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([AuctionWalletWithdrawSubmittedEvent::class]);
    }

    public static function retiredVendorEndpoints(): array
    {
        return [
            'withdraw store' => ['post', 'auction/seller/withdraws'],
            'withdraw amend' => ['put', 'auction/seller/withdraws/1'],
            'withdraw preview' => ['get', 'auction/seller/withdraws/preview/1'],
            'commission pay' => ['post', 'auction/seller/products/1/commission'],
        ];
    }

    public static function retiredCustomerEndpoints(): array
    {
        return [
            'withdraw store' => ['post', 'auction/withdraws'],
            'withdraw amend' => ['put', 'auction/withdraws/1'],
            'withdraw preview' => ['get', 'auction/withdraws/preview/1'],
            'commission pay' => ['post', 'auction/products/1/commission'],
        ];
    }

    #[Test]
    #[DataProvider('retiredVendorEndpoints')]
    public function a_retired_vendor_per_auction_endpoint_points_to_the_wallet(string $method, string $uri): void
    {
        $seller = $this->seedV6Seller();

        $response = $this->json($method, $this->url($uri), [], $this->bearer($seller['token']));

        $response->assertStatus(410);
        $this->assertSame('auction_endpoint_moved_to_wallet_410', $response->json('identical_code'));
    }

    #[Test]
    #[DataProvider('retiredCustomerEndpoints')]
    public function a_retired_customer_per_auction_endpoint_points_to_the_wallet(string $method, string $uri): void
    {
        Passport::actingAs($this->customer(), [], 'api');

        $response = $this->json($method, $this->url($uri));

        $response->assertStatus(410);
        $this->assertSame('auction_endpoint_moved_to_wallet_410', $response->json('identical_code'));
    }

    #[Test]
    public function the_per_auction_web_withdraw_and_commission_routes_are_gone(): void
    {
        foreach (['vendor.auction.withdraw.store', 'vendor.auction.withdraw.update', 'vendor.auction.cod-commission.pay', 'auction.withdraw.store', 'auction.cod-commission.pay', 'vendor.business-settings.withdraw.auction'] as $routeName) {
            $this->assertFalse(Route::has($routeName), "{$routeName} should be removed.");
        }
    }

    #[Test]
    public function the_vendor_wallet_endpoint_reports_balance_and_commission(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedWallet(ownerType: OwnerType::SELLER, ownerId: (int) $seller['id'], auctionBalance: 80);

        $response = $this->getJson($this->url('auction/seller/wallet'), $this->bearer($seller['token']));

        $response->assertOk();
        $this->assertSame('data_fetched_200', $response->json('identical_code'));
        $this->assertEquals(80, $response->json('content.data.auction_balance'));
        $this->assertTrue($response->json('content.data.can_adjust'));
        $this->assertFalse($response->json('content.data.can_pay_due'));
    }

    #[Test]
    public function the_vendor_adjustment_endpoint_moves_the_balance_into_the_vendor_wallet(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedWallet(ownerType: OwnerType::SELLER, ownerId: (int) $seller['id'], auctionBalance: 80);

        $response = $this->postJson($this->url('auction/seller/wallet/adjust'), [], $this->bearer($seller['token']));

        $response->assertOk();
        $this->assertSame('auction_wallet_adjusted_200', $response->json('identical_code'));
        $this->assertEquals(80, $response->json('content.data.moved_to_withdrawable'));
        $this->assertSame(80.0, (float) DB::table('seller_wallets')->where('seller_id', $seller['id'])->value('total_earning'));

        $this->postJson($this->url('auction/seller/wallet/adjust'), [], $this->bearer($seller['token']))
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'auction_wallet_nothing_to_adjust_422');
    }

    #[Test]
    public function paying_the_due_with_nothing_due_is_refused(): void
    {
        Passport::actingAs($this->customer(), [], 'api');
        $gateway = Helpers::getDefaultPaymentGateways()[0];
        DB::table('addon_settings')->where(['key_name' => $gateway, 'settings_type' => 'payment_config'])->delete();
        DB::table('addon_settings')->insert(['id' => (string) Str::uuid(), 'key_name' => $gateway, 'settings_type' => 'payment_config', 'is_active' => 1, 'live_values' => '{}', 'test_values' => '{}', 'mode' => 'test', 'created_at' => now(), 'updated_at' => now()]);

        $response = $this->postJson($this->url('auction/wallet/pay-due'), ['payment_method' => $gateway]);

        $response->assertStatus(422);
        $this->assertSame('auction_wallet_nothing_due_422', $response->json('identical_code'));
    }

    #[Test]
    public function a_customer_withdraws_from_the_withdrawable_balance_through_the_api(): void
    {
        $customer = $this->customer();
        $this->seedWallet(ownerType: OwnerType::CUSTOMER, ownerId: (int) $customer->id, withdrawable: 150);
        $methodId = $this->withdrawalMethod();
        Passport::actingAs($customer, [], 'api');

        $tooMuch = $this->postJson($this->url('auction/wallet/withdraws'), ['withdraw_method_id' => $methodId, 'amount' => 500, 'method_info' => ['account_number' => '123']]);
        $tooMuch->assertStatus(422);
        $this->assertSame('auction_wallet_insufficient_balance_422', $tooMuch->json('identical_code'));

        $response = $this->postJson($this->url('auction/wallet/withdraws'), ['withdraw_method_id' => $methodId, 'amount' => 100, 'method_info' => ['account_number' => '123']]);

        $response->assertStatus(201);
        $this->assertSame('auction_withdraw_submitted_201', $response->json('identical_code'));
        $this->assertNull($response->json('content.data.auction_product_id'));
        $this->assertSame(['withdrawable_balance' => 50.0, 'pending_withdraw' => 100.0], array_intersect_key(
            app(WalletService::class)->getSummary(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id),
            array_flip(['withdrawable_balance', 'pending_withdraw']),
        ));
        $this->assertSame(1, DB::table('auction_withdraws')->where(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customer->id, 'status' => WithdrawStatus::PENDING])->whereNull('auction_product_id')->count());

        $list = $this->getJson($this->url('auction/wallet/withdraws'));
        $list->assertOk();
        $this->assertCount(1, $list->json('content.data'));

        $history = $this->getJson($this->url('auction/wallet/transactions'));
        $history->assertOk();
        $this->assertSame(WalletTransactionType::WITHDRAW_REQUESTED, $history->json('content.data.0.type'));
    }

    #[Test]
    public function the_customer_wallet_endpoint_reports_the_current_step_like_the_storefront_page(): void
    {
        $customer = $this->customer();
        $this->seedWallet(ownerType: OwnerType::CUSTOMER, ownerId: (int) $customer->id, auctionBalance: 40, withdrawable: 60);
        Passport::actingAs($customer, [], 'api');

        $response = $this->getJson($this->url('auction/wallet'));

        $response->assertOk();
        $this->assertSame('data_fetched_200', $response->json('identical_code'));
        $this->assertSame('adjust', $response->json('content.data.current_step'));
        $this->assertSame(['adjust', 'pay_due', 'withdraw'], array_column($response->json('content.data.steps'), 'key'));
        $this->assertSame(['current', 'done', 'upcoming'], array_column($response->json('content.data.steps'), 'state'));

        $this->postJson($this->url('auction/wallet/adjust'))->assertOk();

        $this->assertSame('withdraw', $this->getJson($this->url('auction/wallet'))->json('content.data.current_step'));
    }

    #[Test]
    public function the_customer_withdraw_list_filters_by_the_storefront_status_tabs(): void
    {
        $customer = $this->customer();
        foreach ([WithdrawStatus::PENDING, WithdrawStatus::APPROVED, WithdrawStatus::DENIED_STATUS, WithdrawStatus::REJECTED] as $status) {
            DB::table('auction_withdraws')->insert(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customer->id, 'amount' => 10, 'commission_amount' => 0, 'request_time' => now(), 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }
        Passport::actingAs($customer, [], 'api');

        $this->assertCount(4, $this->getJson($this->url('auction/wallet/withdraws'))->json('content.data'));
        $this->assertCount(4, $this->getJson($this->url('auction/wallet/withdraws?status=all'))->json('content.data'));
        $this->assertSame([WithdrawStatus::PENDING], array_column($this->getJson($this->url('auction/wallet/withdraws?status=pending'))->json('content.data'), 'status'));
        $this->assertSame([WithdrawStatus::APPROVED], array_column($this->getJson($this->url('auction/wallet/withdraws?status=approved'))->json('content.data'), 'status'));
        $denied = array_column($this->getJson($this->url('auction/wallet/withdraws?status=denied'))->json('content.data'), 'status');
        sort($denied);
        $this->assertSame([WithdrawStatus::DENIED_STATUS, WithdrawStatus::REJECTED], $denied);

        $this->getJson($this->url('auction/wallet/withdraws?status=cancelled'))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'status');
    }

    #[Test]
    public function the_customer_due_payment_options_list_the_offline_methods_and_their_inputs(): void
    {
        $this->getJson($this->url('auction/wallet/due-payment-options'))->assertUnauthorized();

        DB::table('business_settings')->updateOrInsert(['type' => 'offline_payment'], ['value' => json_encode(['status' => 1])]);
        Cache::flush();
        $methodId = (int) DB::table('offline_payment_methods')->insertGetId([
            'method_name' => 'Wallet Api Bank Transfer',
            'method_fields' => json_encode([['input_name' => 'account_number', 'input_data' => '0123']]),
            'method_informations' => json_encode([['customer_input' => 'transaction_id', 'customer_placeholder' => 'Txn id', 'is_required' => 1]]),
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Passport::actingAs($this->customer(), [], 'api');

        $response = $this->getJson($this->url('auction/wallet/due-payment-options'));

        $response->assertOk();
        $this->assertSame('data_fetched_200', $response->json('identical_code'));
        $this->assertIsArray($response->json('content.data.gateways'));
        $this->assertTrue($response->json('content.data.has_any'));
        $method = collect($response->json('content.data.offline_methods'))->firstWhere('id', $methodId);
        $this->assertSame('Wallet Api Bank Transfer', $method['name']);
        $this->assertSame([['name' => 'transaction_id', 'label' => 'Transaction id', 'placeholder' => 'Txn id', 'is_required' => true]], $method['inputs']);
    }

    #[Test]
    public function the_storefront_wallet_page_and_withdraw_form_work_for_the_customer(): void
    {
        $customer = $this->customer();
        $this->seedWallet(ownerType: OwnerType::CUSTOMER, ownerId: (int) $customer->id, withdrawable: 60);
        $methodId = $this->withdrawalMethod();
        $this->applyHttpViewSettings();

        $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('auction.wallet.index'))->assertOk()->assertSee('Auction Wallet');

        $this->actingAs($customer, 'customer')
            ->post(route('auction.wallet.withdraw'), ['withdraw_method_id' => $methodId, 'amount' => 60, 'method_info' => ['account_number' => '123']])
            ->assertRedirect();

        $this->assertSame(0.0, app(WalletService::class)->getSummary(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id)['withdrawable_balance']);
    }

    public static function storefrontThemes(): array
    {
        return ['default' => ['default'], 'theme_aster' => ['theme_aster']];
    }

    #[Test]
    #[DataProvider('storefrontThemes')]
    public function the_storefront_wallet_shows_one_action_at_a_time_and_refuses_a_withdraw_until_settled(string $theme): void
    {
        config(['app.theme' => $theme]);
        $customer = $this->customer();
        $this->seedWallet(ownerType: OwnerType::CUSTOMER, ownerId: (int) $customer->id, auctionBalance: 40, withdrawable: 60);
        $methodId = $this->withdrawalMethod();
        $this->applyHttpViewSettings();

        $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('auction.wallet.index'))
            ->assertOk()
            ->assertSee('data-bs-target="#auction-wallet-adjustment-modal"', false)
            ->assertDontSee('data-bs-target="#auction-wallet-pay-due-modal"', false)
            ->assertDontSee('data-bs-target="#auction-wallet-withdraw-offcanvas"', false);

        $this->actingAs($customer, 'customer')
            ->post(route('auction.wallet.withdraw'), ['withdraw_method_id' => $methodId, 'amount' => 10, 'method_info' => ['account_number' => '123']])
            ->assertRedirect();

        Passport::actingAs($customer, [], 'api');
        $this->postJson($this->url('auction/wallet/withdraws'), ['withdraw_method_id' => $methodId, 'amount' => 10, 'method_info' => ['account_number' => '123']])
            ->assertStatus(409)
            ->assertJsonPath('identical_code', 'auction_wallet_unsettled_409');

        $this->assertSame(60.0, app(WalletService::class)->getSummary(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id)['withdrawable_balance']);
        $this->assertSame(0, DB::table('auction_withdraws')->where(['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customer->id])->count());

        $this->postJson($this->url('auction/wallet/adjust'))->assertOk();

        $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('auction.wallet.index'))
            ->assertOk()
            ->assertSee('data-bs-target="#auction-wallet-withdraw-offcanvas"', false)
            ->assertDontSee('data-bs-target="#auction-wallet-adjustment-modal"', false);
    }

    #[Test]
    public function the_vendor_withdraw_page_shows_the_auction_block_with_adjustment_and_due_actions(): void
    {
        $seller = $this->seedApiSeller();
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id']]);
        $this->seedWallet(ownerType: OwnerType::SELLER, ownerId: (int) $seller['id'], auctionBalance: 25);
        $this->putAuctionSetting('active_auction_for_vendor', 1);
        $this->applyHttpViewSettings();

        $this->actingAs(Seller::query()->findOrFail($seller['id']), 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.business-settings.withdraw.index'))
            ->assertOk()
            ->assertSee('Auction balance')
            ->assertSee('Total Commission')
            ->assertSee('Commission given')
            ->assertSee('Commission due')
            ->assertSee('Wallet Adjustment')
            ->assertSee(route('vendor.auction.wallet.adjust'), false);
    }

    #[Test]
    public function the_vendor_cannot_withdraw_until_the_auction_due_and_adjustment_are_settled(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id']]);
        $this->seedWallet(ownerType: OwnerType::SELLER, ownerId: (int) $seller['id'], auctionBalance: 25);
        DB::table('seller_wallets')->updateOrInsert(['seller_id' => $seller['id']], ['total_earning' => 100]);
        $this->putAuctionSetting('active_auction_for_vendor', 1);
        $this->applyHttpViewSettings();
        $methodId = $this->withdrawalMethod();
        DB::table('withdrawal_methods')->where('id', $methodId)->update(['vendor_status' => 1]);
        $vendor = Seller::query()->findOrFail($seller['id']);

        $this->actingAs($vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.business-settings.withdraw.index'))
            ->assertOk()
            ->assertSee('data-target="#auction-wallet-adjustment-modal"', false)
            ->assertDontSee('data-target="#auction-wallet-pay-due-modal"', false)
            ->assertDontSee('data-target=".withdraw-request-offcanvas"', false);

        $this->actingAs($vendor, 'seller')
            ->post(route('vendor.business-settings.withdraw.add'), ['withdraw_method' => $methodId, 'amount' => 10])
            ->assertSessionHasErrors('amount');

        $this->postJson($this->url('seller/withdraws'), ['withdraw_method' => $methodId, 'amount' => 10], $this->bearer($seller['token']))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'amount');

        $this->assertDatabaseMissing('withdraw_requests', ['seller_id' => $seller['id']]);
    }

    #[Test]
    public function the_seller_wallet_endpoint_asks_for_the_wallet_adjustment_while_an_auction_balance_remains(): void
    {
        $seller = $this->seedV6Seller();
        $this->seedAuction(['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id']]);
        $this->seedWallet(ownerType: OwnerType::SELLER, ownerId: (int) $seller['id'], auctionBalance: 25);
        DB::table('seller_wallets')->updateOrInsert(['seller_id' => $seller['id']], ['total_earning' => 100]);
        $this->putAuctionSetting('active_auction_for_vendor', 1);

        $response = $this->getJson($this->url('seller/wallet'), $this->bearer($seller['token']));

        $response->assertOk();
        $this->assertSame('data_fetched_200', $response->json('identical_code'));
        $this->assertSame('wallet_adjustment', $response->json('content.data.withdraw_action'));
        $this->assertTrue($response->json('content.data.is_withdraw_locked'));
        $this->assertEquals(100, $response->json('content.data.withdrawable_balance'));
        $this->assertEquals(25, $response->json('content.data.auction_wallet.auction_balance'));
        $this->assertEquals(25, $response->json('content.data.auction_wallet.adjustment_preview.moved_to_withdrawable'));
    }

    #[Test]
    public function the_seller_wallet_endpoint_offers_withdraw_without_an_auction_wallet(): void
    {
        $seller = $this->seedV6Seller();
        DB::table('seller_wallets')->updateOrInsert(['seller_id' => $seller['id']], ['total_earning' => 100]);

        $response = $this->getJson($this->url('seller/wallet'), $this->bearer($seller['token']));

        $response->assertOk();
        $this->assertSame('withdraw', $response->json('content.data.withdraw_action'));
        $this->assertFalse($response->json('content.data.is_withdraw_locked'));
        $this->assertNull($response->json('content.data.auction_wallet'));
        $this->assertEquals(0, $response->json('content.data.commission_due'));
    }

    #[Test]
    public function the_seller_wallet_endpoint_needs_a_seller_token(): void
    {
        $this->getJson($this->url('seller/wallet'))->assertUnauthorized();
    }

    private function seedWallet(string $ownerType, int $ownerId, float $auctionBalance = 0, float $withdrawable = 0): void
    {
        $walletService = app(WalletService::class);
        $wallet = $walletService->lockForOwner(ownerType: $ownerType, ownerId: $ownerId);
        $wallet->forceFill(['auction_balance' => $auctionBalance, 'withdrawable_balance' => $withdrawable, 'total_earning' => $auctionBalance + $withdrawable])->save();
    }

    private function withdrawalMethod(): int
    {
        return (int) DB::table('withdrawal_methods')->insertGetId([
            'method_name' => 'Wallet Api Bank',
            'method_fields' => json_encode([['input_type' => 'string', 'input_name' => 'account_number', 'placeholder' => 'Account', 'is_required' => 1]]),
            'is_default' => 0,
            'is_active' => 1,
            'customer_status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function customer(): User
    {
        $batch = ++self::$customerBatch;

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Wallet Api Customer',
            'f_name' => 'Wallet',
            'l_name' => 'Api',
            'email' => "auction.wallet.api.{$batch}.".uniqid().'@example.test',
            'phone' => '+1700950'.str_pad((string) $batch, 4, '0', STR_PAD_LEFT),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
