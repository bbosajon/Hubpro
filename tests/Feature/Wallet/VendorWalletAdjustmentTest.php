<?php

namespace Tests\Feature\Wallet;

use App\Contracts\AuctionCommissionDueSettler;
use App\Events\VendorCommissionDueBalancePaymentRequestedEvent;
use App\Models\Seller;
use App\Services\BusinessModule\NullAuctionCommissionDueSettler;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Services\New\VendorWalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class VendorWalletAdjustmentTest extends ContractTestCase
{
    use AppliesHttpViewSettings;
    use PinsBusinessSettings;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private static int $tokenBatch = 0;

    private FakeAuctionSettler $auctionSettler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->auctionSettler = new FakeAuctionSettler;
        $this->app->instance(AuctionCommissionDueSettler::class, $this->auctionSettler);
    }

    #[Test]
    public function a_balance_covering_every_module_due_can_be_adjusted_and_shows_the_balance_left(): void
    {
        $sellerId = $this->wallet(totalEarning: 1043, commissionDue: 95);
        $this->auctionSettler->due = 16.1;

        $summary = $this->summary(sellerId: $sellerId);

        $this->assertTrue($summary['canPayCommissionDueFromBalance']);
        $this->assertEqualsWithDelta(931.9, $summary['balanceAfterAdjustment'], 0.0001);
    }

    #[Test]
    public function a_balance_below_the_due_cannot_be_adjusted(): void
    {
        $sellerId = $this->wallet(totalEarning: 50, commissionDue: 111.1);

        $summary = $this->summary(sellerId: $sellerId);

        $this->assertFalse($summary['canPayCommissionDueFromBalance']);
        $this->assertNull($summary['balanceAfterAdjustment']);
    }

    #[Test]
    public function the_auction_balance_counts_toward_covering_the_due(): void
    {
        $sellerId = $this->wallet(totalEarning: 50, commissionDue: 100);
        $this->auctionSettler->balance = 80;
        $this->auctionSettler->due = 20;

        $summary = $this->summary(sellerId: $sellerId);

        $this->assertTrue($summary['canPayCommissionDueFromBalance']);
        $this->assertEqualsWithDelta(10.0, $summary['balanceAfterAdjustment'], 0.0001);
    }

    #[Test]
    public function one_adjustment_moves_the_auction_balance_first_then_pays_the_rest_from_the_balance(): void
    {
        $sellerId = $this->wallet(totalEarning: 50, commissionDue: 100);
        $this->auctionSettler->sellerId = $sellerId;
        $this->auctionSettler->balance = 80;
        $this->auctionSettler->due = 20;

        $payment = new VendorCommissionDueBalancePaymentRequestedEvent(sellerId: $sellerId);
        event($payment);

        $this->assertSame(VendorCommissionDuePaymentService::OUTCOME_OK, $payment->outcome);
        $this->assertEqualsWithDelta(120.0, $payment->amountPaid, 0.0001);
        $this->assertTrue($this->auctionSettler->wasAdjusted);
        $this->assertEqualsWithDelta(0.0, $this->auctionSettler->balance, 0.0001);
        $this->assertEqualsWithDelta(0.0, $this->auctionSettler->due, 0.0001);
        $wallet = DB::table('seller_wallets')->where('seller_id', $sellerId)->first();
        $this->assertEqualsWithDelta(10.0, (float) $wallet->total_earning, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $wallet->commission_due, 0.0001);
    }

    #[Test]
    public function a_balance_with_no_auction_balance_never_runs_the_auction_adjustment(): void
    {
        $sellerId = $this->wallet(totalEarning: 1043, commissionDue: 111.1);

        $payment = new VendorCommissionDueBalancePaymentRequestedEvent(sellerId: $sellerId);
        event($payment);

        $this->assertSame(VendorCommissionDuePaymentService::OUTCOME_OK, $payment->outcome);
        $this->assertFalse($this->auctionSettler->wasAdjusted);
        $this->assertEqualsWithDelta(931.9, (float) DB::table('seller_wallets')->where('seller_id', $sellerId)->value('total_earning'), 0.0001);
    }

    #[Test]
    public function the_withdraw_page_shows_wallet_adjustment_when_the_balance_covers_the_due(): void
    {
        $this->applyHttpViewSettings();
        $sellerId = $this->wallet(totalEarning: 1043, commissionDue: 111.1);

        $response = $this->withdrawPage(sellerId: $sellerId);

        $response->assertOk();
        $response->assertSee('Wallet Adjustment');
        $response->assertSee('Balance after adjustment');
        $response->assertSee('value="'.VendorCommissionDuePaymentService::METHOD_WALLET.'"', false);
        $response->assertDontSee('data-target="#pay-commission-due-modal"', false);
    }

    #[Test]
    public function the_withdraw_page_shows_pay_commission_due_when_the_balance_is_lower(): void
    {
        $this->applyHttpViewSettings();
        $sellerId = $this->wallet(totalEarning: 50, commissionDue: 111.1);

        $response = $this->withdrawPage(sellerId: $sellerId);

        $response->assertOk();
        $response->assertSee('data-target="#pay-commission-due-modal"', false);
        $response->assertDontSee('Balance after adjustment');
    }

    #[Test]
    public function the_wallet_adjustment_button_is_disabled_while_an_offline_payment_waits(): void
    {
        $this->applyHttpViewSettings();
        $sellerId = $this->wallet(totalEarning: 1043, commissionDue: 111.1);
        $this->auctionSettler->isPendingDueRequest = true;

        $response = $this->withdrawPage(sellerId: $sellerId);

        $response->assertOk();
        $response->assertSee('Pending approval');
        $response->assertSee('An offline commission payment is waiting for admin approval');
        $response->assertDontSee('Balance after adjustment');
    }

    #[Test]
    public function the_vendor_app_wallet_says_whether_the_due_can_be_adjusted_from_the_balance(): void
    {
        $seller = $this->seller();
        $this->wallet(totalEarning: 1043, commissionDue: 111.1, sellerId: $seller['id']);

        $payment = $this->getJson($this->url('seller/wallet'), $this->bearer($seller['token']))
            ->assertOk()
            ->json('content.data.commission_due_payment');

        $this->assertTrue($payment['can_adjust_from_balance']);
        $this->assertEqualsWithDelta(931.9, $payment['balance_after_adjustment'], 0.0001);
    }

    private function summary(int $sellerId): array
    {
        $due = (float) DB::table('seller_wallets')->where('seller_id', $sellerId)->value('commission_due') + $this->auctionSettler->due;

        return app(VendorWalletService::class)->getSummary(
            sellerId: $sellerId,
            auctionWallet: $this->auctionSettler->balance > 0 || $this->auctionSettler->due > 0
                ? ['auction_balance' => $this->auctionSettler->balance, 'commission_due' => $this->auctionSettler->due]
                : null,
            payableCommissionDue: $due,
        );
    }

    private function withdrawPage(int $sellerId): TestResponse
    {
        return $this->withSession(['local' => 'en'])
            ->actingAs(Seller::query()->findOrFail($sellerId), 'seller')
            ->get(route('vendor.business-settings.withdraw.index'));
    }

    private function seller(): array
    {
        return $this->seedApiSeller(['auth_token' => 'walletadjustseller'.str_pad((string) ++self::$tokenBatch, 20, '0', STR_PAD_LEFT)]);
    }

    private function wallet(float $totalEarning, float $commissionDue, ?int $sellerId = null): int
    {
        $sellerId ??= (int) $this->seller()['id'];

        DB::table('seller_wallets')->updateOrInsert(['seller_id' => $sellerId], [
            'total_earning' => $totalEarning, 'withdrawn' => 0, 'commission_given' => 0, 'commission_due' => $commissionDue, 'pending_withdraw' => 0,
            'delivery_charge_earned' => 0, 'collected_cash' => $commissionDue, 'total_tax_collected' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->delete();

        return $sellerId;
    }
}

class FakeAuctionSettler extends NullAuctionCommissionDueSettler
{
    public int $sellerId = 0;

    public float $balance = 0.0;

    public float $due = 0.0;

    public bool $wasAdjusted = false;

    public bool $isPendingDueRequest = false;

    public function getDue(int $sellerId): float
    {
        return $this->due;
    }

    public function hasPendingDueRequest(int $sellerId): bool
    {
        return $this->isPendingDueRequest;
    }

    public function getAuctionBalance(int $sellerId): float
    {
        return $this->balance;
    }

    public function adjustAuctionBalance(int $sellerId): array
    {
        $this->wasAdjusted = true;
        $deducted = min($this->balance, $this->due);
        $moved = $this->balance - $deducted;
        $this->due -= $deducted;
        $this->balance = 0.0;
        DB::table('seller_wallets')->where('seller_id', $sellerId)->increment('total_earning', $moved);

        return ['outcome' => self::OUTCOME_OK, 'commission_deducted' => $deducted, 'moved_to_withdrawable' => $moved];
    }

    public function payFromWithdrawableBalance(int $sellerId): array
    {
        $paid = $this->due;
        DB::table('seller_wallets')->where('seller_id', $sellerId)->decrement('total_earning', $paid);
        $this->due = 0.0;

        return ['outcome' => self::OUTCOME_OK, 'amount' => $paid];
    }
}
