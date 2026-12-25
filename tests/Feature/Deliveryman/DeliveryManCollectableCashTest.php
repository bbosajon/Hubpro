<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Events\CashCollectEvent;
use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliveryManCollectableCashTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const CASH_IN_HAND = 1554.56;

    private const EARNINGS = 100.0;

    private const COLLECTABLE = 1454.56;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        Event::fake([CashCollectEvent::class]);
    }

    public function test_the_admin_cannot_receive_one_cent_above_the_collectable_cash(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->shown(usd: self::COLLECTABLE) + 0.01])
            ->assertRedirect();

        $this->assertWallet(deliveryMan: $deliveryMan, cashInHand: self::CASH_IN_HAND, currentBalance: self::EARNINGS, totalWithdraw: 0);
        $this->assertSame(0, $this->cashCollections(deliveryMan: $deliveryMan));
        $this->assertSame(0.0, $this->settledInLedger(deliveryMan: $deliveryMan));
    }

    public function test_receiving_exactly_the_collectable_cash_settles_the_rest_against_the_earnings(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->shown(usd: self::COLLECTABLE)])
            ->assertRedirect();

        $this->assertWallet(deliveryMan: $deliveryMan, cashInHand: 0, currentBalance: 0, totalWithdraw: self::EARNINGS);
        $this->assertSame(1, $this->cashCollections(deliveryMan: $deliveryMan));
        $this->assertEqualsWithDelta(self::EARNINGS, $this->settledInLedger(deliveryMan: $deliveryMan), 0.0001);
    }

    public function test_a_partial_collection_settles_nothing(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->shown(usd: 400)])
            ->assertRedirect();

        $this->assertWallet(deliveryMan: $deliveryMan, cashInHand: self::CASH_IN_HAND - 400, currentBalance: self::EARNINGS, totalWithdraw: 0, delta: 0.01);
        $this->assertSame(0.0, $this->settledInLedger(deliveryMan: $deliveryMan));
    }

    public function test_the_vendor_panel_caps_at_the_collectable_cash_and_adds_only_that_to_its_collected_cash(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryManWithWallet(sellerId: $seller->id);
        $collectedBefore = (float) DB::table('seller_wallets')->where('seller_id', $seller->id)->value('collected_cash');

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.delivery-man.wallet.cash-collect', ['id' => $deliveryMan->id]), ['amount' => $this->shown(usd: self::COLLECTABLE) + 0.01])
            ->assertRedirect();
        $this->assertWallet(deliveryMan: $deliveryMan, cashInHand: self::CASH_IN_HAND, currentBalance: self::EARNINGS, totalWithdraw: 0);

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.delivery-man.wallet.cash-collect', ['id' => $deliveryMan->id]), ['amount' => $this->shown(usd: self::COLLECTABLE)])
            ->assertRedirect();

        $this->assertWallet(deliveryMan: $deliveryMan, cashInHand: 0, currentBalance: 0, totalWithdraw: self::EARNINGS);
        $this->assertEqualsWithDelta($collectedBefore + self::COLLECTABLE, (float) DB::table('seller_wallets')->where('seller_id', $seller->id)->value('collected_cash'), 0.01);
        $this->assertEqualsWithDelta(self::EARNINGS, $this->settledInLedger(deliveryMan: $deliveryMan), 0.0001);
    }

    public function test_the_vendor_api_refuses_above_the_collectable_cash_and_settles_on_the_full_amount(): void
    {
        $seller = $this->approvedSeller();
        $deliveryMan = $this->deliveryManWithWallet(sellerId: $seller->id);
        $headers = $this->sellerHeaders($seller);
        $uri = 'api/v6/seller/delivery-men/'.$deliveryMan->id.'/cash-collections';

        $this->postJson($uri, ['amount' => $this->shown(usd: self::COLLECTABLE) + 0.01], $headers)
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'receive_amount_cannot_be_more_than_cash_in_hand_422');
        $this->postJson($uri, ['amount' => $this->shown(usd: self::COLLECTABLE)], $headers)
            ->assertStatus(201)
            ->assertJsonPath('identical_code', 'amount_received_successfully_201');

        $this->assertWallet(deliveryMan: $deliveryMan, cashInHand: 0, currentBalance: 0, totalWithdraw: self::EARNINGS);
        $this->assertEqualsWithDelta(self::EARNINGS, $this->settledInLedger(deliveryMan: $deliveryMan), 0.0001);
    }

    public function test_nothing_can_be_received_when_the_earnings_cover_all_the_cash(): void
    {
        $deliveryMan = $this->deliveryManWithWallet(sellerId: 0, cashInHand: 30, currentBalance: 100);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->shown(usd: 10)])
            ->assertRedirect();

        $this->assertWallet(deliveryMan: $deliveryMan, cashInHand: 30, currentBalance: 100, totalWithdraw: 0);
        $this->assertSame(0, $this->cashCollections(deliveryMan: $deliveryMan));
    }

    private function shown(float $usd): float
    {
        $rate = (float) currencyConverter(amount: 1);

        return roundCurrencyHalfUp(amount: $usd * ($rate > 0 ? 1 / $rate : 1));
    }

    private function settledInLedger(DeliveryMan $deliveryMan): float
    {
        $journalIds = DB::table('ledger_journals')
            ->where('event', LedgerEvent::DELIVERY_MAN_EARNING_SETTLED)
            ->whereIn('id', DB::table('ledger_entries')->where(['party_type' => LedgerAccount::PARTY_DELIVERY_MAN, 'party_id' => (string) $deliveryMan->id])->select('journal_id'))
            ->pluck('id');

        $side = fn (string $account, string $column): float => (float) DB::table('ledger_entries')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->whereIn('ledger_entries.journal_id', $journalIds)
            ->where('ledger_accounts.code', $account)
            ->sum('ledger_entries.'.$column);

        $this->assertEqualsWithDelta($side(LedgerAccount::PAYABLE_TO_DELIVERY_MEN, 'debit'), $side(LedgerAccount::CASH_HELD_BY_DELIVERY_MEN, 'credit'), 0.0001);

        return $side(LedgerAccount::PAYABLE_TO_DELIVERY_MEN, 'debit');
    }

    private function cashCollections(DeliveryMan $deliveryMan): int
    {
        return DB::table('delivery_man_transactions')->where('delivery_man_id', $deliveryMan->id)->count();
    }

    private function assertWallet(DeliveryMan $deliveryMan, float $cashInHand, float $currentBalance, float $totalWithdraw, float $delta = 0.0001): void
    {
        $wallet = DB::table('deliveryman_wallets')->where('delivery_man_id', $deliveryMan->id)->first();

        $this->assertEqualsWithDelta($cashInHand, (float) $wallet->cash_in_hand, $delta);
        $this->assertEqualsWithDelta($currentBalance, (float) $wallet->current_balance, $delta);
        $this->assertEqualsWithDelta($totalWithdraw, (float) $wallet->total_withdraw, $delta);
    }

    private function deliveryManWithWallet(int $sellerId, float $cashInHand = self::CASH_IN_HAND, float $currentBalance = self::EARNINGS): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Collectable',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'collectable-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ])->save();

        DB::table('deliveryman_wallets')->insert([
            'delivery_man_id' => $deliveryMan->id,
            'current_balance' => $currentBalance,
            'cash_in_hand' => $cashInHand,
            'pending_withdraw' => 0,
            'total_withdraw' => 0,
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

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}
