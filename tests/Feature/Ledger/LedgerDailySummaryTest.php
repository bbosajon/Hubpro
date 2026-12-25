<?php

namespace Tests\Feature\Ledger;

use Alimrun\Ledger\Events\JournalPosted;
use Alimrun\Ledger\Models\Journal;
use App\Enums\AnalyticsPeriod;
use App\Enums\LedgerAccount;
use App\Listeners\LedgerDailySummaryRefreshListener;
use App\Models\LedgerDailySummary;
use App\Services\New\Ledger\LedgerDailySummaryService;
use App\Services\New\Ledger\LedgerReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LedgerDailySummaryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_summary_figures_equal_the_live_ledger_figures(): void
    {
        $firstDay = $this->requireFixture(app(LedgerDailySummaryService::class)->getFirstSourceDay(), 'ledger entries');
        $summary = app(LedgerDailySummaryService::class);
        $live = app(LedgerReportService::class);
        $summary->refreshPeriod(fromDay: $firstDay, untilDay: Carbon::today()->format('Y-m-d'));
        $accountCodes = array_values(array_filter((new ReflectionClass(LedgerAccount::class))->getConstants(), 'is_string'));
        $periods = [
            [Carbon::parse($firstDay), Carbon::now()->endOfDay()],
            [Carbon::parse($firstDay)->addHours(13)->addMinutes(20), Carbon::today()->subDay()->setTime(8, 15, 30)],
            [Carbon::today()->subDays(29), Carbon::now()->endOfDay()],
        ];

        foreach ($periods as [$from, $to]) {
            foreach ([null, 'retail'] as $module) {
                $this->assertEqualsWithDelta($live->getAccountTotals(from: $from, to: $to, businessModule: $module), $summary->getAccountTotals(from: $from, to: $to, businessModule: $module), 0.000001);
                $this->assertEqualsWithDelta($live->getNetCreditsByAccountAndTag(from: $from, to: $to, accountCodes: $accountCodes, businessModule: $module), $summary->getNetCreditsByAccountAndTag(from: $from, to: $to, accountCodes: $accountCodes, businessModule: $module), 0.000001);

                foreach ([AnalyticsPeriod::INTERVAL_DAILY, AnalyticsPeriod::INTERVAL_WEEKLY, AnalyticsPeriod::INTERVAL_MONTHLY] as $interval) {
                    $liveTrend = $live->getIncomeTrend(from: $from, to: $to, interval: $interval, businessModule: $module);
                    $summaryTrend = $summary->getIncomeTrend(from: $from, to: $to, interval: $interval, businessModule: $module);
                    ksort($liveTrend);
                    ksort($summaryTrend);

                    $this->assertEqualsWithDelta($liveTrend, $summaryTrend, 0.000001);
                }
            }
        }
    }

    public function test_a_journal_posted_on_a_past_day_forgets_that_day_and_the_next_read_rebuilds_it(): void
    {
        $firstDay = $this->requireFixture(app(LedgerDailySummaryService::class)->getFirstSourceDay(), 'ledger entries');
        $summary = app(LedgerDailySummaryService::class);
        $summary->refreshPeriod(fromDay: $firstDay, untilDay: Carbon::parse($firstDay)->addDay()->format('Y-m-d'));
        $this->assertTrue(LedgerDailySummary::query()->whereDate('summary_date', $firstDay)->exists());

        $journal = (new Journal)->forceFill(['occurred_at' => Carbon::parse($firstDay)->setTime(10, 0)]);
        app(LedgerDailySummaryRefreshListener::class)->handle(new JournalPosted($journal));

        $this->assertFalse(LedgerDailySummary::query()->whereDate('summary_date', $firstDay)->exists());

        $summary->getAccountTotals(from: Carbon::parse($firstDay), to: Carbon::parse($firstDay)->endOfDay());

        $this->assertTrue(LedgerDailySummary::query()->whereDate('summary_date', $firstDay)->exists());
    }

    public function test_forgetting_days_before_the_summary_table_exists_does_nothing(): void
    {
        $summary = new LedgerDailySummaryService((new LedgerDailySummary)->setTable('ledger_daily_summaries_not_migrated'));

        $this->assertSame(0, $summary->forgetDays(days: [Carbon::today()->subDays(3)->format('Y-m-d')]));
    }

    public function test_a_journal_posted_today_leaves_the_summary_alone(): void
    {
        $yesterday = Carbon::yesterday()->format('Y-m-d');
        $summary = app(LedgerDailySummaryService::class);
        $summary->refreshPeriod(fromDay: $yesterday, untilDay: Carbon::today()->format('Y-m-d'));
        $rowsBefore = DB::table('ledger_daily_summaries')->count();

        app(LedgerDailySummaryRefreshListener::class)->handle(new JournalPosted((new Journal)->forceFill(['occurred_at' => Carbon::now()])));

        $this->assertSame($rowsBefore, DB::table('ledger_daily_summaries')->count());
    }
}
