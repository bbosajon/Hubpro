<?php

namespace App\Services\New\Analytics;

use App\Services\New\Ledger\LedgerJournalFigureService;
use App\Services\New\Ledger\LedgerReportService;
use Carbon\CarbonInterface;

class VendorEarningBuilder
{
    private ?bool $isJournalFiguresCaughtUp = null;

    public function __construct(
        private readonly LedgerJournalFigureService $ledgerJournalFigureService,
        private readonly LedgerReportService $ledgerReportService,
        private readonly OrderTransactionAnalyticsService $orderTransactionAnalyticsService,
    ) {}

    public function getVendorEarningTotal(CarbonInterface $from, CarbonInterface $to, ?string $businessModule, bool $isLedger): float
    {
        if (! $isLedger) {
            return $this->orderTransactionAnalyticsService->getSettledVendorEarningTotals(from: $from, to: $to, businessModule: $businessModule)['total'];
        }

        return $this->usesJournalFigures()
            ? $this->ledgerJournalFigureService->getVendorEarningSummary(from: $from, to: $to, businessModule: $businessModule)['total']
            : $this->ledgerReportService->getVendorEarningTotals(from: $from, to: $to, businessModule: $businessModule)['total'];
    }

    public function usesJournalFigures(): bool
    {
        return $this->isJournalFiguresCaughtUp ??= $this->ledgerJournalFigureService->isCaughtUp();
    }
}
