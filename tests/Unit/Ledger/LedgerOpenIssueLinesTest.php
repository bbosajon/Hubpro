<?php

namespace Tests\Unit\Ledger;

use Alimrun\Ledger\Models\Journal;
use Alimrun\Ledger\Support\Amount;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Services\New\Ledger\LedgerPostingService;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

class LedgerOpenIssueLinesTest extends TestCase
{
    public function test_a_cancelled_paid_order_is_owed_back_to_the_customer(): void
    {
        $lines = $this->service()->buildOrderCancelledPaidLines(amount: '485', customerParty: [LedgerAccount::PARTY_CUSTOMER, '5']);

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('-485')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS)));
        $this->assertSame(0, Amount::of('485')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_earned_points_book_their_value_as_owed_to_the_customer_without_an_expense(): void
    {
        $built = $this->service()->buildLoyaltyPointLines(pointRow: $this->pointRow(type: 'order_place', credit: '58', debit: '0'));

        $this->assertSame(LedgerEvent::LOYALTY_EARNED, $built['event']);
        $this->assertBalanced(lines: $built['lines']);
        $this->assertSame(0, Amount::of('5.8')->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::LOYALTY_POINTS_OWED)));
        $this->assertSame(0, Amount::of('-5.8')->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::LOYALTY_POINT_CONVERSIONS)));
    }

    public function test_points_taken_back_on_a_refund_reverse_the_earning(): void
    {
        $built = $this->service()->buildLoyaltyPointLines(pointRow: $this->pointRow(type: 'refund_order', credit: '0', debit: '62'));

        $this->assertSame(LedgerEvent::LOYALTY_REVERSED, $built['event']);
        $this->assertBalanced(lines: $built['lines']);
        $this->assertSame(0, Amount::of('-6.2')->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::LOYALTY_POINTS_OWED)));
        $this->assertSame(0, Amount::of('6.2')->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $built['lines'], account: LedgerAccount::LOYALTY_POINT_CONVERSIONS)));
    }

    public function test_points_converted_to_wallet_post_nothing_from_the_point_row(): void
    {
        $this->assertNull($this->service()->buildLoyaltyPointLines(pointRow: $this->pointRow(type: 'point_to_wallet', credit: '0', debit: '100')));
    }

    public function test_no_points_are_valued_without_an_exchange_rate(): void
    {
        $this->assertNull($this->service()->buildLoyaltyPointLines(pointRow: [...$this->pointRow(type: 'order_place', credit: '58', debit: '0'), 'exchange_rate' => '0']));
    }

    public function test_a_returned_order_reverses_the_sale_and_owes_the_customer(): void
    {
        $lines = $this->service()->buildOrderReturnedLines(deliveredEntries: [
            ['line_no' => 1, 'account' => LedgerAccount::CASH_ON_HAND, 'debit' => '17.7', 'credit' => '0', 'party' => null, 'tag' => 'order_amount', 'reference' => null],
            ['line_no' => 2, 'account' => LedgerAccount::PAYABLE_TO_VENDORS, 'debit' => '0', 'credit' => '6', 'party' => [LedgerAccount::PARTY_SELLER, '7'], 'tag' => 'goods', 'reference' => ['order_detail', 1]],
            ['line_no' => 3, 'account' => LedgerAccount::PAYABLE_TO_VENDORS, 'debit' => '0.9', 'credit' => '0', 'party' => [LedgerAccount::PARTY_SELLER, '7'], 'tag' => 'commission', 'reference' => null],
            ['line_no' => 4, 'account' => LedgerAccount::COMMISSION_REVENUE, 'debit' => '0', 'credit' => '0.9', 'party' => null, 'tag' => 'commission', 'reference' => null],
            ['line_no' => 5, 'account' => LedgerAccount::PAYABLE_TO_VENDORS, 'debit' => '0', 'credit' => '1.7', 'party' => [LedgerAccount::PARTY_SELLER, '7'], 'tag' => 'tax', 'reference' => null],
            ['line_no' => 6, 'account' => LedgerAccount::SHIPPING_REVENUE, 'debit' => '0', 'credit' => '10', 'party' => null, 'tag' => 'shipping', 'reference' => null],
        ], customerParty: [LedgerAccount::PARTY_CUSTOMER, '5']);

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('17.7')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::REFUNDS_PAYABLE)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::CASH_ON_HAND)));
        $this->assertSame(0, Amount::of('-6.8')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PAYABLE_TO_VENDORS)));
        $this->assertSame(0, Amount::of('-0.9')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::COMMISSION_REVENUE)));
        $this->assertSame(0, Amount::of('-10')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::SHIPPING_REVENUE)));
    }

    public function test_an_approved_refund_is_booked_as_owed_to_the_customer(): void
    {
        $lines = $this->service()->buildRefundLines(refund: ['id' => 1, 'seller_is' => 'seller', 'seller_id' => 7, 'amount' => '6.9', 'tax' => '0.9', 'customer_party' => [LedgerAccount::PARTY_CUSTOMER, '5'], 'to_wallet' => false]);

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('-6.9')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PAYABLE_TO_VENDORS)));
        $this->assertSame(0, Amount::of('6.9')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::REFUNDS_PAYABLE)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::CUSTOMER_WALLET)));
    }

    public function test_an_auction_commission_paid_from_the_vendor_wallet_lowers_what_the_vendor_is_owed(): void
    {
        $lines = $this->service()->buildAuctionCommissionFromVendorWalletLines(amount: '25.50', sellerId: 7);

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('-25.50')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PAYABLE_TO_VENDORS)));
        $this->assertSame(0, Amount::of('25.50')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::AUCTION_COMMISSION_REVENUE)));
        $this->assertSame([LedgerAccount::PARTY_SELLER, 7], $lines[0]['party']);
    }

    private function service(): LedgerPostingService
    {
        return new LedgerPostingService(journal: new Journal);
    }

    private function pointRow(string $type, string $credit, string $debit): array
    {
        return ['id' => 1, 'user_id' => 2, 'transaction_type' => $type, 'credit' => $credit, 'debit' => $debit, 'exchange_rate' => '10'];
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
            if ($line['account'] === $account) {
                $net = $net->plus($line['side'] === 'credit' ? Amount::of($line['amount']) : Amount::of($line['amount'])->negated());
            }
        }

        return $net;
    }
}
