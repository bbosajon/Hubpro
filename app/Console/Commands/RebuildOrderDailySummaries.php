<?php

namespace App\Console\Commands;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\Ledger\LedgerDailySummaryService;
use App\Services\New\OrderDailySummaryService;
use App\Services\New\OrderDiscountDailySummaryService;
use App\Services\New\OrderProductDailySummaryService;
use App\Services\New\OrderTransactionDailySummaryService;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class RebuildOrderDailySummaries extends Command
{
    protected $signature = 'reports:rebuild-daily-summaries
        {--from= : First day to rebuild (Y-m-d), default the first order or transaction day, whichever is earlier, and the first ledger day for ledger entries}
        {--to= : Last day to rebuild (Y-m-d), default yesterday}
        {--days= : Rebuild only the last N days before today}';

    protected $description = 'Recompute the daily order, product sales, product discount, order transaction and ledger summaries the dashboard charts and reports read';

    private const DAY_FORMAT = 'Y-m-d';

    private const MONTHS_PER_STEP = 1;

    public function handle(OrderDailySummaryService $orderDailySummaryService, OrderProductDailySummaryService $orderProductDailySummaryService, OrderDiscountDailySummaryService $orderDiscountDailySummaryService, OrderTransactionDailySummaryService $orderTransactionDailySummaryService, LedgerDailySummaryService $ledgerDailySummaryService): int
    {
        $days = $this->option('days');

        if ($days !== null && (! ctype_digit((string) $days) || (int) $days < 1)) {
            $this->error('Pass --days as a positive whole number.');

            return self::FAILURE;
        }

        if ($days !== null && $this->option('from') !== null) {
            $this->error('Pass either --days or --from, not both.');

            return self::FAILURE;
        }

        try {
            $untilDay = $this->resolveUntilDay();
            $requestedFromDay = $this->resolveRequestedFromDay(days: $days === null ? null : (int) $days);
        } catch (InvalidFormatException) {
            $this->error('Pass --from and --to as real calendar days in Y-m-d.');

            return self::FAILURE;
        }

        $firstSourceDays = array_filter([$orderDailySummaryService->getFirstSourceDay(), $orderTransactionDailySummaryService->getFirstSourceDay()]);
        $orderFromDay = $requestedFromDay ?? ($firstSourceDays === [] ? null : min($firstSourceDays));
        $summaries = [
            'orders' => [$orderDailySummaryService, $orderFromDay],
            'products sold' => [$orderProductDailySummaryService, $orderFromDay],
            'product discounts' => [$orderDiscountDailySummaryService, $orderFromDay],
            'order transactions' => [$orderTransactionDailySummaryService, $orderFromDay],
            'ledger entries' => [$ledgerDailySummaryService, $requestedFromDay ?? $ledgerDailySummaryService->getFirstSourceDay()],
        ];

        foreach ($summaries as $label => [$summaryService, $fromDay]) {
            if ($fromDay === null || $fromDay >= $untilDay) {
                $this->info("Nothing to rebuild for {$label}.");

                continue;
            }

            $writtenRows = $this->rebuildByMonth(summaryService: $summaryService, fromDay: $fromDay, untilDay: $untilDay);
            $this->info("Rebuilt {$label} from {$fromDay} to ".Carbon::parse($untilDay)->subDay()->format(self::DAY_FORMAT).": {$writtenRows} rows.");
        }

        AppCache::forgetGroup(CacheGroup::REPORTS, CacheGroup::VENDOR_REPORTS);

        return self::SUCCESS;
    }

    private function rebuildByMonth(OrderDailySummaryService|OrderProductDailySummaryService|OrderDiscountDailySummaryService|OrderTransactionDailySummaryService|LedgerDailySummaryService $summaryService, string $fromDay, string $untilDay): int
    {
        $stepStart = Carbon::parse($fromDay);
        $end = Carbon::parse($untilDay);
        $bar = $this->output->createProgressBar((int) ceil($stepStart->diffInMonths($end)) + 1);
        $bar->start();
        $writtenRows = 0;

        while ($stepStart->lt($end)) {
            $stepEnd = min($stepStart->copy()->addMonthsNoOverflow(self::MONTHS_PER_STEP), $end);
            $writtenRows += $summaryService->refreshPeriod(fromDay: $stepStart->format(self::DAY_FORMAT), untilDay: $stepEnd->format(self::DAY_FORMAT));
            $stepStart = $stepEnd;
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();

        return $writtenRows;
    }

    private function resolveUntilDay(): string
    {
        $today = Carbon::today();
        $lastDay = $this->parseDay(day: $this->option('to'));
        $untilDay = $lastDay === null ? $today : $lastDay->addDay();

        return min($untilDay, $today)->format(self::DAY_FORMAT);
    }

    private function resolveRequestedFromDay(?int $days): ?string
    {
        if ($days !== null) {
            return Carbon::today()->subDays($days)->format(self::DAY_FORMAT);
        }

        return $this->parseDay(day: $this->option('from'))?->format(self::DAY_FORMAT);
    }

    private function parseDay(?string $day): ?Carbon
    {
        if ($day === null || $day === '') {
            return null;
        }

        $parsedDay = Carbon::createFromFormat('!'.self::DAY_FORMAT, $day);

        if ($parsedDay->format(self::DAY_FORMAT) !== $day) {
            throw new InvalidFormatException('Not a calendar day: '.$day);
        }

        return $parsedDay;
    }
}
