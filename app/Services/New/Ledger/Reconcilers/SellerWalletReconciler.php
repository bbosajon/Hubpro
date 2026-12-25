<?php

namespace App\Services\New\Ledger\Reconcilers;

use Alimrun\Ledger\Contracts\Reconciler;
use Alimrun\Ledger\Enums\NormalSide;
use Alimrun\Ledger\Support\Amount;
use Alimrun\Ledger\Support\Expectation;
use App\Enums\LedgerAccount;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use App\Services\New\VendorWalletService;
use Illuminate\Database\Eloquent\Model;

class SellerWalletReconciler implements Reconciler
{
    public function __construct(
        private readonly VendorWalletService $vendorWalletService,
        private readonly OrderService $orderService,
        private readonly RefundRequestService $refundRequestService,
    ) {}

    public function name(): string
    {
        return 'seller_wallets';
    }

    public function expectations(): iterable
    {
        $cashCommission = $this->orderService->getCashCommissionOwedBySeller();
        $posSales = $this->orderService->getVendorPosSalesBySeller();
        $approvedRefunds = $this->refundRequestService->getApprovedUnpaidVendorRefundsBySeller();

        foreach ($this->vendorWalletService->getList(dataLimit: 'all') as $wallet) {
            yield from $this->walletExpectations(wallet: $wallet, cashCommission: $cashCommission[$wallet->seller_id] ?? '0', posSales: $posSales[$wallet->seller_id] ?? '0', approvedRefunds: $approvedRefunds[$wallet->seller_id] ?? '0');
        }
    }

    private function walletExpectations(Model $wallet, string $cashCommission, string $posSales, string $approvedRefunds): iterable
    {
        $seller = [LedgerAccount::PARTY_SELLER, $wallet->seller_id];

        yield new Expectation(accounts: [LedgerAccount::PAYABLE_TO_VENDORS, LedgerAccount::CASH_HELD_BY_VENDORS], party: $seller, expected: (string) Amount::of($wallet->total_earning)->minus(Amount::of($cashCommission))->minus(Amount::of($approvedRefunds)), subject: 'total_earning', side: NormalSide::Credit);
        yield new Expectation(accounts: LedgerAccount::VENDOR_PAYOUTS_IN_PROCESS, party: $seller, expected: (string) $wallet->pending_withdraw, subject: 'pending_withdraw', side: NormalSide::Credit);
        yield new Expectation(accounts: LedgerAccount::CASH_HELD_BY_VENDORS, party: $seller, expected: (string) Amount::of($wallet->collected_cash)->plus(Amount::of($posSales)), subject: 'collected_cash', side: NormalSide::Debit);
    }
}
