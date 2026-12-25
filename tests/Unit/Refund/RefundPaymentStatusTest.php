<?php

namespace Tests\Unit\Refund;

use App\Models\RefundRequest;
use App\Services\New\RefundRequestService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RefundPaymentStatusTest extends TestCase
{
    public static function paymentMethods(): array
    {
        return [
            'paid by cash' => ['cash', RefundRequestService::PAYMENT_STATUS_PAID],
            'paid to the customer wallet' => ['customer_wallet', RefundRequestService::PAYMENT_STATUS_PAID],
            'no method chosen' => [null, RefundRequestService::PAYMENT_STATUS_UNPAID],
            'empty method' => ['', RefundRequestService::PAYMENT_STATUS_UNPAID],
        ];
    }

    #[DataProvider('paymentMethods')]
    public function test_a_refund_is_paid_only_when_a_payment_method_was_chosen(?string $paymentMethod, string $expected): void
    {
        $service = new RefundRequestService(refundRequest: new RefundRequest);

        $this->assertSame($expected, $service->getRefundPaymentStatus(paymentMethod: $paymentMethod));
    }
}
