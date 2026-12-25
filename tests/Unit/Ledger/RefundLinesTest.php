<?php

namespace Tests\Unit\Ledger;

use Alimrun\Ledger\Models\Journal;
use Alimrun\Ledger\Support\Amount;
use App\Enums\LedgerAccount;
use App\Services\New\Ledger\LedgerPostingService;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

class RefundLinesTest extends TestCase
{
    public function test_inhouse_refund_takes_its_tax_off_tax_payable(): void
    {
        $lines = $this->service()->buildRefundLines(refund: $this->refund(sellerIs: 'admin', amount: '1425', tax: '75', toWallet: false));

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('-1350')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::of('-75')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::TAX_PAYABLE)));
        $this->assertSame(0, Amount::of('1425')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_tax_share_never_exceeds_the_refund_amount(): void
    {
        $lines = $this->service()->buildRefundLines(refund: $this->refund(sellerIs: 'admin', amount: '20', tax: '75', toWallet: true));

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('-20')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::TAX_PAYABLE)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::INHOUSE_SALES)));
        $this->assertSame(0, Amount::of('20')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::CUSTOMER_WALLET)));
    }

    public function test_vendor_refund_is_borne_in_full_by_the_vendor(): void
    {
        $lines = $this->service()->buildRefundLines(refund: $this->refund(sellerIs: 'seller', amount: '6.9', tax: '0.9', toWallet: true));

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('-6.9')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PAYABLE_TO_VENDORS)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::TAX_PAYABLE)));
        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::COMMISSION_REVENUE)));
    }

    public function test_vendor_refund_charges_the_vendor_net_and_takes_the_commission_back(): void
    {
        $lines = $this->service()->buildRefundLines(refund: ['admin_commission_share' => '30'] + $this->refund(sellerIs: 'seller', amount: '330', tax: '0', toWallet: false));

        $this->assertBalanced(lines: $lines);
        $this->assertSame(0, Amount::of('-300')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::PAYABLE_TO_VENDORS)));
        $this->assertSame(0, Amount::of('-30')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::COMMISSION_REVENUE)));
        $this->assertSame(0, Amount::of('330')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::REFUNDS_PAYABLE)));
    }

    public function test_inhouse_refund_ignores_a_commission_share(): void
    {
        $lines = $this->service()->buildRefundLines(refund: ['admin_commission_share' => '30'] + $this->refund(sellerIs: 'admin', amount: '1425', tax: '75', toWallet: false));

        $this->assertSame(0, Amount::zero()->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::COMMISSION_REVENUE)));
        $this->assertSame(0, Amount::of('-1350')->compareTo($this->accountNet(lines: $lines, account: LedgerAccount::INHOUSE_SALES)));
    }

    private function service(): LedgerPostingService
    {
        return new LedgerPostingService(journal: new Journal);
    }

    private function refund(string $sellerIs, string $amount, string $tax, bool $toWallet): array
    {
        return [
            'id' => 1,
            'seller_is' => $sellerIs,
            'seller_id' => 7,
            'amount' => $amount,
            'tax' => $tax,
            'customer_party' => [LedgerAccount::PARTY_CUSTOMER, '5'],
            'to_wallet' => $toWallet,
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
            if ($line['account'] === $account) {
                $net = $net->plus($line['side'] === 'credit' ? Amount::of($line['amount']) : Amount::of($line['amount'])->negated());
            }
        }

        return $net;
    }
}
