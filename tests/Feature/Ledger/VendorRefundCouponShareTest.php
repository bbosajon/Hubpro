<?php

namespace Tests\Feature\Ledger;

use Alimrun\Ledger\Enums\NormalSide;
use Alimrun\Ledger\Facades\Ledger;
use Alimrun\Ledger\Support\Amount;
use Alimrun\Ledger\Support\Ref;
use App\Enums\LedgerAccount;
use App\Observers\Ledger\RefundRequestLedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\Ledger\Reconcilers\SellerWalletReconciler;
use App\Services\New\RefundRequestService;
use App\Services\New\VendorWalletService;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorRefundCouponShareTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 990191;

    private const ORDER_ID = 990191;

    private array $lineIds = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasTable('ledger_journals') || ! Schema::hasColumn('refund_requests', 'platform_coupon_share')) {
            $this->markTestSkipped('The test database has no ledger tables or refund_requests.platform_coupon_share column yet.');
        }

        config(['ledger.live_posting' => false, 'ledger.enabled' => true]);
    }

    public function test_approving_a_platform_coupon_refund_stores_the_coupon_share_and_charges_it_to_the_vendor(): void
    {
        $this->createVendorCouponOrder(couponBearer: 'inhouse');
        $refundRequestService = app(RefundRequestService::class);

        $refund = $refundRequestService->update(id: $this->refundRequest(lineIndex: 0, amount: 90), data: ['status' => RefundRequestService::STATUS_APPROVED]);

        $this->assertSame(10.0, (float) $refund->platform_coupon_share);
        $this->assertSame(100.0, $refundRequestService->getVendorRefundCharge(refund: $refund));
        $this->assertEqualsWithDelta(100.0, (float) $refundRequestService->getApprovedUnpaidVendorRefundsBySeller()[self::SELLER_ID], 0.001);
    }

    public function test_a_reduced_refund_charges_the_same_part_of_the_coupon_share(): void
    {
        $this->createVendorCouponOrder(couponBearer: 'inhouse');

        $refund = app(RefundRequestService::class)->update(id: $this->refundRequest(lineIndex: 1, amount: 135), data: ['status' => RefundRequestService::STATUS_APPROVED]);

        $this->assertSame(15.0, (float) $refund->platform_coupon_share);
        $this->assertSame(150.0, app(RefundRequestService::class)->getVendorRefundCharge(refund: $refund));
    }

    public function test_a_coupon_the_vendor_paid_for_is_not_charged_again(): void
    {
        $this->createVendorCouponOrder(couponBearer: 'seller');

        $refund = app(RefundRequestService::class)->update(id: $this->refundRequest(lineIndex: 0, amount: 90), data: ['status' => RefundRequestService::STATUS_APPROVED]);

        $this->assertSame(0.0, (float) $refund->platform_coupon_share);
        $this->assertSame(90.0, app(RefundRequestService::class)->getVendorRefundCharge(refund: $refund));
    }

    public function test_the_ledger_takes_the_coupon_share_from_the_vendor_and_returns_it_to_platform_coupon_costs(): void
    {
        $this->createVendorCouponOrder(couponBearer: 'inhouse');
        $this->postDelivered(couponBearer: 'inhouse');

        $refundId = $this->approveAndPost(lineIndex: 0, amount: 90);

        $this->assertSame(0, Amount::of('300')->compareTo($this->vendorPayable()));
        $this->assertSame(0, Amount::of('-30')->compareTo($this->orderAccountNet(account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS, refundIds: [$refundId])));
        $this->assertSame(0, Amount::of('90')->compareTo($this->orderAccountNet(account: LedgerAccount::REFUNDS_PAYABLE, refundIds: [$refundId])));
    }

    public function test_the_vendor_wallet_and_the_ledger_agree_after_approval_and_after_payout(): void
    {
        $this->createVendorCouponOrder(couponBearer: 'inhouse');
        $this->postDelivered(couponBearer: 'inhouse');
        $refundId = $this->approveAndPost(lineIndex: 0, amount: 90);

        $this->assertSame(0, Amount::of($this->expectedTotalEarning())->compareTo($this->vendorPayable()));

        $refundRequestService = app(RefundRequestService::class);
        $refund = $refundRequestService->update(id: $refundId, data: ['status' => RefundRequestService::STATUS_REFUNDED]);
        app(VendorWalletService::class)->decrementTotalEarning(sellerId: self::SELLER_ID, amount: $refundRequestService->getVendorRefundCharge(refund: $refund));

        $this->assertSame(300.0, (float) DB::table('seller_wallets')->where('seller_id', self::SELLER_ID)->value('total_earning'));
        $this->assertSame(0, Amount::of($this->expectedTotalEarning())->compareTo($this->vendorPayable()));
    }

    private function createVendorCouponOrder(string $couponBearer): void
    {
        DB::table('seller_wallets')->insert([
            'seller_id' => self::SELLER_ID, 'total_earning' => 400, 'withdrawn' => 0, 'commission_given' => 0, 'pending_withdraw' => 0,
            'delivery_charge_earned' => 0, 'collected_cash' => 0, 'total_tax_collected' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->insert([
            'id' => self::ORDER_ID, 'customer_id' => 1, 'is_guest' => 0, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller', 'order_amount' => 360,
            'admin_commission' => 0, 'discount_amount' => 40, 'discount_type' => 'coupon_discount', 'coupon_code' => 'QA40', 'coupon_discount_bearer' => $couponBearer,
            'refer_and_earn_discount' => 0, 'business_module' => 'retail', 'order_status' => 'delivered', 'payment_status' => 'paid',
            'payment_method' => 'digital_payment', 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([[1, 100], [2, 300]] as [$productId, $price]) {
            $this->lineIds[] = (int) DB::table('order_details')->insertGetId(['order_id' => self::ORDER_ID, 'product_id' => $productId, 'seller_id' => self::SELLER_ID, 'qty' => 1, 'price' => $price, 'tax' => 0, 'discount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function postDelivered(string $couponBearer): void
    {
        $result = app(LedgerPostingService::class)->postOrderDelivered(order: [
            'id' => self::ORDER_ID, 'seller_is' => 'seller', 'seller_id' => self::SELLER_ID, 'business_module' => 'retail', 'payment_method' => 'digital_payment',
            'order_amount' => '360', 'delivered_at' => now()->toDateTimeString(),
            'goods_lines' => [['amount' => '100', 'reference' => ['order_detail', $this->lineIds[0]]], ['amount' => '300', 'reference' => ['order_detail', $this->lineIds[1]]]],
            'coupon_amount' => '40', 'coupon_bearer' => $couponBearer, 'coupon_is_free_delivery' => false, 'referral_bearer' => 'admin',
            'commission' => '0', 'tax' => '0', 'owner_discount' => '0', 'shipping_cost' => '0', 'is_shipping_free' => false, 'extra_discount' => '0',
            'free_delivery_bearer' => 'admin', 'shipping_responsibility' => 'inhouse_shipping', 'referral_discount' => '0',
            'collector_account' => LedgerAccount::PAYMENT_GATEWAY_CLEARING, 'collector_party' => null,
        ]);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
    }

    private function refundRequest(int $lineIndex, float $amount): int
    {
        return (int) DB::table('refund_requests')->insertGetId([
            'order_details_id' => $this->lineIds[$lineIndex], 'customer_id' => 1, 'status' => 'pending', 'amount' => $amount,
            'product_id' => $lineIndex + 1, 'order_id' => self::ORDER_ID, 'refund_reason' => 'Damaged', 'payment_method' => 'cash',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function approveAndPost(int $lineIndex, float $amount): int
    {
        $refundId = $this->refundRequest(lineIndex: $lineIndex, amount: $amount);
        app(RefundRequestService::class)->update(id: $refundId, data: ['status' => RefundRequestService::STATUS_APPROVED]);
        $entries = app(RefundRequestLedgerObserver::class)->recordRefundApproval(refund: app(RefundRequestService::class)->findForLedger(id: $refundId), origin: LedgerPostingService::ORIGIN_LIVE);

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $entries[0]['result'] ?? null, json_encode($entries));

        return $refundId;
    }

    private function vendorPayable(): BigDecimal
    {
        return Amount::of(Ledger::balance([LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::CASH_HELD_BY_VENDORS], Ref::from([LedgerAccount::PARTY_SELLER, self::SELLER_ID]), side: NormalSide::Credit));
    }

    private function expectedTotalEarning(): string
    {
        foreach (app(SellerWalletReconciler::class)->expectations() as $expectation) {
            if ($expectation->subject === 'total_earning' && (string) $expectation->party[1] === (string) self::SELLER_ID) {
                return (string) $expectation->expected;
            }
        }

        $this->fail('No total_earning expectation for the test seller.');
    }

    private function orderAccountNet(string $account, array $refundIds): BigDecimal
    {
        $row = DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_accounts.code', $account)
            ->where(fn ($journals) => $journals
                ->where(fn ($order) => $order->where('ledger_journals.source_type', 'order')->where('ledger_journals.source_id', (string) self::ORDER_ID))
                ->orWhere(fn ($refund) => $refund->where('ledger_journals.source_type', 'refund')->whereIn('ledger_journals.source_id', array_map('strval', $refundIds))))
            ->selectRaw('COALESCE(SUM(ledger_entries.credit), 0) AS credit, COALESCE(SUM(ledger_entries.debit), 0) AS debit')
            ->first();

        return Amount::of($row->credit)->minus(Amount::of($row->debit));
    }
}
