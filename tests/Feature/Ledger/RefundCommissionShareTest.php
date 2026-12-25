<?php

namespace Tests\Feature\Ledger;

use App\Services\New\RefundRequestService;
use App\Services\New\VendorWalletService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RefundCommissionShareTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SELLER_ID = 990071;

    private const ORDER_ID = 990071;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! Schema::hasColumn('refund_requests', 'admin_commission_share')) {
            $this->markTestSkipped('The test database has no refund_requests.admin_commission_share column yet.');
        }

        config(['ledger.live_posting' => false]);
    }

    public function test_approving_stores_the_commission_share_and_the_vendor_is_charged_net(): void
    {
        $refundId = $this->vendorRefund(amount: 330);
        $refundRequestService = app(RefundRequestService::class);

        $refund = $refundRequestService->update(id: $refundId, data: ['status' => RefundRequestService::STATUS_APPROVED]);

        $this->assertSame(30.0, (float) $refund->admin_commission_share);
        $this->assertEqualsWithDelta(300.0, (float) $refundRequestService->getApprovedUnpaidVendorRefundsBySeller()[self::SELLER_ID], 0.001);

        app(VendorWalletService::class)->decrementTotalEarning(sellerId: self::SELLER_ID, amount: $refundRequestService->getVendorRefundCharge(refund: $refund));

        $this->assertSame(700.0, (float) DB::table('seller_wallets')->where('seller_id', self::SELLER_ID)->value('total_earning'));
    }

    public function test_a_refund_approved_before_the_share_existed_keeps_its_full_charge(): void
    {
        $refundId = $this->vendorRefund(amount: 330, status: RefundRequestService::STATUS_APPROVED);
        $refundRequestService = app(RefundRequestService::class);

        $refund = $refundRequestService->update(id: $refundId, data: ['status' => RefundRequestService::STATUS_REFUNDED]);

        $this->assertNull($refund->admin_commission_share);
        $this->assertSame(330.0, $refundRequestService->getVendorRefundCharge(refund: $refund));
    }

    private function vendorRefund(float $amount, string $status = 'pending'): int
    {
        DB::table('seller_wallets')->insert([
            'seller_id' => self::SELLER_ID, 'total_earning' => 1000, 'withdrawn' => 0, 'commission_given' => 0, 'pending_withdraw' => 0,
            'delivery_charge_earned' => 0, 'collected_cash' => 0, 'total_tax_collected' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('orders')->insert([
            'id' => self::ORDER_ID, 'customer_id' => 1, 'seller_id' => self::SELLER_ID, 'seller_is' => 'seller', 'order_amount' => 900,
            'admin_commission' => 90, 'order_status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cash_on_delivery',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $refundedLineId = DB::table('order_details')->insertGetId(['order_id' => self::ORDER_ID, 'product_id' => 1, 'seller_id' => self::SELLER_ID, 'qty' => 1, 'price' => 300, 'tax' => 0, 'discount' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_details')->insert(['order_id' => self::ORDER_ID, 'product_id' => 2, 'seller_id' => self::SELLER_ID, 'qty' => 2, 'price' => 300, 'tax' => 0, 'discount' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return (int) DB::table('refund_requests')->insertGetId([
            'order_details_id' => $refundedLineId, 'customer_id' => 1, 'status' => $status, 'amount' => $amount, 'product_id' => 1,
            'order_id' => self::ORDER_ID, 'refund_reason' => 'Damaged', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
