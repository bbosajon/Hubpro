<?php

namespace App\Console\Commands;

use Alimrun\Ledger\Support\Amount;
use App\Enums\LedgerAccount;
use App\Services\New\CustomerService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\Ledger\LedgerReportService;
use Brick\Math\RoundingMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SetupLedger extends Command
{
    protected $signature = 'ledger:setup';

    protected $description = 'Bring the ledger in line with existing data: post customer opening balances, align wallet differences and verify the books';

    private const POINT_VALUE_SCALE = 6;

    public function __construct(
        private readonly LedgerPostingService $ledgerPostingService,
        private readonly LedgerReportService $ledgerReportService,
        private readonly CustomerService $customerService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $openingBalances = $this->postOpeningBalances();
        $alignedDifferences = $this->alignDifferences();
        $openDifferences = count($this->ledgerReportService->getOpenReconciliationIssues());
        $problems = $this->ledgerPostingService->verifyBooks();

        $this->table(['Step', 'Count'], [
            ['Opening balances posted', $openingBalances],
            ['Wallet differences aligned', $alignedDifferences],
            ['Wallet differences still open', $openDifferences],
            ['Problems found by the books check', count($problems)],
        ]);

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }

    private function postOpeningBalances(): int
    {
        $exchangeRate = Amount::of((string) (getWebConfig(name: 'loyalty_point_exchange_rate') ?? 0));
        $posted = 0;

        foreach ($this->customerService->getStoredBalancesForLedger() as $customerId => $balances) {
            $party = [LedgerAccount::PARTY_CUSTOMER, $customerId];
            $storedAmounts = [
                LedgerAccount::CUSTOMER_WALLET => Amount::of((string) $balances['wallet']),
                LedgerAccount::LOYALTY_POINTS_OWED => $exchangeRate->isPositive()
                    ? Amount::of((string) $balances['loyalty'])->dividedBy($exchangeRate, self::POINT_VALUE_SCALE, RoundingMode::HALF_UP)
                    : Amount::zero(),
            ];

            foreach ($storedAmounts as $accountCode => $storedAmount) {
                $gap = $storedAmount->minus($this->ledgerPostingService->getPartyBalance(accountCode: $accountCode, party: $party));
                $result = $this->ledgerPostingService->postOpeningBalance(accountCode: $accountCode, amount: $gap, party: $party, asOf: $balances['joined_at']);
                $posted += $result === LedgerPostingService::RESULT_POSTED ? 1 : 0;
            }
        }

        return $posted;
    }

    private function alignDifferences(): int
    {
        $aligned = 0;
        $this->ledgerPostingService->runReconciliation();

        foreach ([true, false] as $isSingleAccountPass) {
            DB::transaction(function () use ($isSingleAccountPass, &$aligned): void {
                foreach ($this->ledgerReportService->getOpenReconciliationIssues() as $issue) {
                    if ($this->ledgerPostingService->isSingleAccountIssue(issue: $issue) === $isSingleAccountPass
                        && $this->ledgerPostingService->postReconciliationAlignment(issue: $issue) === LedgerPostingService::RESULT_POSTED) {
                        $aligned++;
                    }
                }
            });

            $this->ledgerPostingService->runReconciliation();
        }

        return $aligned;
    }
}
