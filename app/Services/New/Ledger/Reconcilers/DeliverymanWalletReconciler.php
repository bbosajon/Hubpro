<?php

namespace App\Services\New\Ledger\Reconcilers;

use Alimrun\Ledger\Contracts\Reconciler;
use Alimrun\Ledger\Enums\NormalSide;
use Alimrun\Ledger\Support\Expectation;
use App\Enums\LedgerAccount;
use App\Services\New\DeliverymanWalletService;
use App\Services\New\Ledger\LedgerReportService;

class DeliverymanWalletReconciler implements Reconciler
{
    public function __construct(
        private readonly DeliverymanWalletService $deliverymanWalletService,
        private readonly LedgerReportService $ledgerReportService,
    ) {}

    public function name(): string
    {
        return 'deliveryman_wallets';
    }

    public function expectations(): iterable
    {
        $walletOwners = [];

        foreach ($this->deliverymanWalletService->getList(dataLimit: 'all') as $wallet) {
            $walletOwners[] = (string) $wallet->delivery_man_id;
            $deliveryMan = [LedgerAccount::PARTY_DELIVERY_MAN, $wallet->delivery_man_id];

            yield new Expectation(accounts: LedgerAccount::CASH_HELD_BY_DELIVERY_MEN, party: $deliveryMan, expected: (string) $wallet->cash_in_hand, subject: 'cash_in_hand', side: NormalSide::Debit);
            yield new Expectation(accounts: LedgerAccount::DELIVERY_MAN_PAYOUTS_IN_PROCESS, party: $deliveryMan, expected: (string) $wallet->pending_withdraw, subject: 'pending_withdraw', side: NormalSide::Credit);
            yield new Expectation(accounts: [LedgerAccount::PAYABLE_TO_DELIVERY_MEN, LedgerAccount::DELIVERY_MAN_PAYOUTS_IN_PROCESS], party: $deliveryMan, expected: (string) ((float) $wallet->current_balance), subject: 'current_balance', side: NormalSide::Credit);
        }

        foreach ($this->ledgerReportService->getPartyIdsWithEntries(accountCode: LedgerAccount::CASH_HELD_BY_DELIVERY_MEN, partyType: LedgerAccount::PARTY_DELIVERY_MAN) as $deliveryManId) {
            if (! in_array($deliveryManId, $walletOwners, true)) {
                yield new Expectation(accounts: LedgerAccount::CASH_HELD_BY_DELIVERY_MEN, party: [LedgerAccount::PARTY_DELIVERY_MAN, $deliveryManId], expected: '0', subject: 'cash_in_hand', side: NormalSide::Debit);
            }
        }
    }
}
