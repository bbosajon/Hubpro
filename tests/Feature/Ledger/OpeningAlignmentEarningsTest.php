<?php

namespace Tests\Feature\Ledger;

use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\Ledger\LedgerReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OpeningAlignmentEarningsTest extends TestCase
{
    use DatabaseTransactions;

    private const ALIGNMENT_KEY = 'alignment:upgrade:'.LedgerAccount::INHOUSE_SALES.':platform';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::table('ledger_journals')->where('idempotency_key', self::ALIGNMENT_KEY)->exists()) {
            $this->markTestSkipped('The test database already holds an upgrade alignment for in-house sales.');
        }
    }

    #[Test]
    public function an_upgrade_alignment_on_a_revenue_account_is_posted_as_an_opening_journal(): void
    {
        $this->postInHouseSalesAlignment(difference: -250);

        $this->assertSame(LedgerPostingService::ORIGIN_OPENING, DB::table('ledger_journals')->where('idempotency_key', self::ALIGNMENT_KEY)->value('origin'));
    }

    #[Test]
    public function period_earnings_leave_out_the_upgrade_alignment_while_the_dashboard_balance_keeps_it(): void
    {
        $service = app(LedgerReportService::class);
        $from = Carbon::now()->startOfDay();
        $to = Carbon::now()->endOfDay();
        $totalsBefore = $service->getAccountTotals(from: $from, to: $to);
        $trendBefore = $service->getIncomeTrend(from: $from, to: $to, interval: 'daily');
        $balanceBefore = $service->getAccountBalances(accountCodes: [LedgerAccount::INHOUSE_SALES])[LedgerAccount::INHOUSE_SALES];

        $this->postInHouseSalesAlignment(difference: -250);

        $this->assertEqualsWithDelta(array_sum($totalsBefore['revenue']), array_sum($service->getAccountTotals(from: $from, to: $to)['revenue']), 0.001);
        $this->assertEqualsWithDelta(array_sum(array_column($trendBefore, 'revenue')), array_sum(array_column($service->getIncomeTrend(from: $from, to: $to, interval: 'daily'), 'revenue')), 0.001);
        $this->assertEqualsWithDelta($balanceBefore - 250, $service->getAccountBalances(accountCodes: [LedgerAccount::INHOUSE_SALES])[LedgerAccount::INHOUSE_SALES], 0.001);
    }

    #[Test]
    public function the_admin_earning_list_leaves_out_the_upgrade_alignment(): void
    {
        $this->postInHouseSalesAlignment(difference: -250);

        $journals = app(LedgerReportService::class)->getEarningJournalList(
            from: Carbon::now()->startOfDay(),
            to: Carbon::now()->endOfDay(),
            businessModule: null,
            scope: LedgerReportService::EARNING_SCOPE_ADMIN,
            dataLimit: 1000,
        );

        $this->assertNotContains(LedgerEvent::OPENING_ALIGNMENT, array_map(fn (object $journal): string => $journal->event, $journals->items()));
    }

    private function postInHouseSalesAlignment(float $difference): void
    {
        $result = app(LedgerPostingService::class)->postUpgradeAlignment(
            accountCode: LedgerAccount::INHOUSE_SALES,
            normalSide: 'credit',
            difference: $difference,
            party: null,
            meta: ['reason' => 'test'],
        );

        $this->assertSame(LedgerPostingService::RESULT_POSTED, $result);
    }
}
