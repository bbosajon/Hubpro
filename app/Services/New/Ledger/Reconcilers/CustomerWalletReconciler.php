<?php

namespace App\Services\New\Ledger\Reconcilers;

use Alimrun\Ledger\Contracts\Reconciler;
use Alimrun\Ledger\Enums\NormalSide;
use Alimrun\Ledger\Support\Expectation;
use App\Enums\LedgerAccount;
use App\Services\New\CustomerService;

class CustomerWalletReconciler implements Reconciler
{
    public function __construct(private readonly CustomerService $customerService) {}

    public function name(): string
    {
        return 'customer_wallets';
    }

    public function expectations(): iterable
    {
        foreach ($this->customerService->getList(dataLimit: 'all') as $customer) {
            if ((float) $customer->wallet_balance === 0.0) {
                continue;
            }

            yield new Expectation(accounts: LedgerAccount::CUSTOMER_WALLET, party: [LedgerAccount::PARTY_CUSTOMER, (string) $customer->id], expected: (string) $customer->wallet_balance, subject: 'wallet_balance', side: NormalSide::Credit);
        }
    }
}
