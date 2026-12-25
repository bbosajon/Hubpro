<?php

namespace Tests\Unit\Refund;

use App\Models\RefundRequest;
use App\Services\New\RefundRequestService;
use PHPUnit\Framework\TestCase;

class RefundCommissionShareTest extends TestCase
{
    public function test_the_share_is_the_line_part_of_the_order_commission(): void
    {
        $share = $this->service()->calculateAdminCommissionShare(orderCommission: 90, lineGoodsAmount: 300, orderGoodsAmount: 900, refundAmount: 330);

        $this->assertSame(30.0, $share);
    }

    public function test_the_share_never_exceeds_the_refund_amount(): void
    {
        $share = $this->service()->calculateAdminCommissionShare(orderCommission: 500, lineGoodsAmount: 900, orderGoodsAmount: 900, refundAmount: 40);

        $this->assertSame(40.0, $share);
    }

    public function test_no_commission_or_no_goods_means_no_share(): void
    {
        $this->assertSame(0.0, $this->service()->calculateAdminCommissionShare(orderCommission: 0, lineGoodsAmount: 300, orderGoodsAmount: 900, refundAmount: 330));
        $this->assertSame(0.0, $this->service()->calculateAdminCommissionShare(orderCommission: 90, lineGoodsAmount: 0, orderGoodsAmount: 0, refundAmount: 330));
    }

    public function test_the_vendor_is_charged_the_refund_less_the_share(): void
    {
        $this->assertSame(300.0, $this->service()->getVendorRefundCharge(refund: $this->refund(amount: 330, share: 30)));
    }

    public function test_a_refund_without_a_share_charges_the_vendor_in_full(): void
    {
        $this->assertSame(330.0, $this->service()->getVendorRefundCharge(refund: $this->refund(amount: 330, share: null)));
    }

    public function test_the_share_is_set_only_when_a_refund_is_first_accepted(): void
    {
        $service = $this->service();

        $this->assertTrue($service->needsAdminCommissionShare(refund: $this->transition(from: 'pending', to: 'approved')));
        $this->assertTrue($service->needsAdminCommissionShare(refund: $this->transition(from: 'pending', to: 'refunded')));
        $this->assertFalse($service->needsAdminCommissionShare(refund: $this->transition(from: 'approved', to: 'refunded')));
        $this->assertFalse($service->needsAdminCommissionShare(refund: $this->transition(from: 'pending', to: 'rejected')));
        $this->assertFalse($service->needsAdminCommissionShare(refund: $this->transition(from: 'pending', to: 'approved', share: 12.5)));
    }

    private function service(): RefundRequestService
    {
        return new RefundRequestService(refundRequest: new RefundRequest);
    }

    private function refund(float $amount, ?float $share): RefundRequest
    {
        return (new RefundRequest)->forceFill(['amount' => $amount, 'admin_commission_share' => $share]);
    }

    private function transition(string $from, string $to, ?float $share = null): RefundRequest
    {
        $refund = (new RefundRequest)->forceFill(['status' => $from, 'admin_commission_share' => $share]);
        $refund->syncOriginal();
        $refund->status = $to;

        return $refund;
    }
}
