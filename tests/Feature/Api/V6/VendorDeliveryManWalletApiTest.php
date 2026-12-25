<?php

namespace Tests\Feature\Api\V6;

use App\Events\CashCollectEvent;
use App\Events\WithdrawStatusUpdateEvent;
use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorDeliveryManWalletApiTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        Event::fake([CashCollectEvent::class, WithdrawStatusUpdateEvent::class]);
    }

    public function test_the_details_carry_the_panel_wallet_figures(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryManWithWallet(sellerId: $seller->id, cashInHand: 300, currentBalance: 100, pendingWithdraw: 20, totalWithdraw: 50);

        $this->getJson('api/v6/seller/delivery-men/'.$deliveryMan->id, $this->sellerHeaders($seller))
            ->assertOk()
            ->assertJsonPath('content.data.wallet_summary.cash_in_hand', 300)
            ->assertJsonPath('content.data.wallet_summary.adjusted_with_earnings', 80)
            ->assertJsonPath('content.data.wallet_summary.collectable_cash', 220)
            ->assertJsonPath('content.data.wallet_summary.current_balance', 100)
            ->assertJsonPath('content.data.wallet_summary.withdrawable_balance', 0)
            ->assertJsonPath('content.data.wallet_summary.pending_withdraw', 20)
            ->assertJsonPath('content.data.wallet_summary.total_withdraw', 50)
            ->assertJsonPath('content.data.wallet_summary.total_earn', 150)
            ->assertJsonPath('content.data.wallet.cash_in_hand', 300)
            ->assertJsonPath('content.data.withdrawable_balance', 0);
    }

    public function test_the_cash_collection_history_carries_the_form_figures_and_a_transaction_id(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryManWithWallet(sellerId: $seller->id, cashInHand: 300, currentBalance: 100);
        $headers = $this->sellerHeaders($seller);
        $uri = 'api/v6/seller/delivery-men/'.$deliveryMan->id.'/cash-collections';

        $this->postJson($uri, ['amount' => $this->shown(usd: 50)], $headers)
            ->assertStatus(201)
            ->assertJsonPath('content.data.settled_with_earnings', 0)
            ->assertJsonPath('content.data.wallet_summary.collectable_cash', 150);

        $history = $this->getJson($uri, $headers)
            ->assertOk()
            ->assertJsonPath('content.wallet_summary.cash_in_hand', 250)
            ->assertJsonPath('content.wallet_summary.adjusted_with_earnings', 100)
            ->assertJsonPath('content.wallet_summary.collectable_cash', 150)
            ->json('content.data');

        $this->assertCount(1, $history);
        $this->assertNotEmpty($history[0]['transaction_id']);
    }

    public function test_collecting_the_full_collectable_cash_reports_the_settled_part(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryManWithWallet(sellerId: $seller->id, cashInHand: 300, currentBalance: 100);

        $this->postJson('api/v6/seller/delivery-men/'.$deliveryMan->id.'/cash-collections', ['amount' => $this->shown(usd: 200)], $this->sellerHeaders($seller))
            ->assertStatus(201)
            ->assertJsonPath('identical_code', 'amount_received_successfully_201')
            ->assertJsonPath('content.data.settled_with_earnings', 100)
            ->assertJsonPath('content.data.wallet_summary.cash_in_hand', 0)
            ->assertJsonPath('content.data.wallet_summary.current_balance', 0)
            ->assertJsonPath('content.data.wallet_summary.total_withdraw', 100);
    }

    public function test_the_withdraw_list_narrows_to_one_delivery_man_with_tab_counts(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryManWithWallet(sellerId: $seller->id, cashInHand: 0, currentBalance: 100);
        $otherDeliveryMan = $this->deliveryManWithWallet(sellerId: $seller->id, cashInHand: 0, currentBalance: 100);
        $pendingId = $this->withdraw(sellerId: $seller->id, deliveryManId: $deliveryMan->id, approved: 0);
        $this->withdraw(sellerId: $seller->id, deliveryManId: $deliveryMan->id, approved: 1);
        $this->withdraw(sellerId: $seller->id, deliveryManId: $otherDeliveryMan->id, approved: 0);
        $this->withdraw(sellerId: $seller->id, deliveryManId: null, approved: 0);
        $headers = $this->sellerHeaders($seller);

        $response = $this->getJson('api/v6/seller/delivery-men/withdraws?delivery_man_id='.$deliveryMan->id.'&status=pending', $headers)
            ->assertOk()
            ->assertJsonPath('content.status_counts.all', 2)
            ->assertJsonPath('content.status_counts.pending', 1)
            ->assertJsonPath('content.status_counts.approved', 1)
            ->assertJsonPath('content.status_counts.denied', 0);

        $this->assertSame([$pendingId], array_column($response->json('content.data'), 'id'));
        $this->assertSame('pending', $response->json('content.data.0.status'));

        $this->getJson('api/v6/seller/delivery-men/withdraws', $headers)
            ->assertOk()
            ->assertJsonPath('content.status_counts.all', $this->sellerDeliveryManWithdrawCount(sellerId: $seller->id));
    }

    public function test_deciding_a_withdraw_returns_it_with_the_new_wallet(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryManWithWallet(sellerId: $seller->id, cashInHand: 0, currentBalance: 100, pendingWithdraw: 40);
        $withdrawId = $this->withdraw(sellerId: $seller->id, deliveryManId: $deliveryMan->id, approved: 0, amount: 40);
        $headers = $this->sellerHeaders($seller);

        $this->getJson('api/v6/seller/delivery-men/withdraws/'.$withdrawId, $headers)
            ->assertOk()
            ->assertJsonPath('content.data.status', 'pending')
            ->assertJsonPath('content.data.delivery_man.id', $deliveryMan->id);

        $this->putJson('api/v6/seller/delivery-men/withdraws/'.$withdrawId.'/status', ['approved' => 1, 'transaction_note' => 'Paid'], $headers)
            ->assertOk()
            ->assertJsonPath('content.data.withdraw.status', 'approved')
            ->assertJsonPath('content.data.withdraw.transaction_note', 'Paid')
            ->assertJsonPath('content.data.wallet_summary.current_balance', 60)
            ->assertJsonPath('content.data.wallet_summary.pending_withdraw', 0)
            ->assertJsonPath('content.data.wallet_summary.total_withdraw', 40);
    }

    public function test_another_vendors_delivery_man_is_not_found(): void
    {
        $seller = $this->approvedSeller();
        $inHouse = $this->deliveryManWithWallet(sellerId: 0, cashInHand: 100, currentBalance: 0);
        $headers = $this->sellerHeaders($seller);

        $this->getJson('api/v6/seller/delivery-men/'.$inHouse->id, $headers)->assertNotFound();
        $this->getJson('api/v6/seller/delivery-men/'.$inHouse->id.'/cash-collections', $headers)->assertNotFound();
        $this->getJson('api/v6/seller/delivery-men/withdraws?delivery_man_id='.$inHouse->id, $headers)
            ->assertOk()
            ->assertJsonCount(0, 'content.data')
            ->assertJsonPath('content.status_counts.all', 0);
    }

    private function sellerDeliveryManWithdrawCount(int $sellerId): int
    {
        return DB::table('withdraw_requests')->where('seller_id', $sellerId)->whereNotNull('delivery_man_id')->count();
    }

    private function withdraw(int $sellerId, ?int $deliveryManId, int $approved, float $amount = 10): int
    {
        return (int) DB::table('withdraw_requests')->insertGetId([
            'seller_id' => $sellerId,
            'delivery_man_id' => $deliveryManId,
            'amount' => $amount,
            'approved' => $approved,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function shown(float $usd): float
    {
        $rate = (float) currencyConverter(amount: 1);

        return roundCurrencyHalfUp(amount: $usd * ($rate > 0 ? 1 / $rate : 1));
    }

    private function deliveryManWithWallet(int $sellerId, float $cashInHand, float $currentBalance, float $pendingWithdraw = 0, float $totalWithdraw = 0): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Wallet',
            'l_name' => 'Api',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'wallet-api-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ])->save();

        DB::table('deliveryman_wallets')->insert([
            'delivery_man_id' => $deliveryMan->id,
            'current_balance' => $currentBalance,
            'cash_in_hand' => $cashInHand,
            'pending_withdraw' => $pendingWithdraw,
            'total_withdraw' => $totalWithdraw,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $deliveryMan;
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved seller',
        );
    }
}
