<?php

namespace Tests\Feature\Deliveryman;

use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Services\New\DeliverymanWalletService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class DeliveryManWalletOverviewTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        $this->applyHttpViewSettings();
    }

    public static function walletCases(): array
    {
        return [
            'cash below earnings' => [100, 30, 0, 30, 0],
            'cash above earnings' => [100, 300, 0, 100, 200],
            'cash equals earnings' => [100, 100, 0, 100, 0],
            'pending withdraw kept out' => [100, 30, 80, 20, 10],
            'no earnings' => [0, 50, 0, 0, 50],
            'no cash' => [40, 0, 0, 0, 0],
            'earnings all pending' => [40, 50, 40, 0, 50],
        ];
    }

    #[DataProvider('walletCases')]
    public function test_collectable_cash_is_cash_in_hand_minus_what_the_free_earnings_settle(
        float $currentBalance,
        float $cashInHand,
        float $pendingWithdraw,
        float $expectedAdjusted,
        float $expectedCollectable,
    ): void {
        $deliveryMan = $this->createDeliveryMan(sellerId: 0);
        $this->createWallet(deliveryManId: $deliveryMan->id, currentBalance: $currentBalance, cashInHand: $cashInHand, pendingWithdraw: $pendingWithdraw);

        $summary = app(DeliverymanWalletService::class)->getBalanceSummary(deliverymanId: $deliveryMan->id);

        $this->assertEqualsWithDelta($expectedAdjusted, $summary['adjustable_amount'], 0.0001);
        $this->assertEqualsWithDelta($expectedCollectable, $summary['collectable_cash'], 0.0001);
        $this->assertEqualsWithDelta($cashInHand, $summary['cash_in_hand'], 0.0001);
    }

    public function test_no_route_lets_anyone_adjust_a_delivery_man_wallet(): void
    {
        $this->assertFalse(Route::has('admin.people.delivery-man.wallet-adjust'));
        $this->assertFalse(Route::has('vendor.delivery-man.wallet.adjust'));

        $seller = $this->approvedSeller();
        $deliveryMan = $this->createDeliveryMan(sellerId: $seller->id);
        $this->createWallet(deliveryManId: $deliveryMan->id, currentBalance: 100, cashInHand: 30);

        $this->postJson('api/v6/seller/delivery-men/'.$deliveryMan->id.'/wallet-adjustment', [], $this->sellerHeaders($seller))
            ->assertNotFound();
        $this->assertWallet(deliveryManId: $deliveryMan->id, currentBalance: 100, cashInHand: 30);
    }

    public function test_the_overview_pages_show_collectable_cash_and_cash_in_hand_without_an_adjustment_button(): void
    {
        $seller = $this->approvedSeller();
        $inHouse = $this->createDeliveryMan(sellerId: 0);
        $vendorOwned = $this->createDeliveryMan(sellerId: $seller->id);
        $this->createWallet(deliveryManId: $inHouse->id, currentBalance: 100, cashInHand: 30);
        $this->createWallet(deliveryManId: $vendorOwned->id, currentBalance: 100, cashInHand: 30);
        $money = fn (float $usd): string => setCurrencySymbol(amount: usdToDefaultCurrency(amount: $usd), currencyCode: getCurrencyCode());

        $this->actingAs($this->admin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.people.delivery-man.earning-statement-overview', ['id' => $inHouse->id]))
            ->assertOk()
            ->assertSeeInOrder([$money(0), 'Collectable cash', $money(30), 'Cash in hand'])
            ->assertDontSee('Adjusted with earnings')
            ->assertDontSee('Wallet Adjustment')
            ->assertDontSee('wallet-adjustment-modal', false);
        $this->actingAs($seller, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.delivery-man.wallet.index', ['id' => $vendorOwned->id]))
            ->assertOk()
            ->assertSeeInOrder([$money(0), 'Collectable cash', $money(30), 'Cash in hand'])
            ->assertDontSee('Adjusted with earnings')
            ->assertDontSee('Wallet Adjustment')
            ->assertDontSee('wallet-adjustment-modal', false);

        $this->assertWallet(deliveryManId: $inHouse->id, currentBalance: 100, cashInHand: 30);
        $this->assertWallet(deliveryManId: $vendorOwned->id, currentBalance: 100, cashInHand: 30);
    }

    public function test_the_collect_cash_pages_show_collectable_cash_without_fill_buttons(): void
    {
        $seller = $this->approvedSeller();
        $inHouse = $this->createDeliveryMan(sellerId: 0);
        $vendorOwned = $this->createDeliveryMan(sellerId: $seller->id);
        $this->createWallet(deliveryManId: $inHouse->id, currentBalance: 100, cashInHand: 300);
        $this->createWallet(deliveryManId: $vendorOwned->id, currentBalance: 100, cashInHand: 300);
        $money = fn (float $usd): string => setCurrencySymbol(amount: usdToDefaultCurrency(amount: $usd), currencyCode: getCurrencyCode());

        foreach ([
            [$this->admin(), 'admin', route('admin.people.delivery-man.collect-cash', ['id' => $inHouse->id])],
            [$seller, 'seller', route('vendor.delivery-man.wallet.cash-collect', ['id' => $vendorOwned->id])],
        ] as [$user, $guard, $url]) {
            $this->actingAs($user, $guard)
                ->withSession(['local' => 'en'])
                ->get($url)
                ->assertOk()
                ->assertSeeInOrder(['Cash in hand', $money(300), 'Adjusted with earnings', $money(100), 'Collectable cash', $money(200)])
                ->assertDontSee('cash-collect-fill', false)
                ->assertDontSee('Full cash in hand')
                ->assertSee('Collection history')
                ->assertSee('Transaction ID');
        }
    }

    public function test_the_overview_lists_only_this_delivery_mans_withdraw_requests(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: 0);
        $other = $this->createDeliveryMan(sellerId: 0);
        $this->createWallet(deliveryManId: $deliveryMan->id, currentBalance: 100, cashInHand: 0);
        $ownWithdrawId = $this->createWithdrawRequest(deliveryManId: $deliveryMan->id, amount: 11, approved: 0);
        $approvedWithdrawId = $this->createWithdrawRequest(deliveryManId: $deliveryMan->id, amount: 12, approved: 1);
        $otherWithdrawId = $this->createWithdrawRequest(deliveryManId: $other->id, amount: 13, approved: 0);

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.delivery-man.earning-statement-overview', ['id' => $deliveryMan->id, 'withdraw_status' => 'pending']))
            ->assertOk()
            ->assertSee(route('admin.people.delivery-man.withdraw-view', [$ownWithdrawId]), false)
            ->assertDontSee(route('admin.people.delivery-man.withdraw-view', [$approvedWithdrawId]), false)
            ->assertDontSee(route('admin.people.delivery-man.withdraw-view', [$otherWithdrawId]), false);
    }

    private function assertWallet(int $deliveryManId, float $currentBalance, float $cashInHand): void
    {
        $wallet = DB::table('deliveryman_wallets')->where('delivery_man_id', $deliveryManId)->first();

        $this->assertEqualsWithDelta($currentBalance, (float) $wallet->current_balance, 0.0001);
        $this->assertEqualsWithDelta($cashInHand, (float) $wallet->cash_in_hand, 0.0001);
    }

    private function createWallet(int $deliveryManId, float $currentBalance, float $cashInHand, float $pendingWithdraw = 0): void
    {
        DB::table('deliveryman_wallets')->insert([
            'delivery_man_id' => $deliveryManId,
            'current_balance' => $currentBalance,
            'cash_in_hand' => $cashInHand,
            'pending_withdraw' => $pendingWithdraw,
            'total_withdraw' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createWithdrawRequest(int $deliveryManId, float $amount, int $approved): int
    {
        return (int) DB::table('withdraw_requests')->insertGetId([
            'delivery_man_id' => $deliveryManId,
            'admin_id' => 0,
            'amount' => $amount,
            'approved' => $approved,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createDeliveryMan(int $sellerId): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Overview',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'wallet-overview-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ])->save();

        return $deliveryMan;
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved seller',
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}
