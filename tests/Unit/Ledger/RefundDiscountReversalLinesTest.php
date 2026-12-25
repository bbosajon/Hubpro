<?php

namespace Tests\Unit\Ledger;

use Alimrun\Ledger\Models\Journal;
use Alimrun\Ledger\Support\Amount;
use App\Enums\LedgerAccount;
use App\Enums\LedgerTag;
use App\Services\New\Ledger\LedgerPostingService;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

class RefundDiscountReversalLinesTest extends TestCase
{
    public function test_an_inhouse_refund_reverses_the_coupon_share_at_gross(): void
    {
        $lines = $this->service()->buildRefundLines(refund: $this->refund(amount: '2490.30', couponShare: '9.70', refundable: '2490.30'));

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('-2500')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::of('9.70')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
        $this->assertSame(0, Amount::of('2490.30')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_a_refund_of_part_of_the_line_amount_reverses_the_same_part_of_its_discounts(): void
    {
        $lines = $this->service()->buildRefundLines(refund: $this->refund(amount: '45', couponShare: '10', refundable: '90', referralShare: '4'));

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('5')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
        $this->assertSame(0, Amount::of('2')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::REFERRAL_DISCOUNT)));
        $this->assertSame(0, Amount::of('-52')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::INHOUSE_SALES)));
    }

    public function test_a_free_delivery_coupon_is_reversed_to_the_free_delivery_subsidy(): void
    {
        $refund = $this->refund(amount: '90', couponShare: '10', refundable: '90');
        $refund['discount_bearers'] = ['coupon' => ['account' => LedgerAccount::FREE_DELIVERY_SUBSIDY, 'tag' => LedgerTag::FREE_DELIVERY_COUPON]];

        $lines = $this->service()->buildRefundLines(refund: $refund);

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('10')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::FREE_DELIVERY_SUBSIDY)));
    }

    public function test_a_refund_without_delivered_discounts_keeps_its_old_lines(): void
    {
        $refund = $this->refund(amount: '1425', couponShare: '10', refundable: '1425', tax: '75');
        $refund['discount_bearers'] = [];

        $lines = $this->service()->buildRefundLines(refund: $refund);

        $this->assertCount(3, $lines);
        $this->assertSame(0, Amount::of('-1350')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::INHOUSE_SALES)));
    }

    public function test_a_vendor_refund_is_not_changed_by_platform_discount_bearers(): void
    {
        $refund = ['seller_is' => LedgerPostingService::OWNER_VENDOR, 'admin_commission_share' => '30'] + $this->refund(amount: '330', couponShare: '10', refundable: '330');

        $lines = $this->service()->buildRefundLines(refund: $refund);

        $this->assertCount(3, $lines);
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
        $this->assertSame(0, Amount::of('-300')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PAYABLE_TO_VENDORS)));
    }

    public function test_a_vendor_refund_charges_the_stored_platform_coupon_share_to_the_vendor(): void
    {
        $refund = ['seller_is' => LedgerPostingService::OWNER_VENDOR, 'admin_commission_share' => '30', 'platform_coupon_share' => '10'] + $this->refund(amount: '330', couponShare: '99', refundable: '330');

        $lines = $this->service()->buildRefundLines(refund: $refund);

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('-310')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PAYABLE_TO_VENDORS)));
        $this->assertSame(0, Amount::of('-30')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::COMMISSION_REVENUE)));
        $this->assertSame(0, Amount::of('10')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PLATFORM_COUPON_DISCOUNTS)));
        $this->assertSame(0, Amount::of('330')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_a_vendor_refund_returns_a_free_delivery_coupon_share_to_the_free_delivery_subsidy(): void
    {
        $refund = ['seller_is' => LedgerPostingService::OWNER_VENDOR, 'platform_coupon_share' => '10'] + $this->refund(amount: '90', couponShare: '10', refundable: '90');
        $refund['discount_bearers'] = ['coupon' => ['account' => LedgerAccount::FREE_DELIVERY_SUBSIDY, 'tag' => LedgerTag::FREE_DELIVERY_COUPON]];

        $lines = $this->service()->buildRefundLines(refund: $refund);

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('10')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::FREE_DELIVERY_SUBSIDY)));
        $this->assertSame(0, Amount::of('-100')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PAYABLE_TO_VENDORS)));
    }

    private function service(): LedgerPostingService
    {
        return new LedgerPostingService(journal: new Journal);
    }

    private function refund(string $amount, string $couponShare, string $refundable, string $referralShare = '0', string $tax = '0'): array
    {
        return [
            'id' => 1,
            'order_id' => 1,
            'seller_is' => LedgerPostingService::OWNER_ADMIN,
            'seller_id' => 1,
            'amount' => $amount,
            'tax' => $tax,
            'coupon_share' => $couponShare,
            'referral_share' => $referralShare,
            'refundable_amount' => $refundable,
            'customer_party' => [LedgerAccount::PARTY_CUSTOMER, '5'],
            'to_wallet' => false,
            'discount_bearers' => [
                'coupon' => ['account' => LedgerAccount::PLATFORM_COUPON_DISCOUNTS, 'tag' => LedgerTag::COUPON],
                'referral' => ['account' => LedgerAccount::REFERRAL_DISCOUNT, 'tag' => LedgerTag::REFERRAL],
            ],
        ];
    }

    private function assertBalanced(array $lines): void
    {
        $debit = Amount::zero();
        $credit = Amount::zero();

        foreach ($lines as $line) {
            if ($line['side'] === 'debit') {
                $debit = $debit->plus(Amount::of($line['amount']));
            } else {
                $credit = $credit->plus(Amount::of($line['amount']));
            }
        }

        $this->assertSame(0, $debit->compareTo($credit), 'Debits '.$debit.' differ from credits '.$credit);
    }

    private function accountNet(array $lines, string $account): BigDecimal
    {
        $net = Amount::zero();

        foreach ($lines as $line) {
            if ($line['account'] !== $account) {
                continue;
            }

            $net = $line['side'] === 'debit' ? $net->minus(Amount::of($line['amount'])) : $net->plus(Amount::of($line['amount']));
        }

        return $net;
    }
}
