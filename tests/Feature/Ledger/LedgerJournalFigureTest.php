<?php

namespace Tests\Feature\Ledger;

use Alimrun\Ledger\Facades\Ledger;
use Alimrun\Ledger\Models\Journal;
use App\Enums\AnalyticsPeriod;
use App\Enums\LedgerEvent;
use App\Models\LedgerJournalFigure;
use App\Services\New\Ledger\LedgerJournalFigureService;
use App\Services\New\Ledger\LedgerReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LedgerJournalFigureTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DELTA = 0.000001;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_journal_figures_equal_the_live_ledger_reports(): void
    {
        $this->requireFixture(Journal::query()->value('id'), 'ledger journals');
        $figures = app(LedgerJournalFigureService::class);
        $live = app(LedgerReportService::class);
        $figures->syncNewJournals();
        $figures->syncMissingJournals();
        $this->assertTrue($figures->isCaughtUp());
        $firstDay = Carbon::parse((string) Journal::query()->min('occurred_at'))->startOfDay();
        $periods = [
            [$firstDay, Carbon::now()->endOfDay()],
            [$firstDay->copy()->addHours(13), Carbon::today()->subDay()->setTime(8, 15, 30)],
            [Carbon::today()->subDays(29), Carbon::now()->endOfDay()],
        ];

        foreach ($periods as [$from, $to]) {
            foreach ([null, 'retail'] as $module) {
                foreach ([false, true] as $moneyMovementsOnly) {
                    $this->assertSameFigures(
                        $live->getJournalTotalsByEvent(from: $from, to: $to, businessModule: $module, moneyMovementsOnly: $moneyMovementsOnly),
                        $figures->getJournalTotalsByEvent(from: $from, to: $to, businessModule: $module, moneyMovementsOnly: $moneyMovementsOnly),
                    );
                }

                foreach ([AnalyticsPeriod::INTERVAL_DAILY, AnalyticsPeriod::INTERVAL_MONTHLY] as $interval) {
                    $this->assertSameFigures(
                        $live->getJournalTrend(from: $from, to: $to, interval: $interval, businessModule: $module, events: array_keys(LedgerEvent::labels()), moneyMovementsOnly: true),
                        $figures->getJournalTrend(from: $from, to: $to, interval: $interval, businessModule: $module, events: array_keys(LedgerEvent::labels()), moneyMovementsOnly: true),
                    );
                    $this->assertSameFigures(
                        $live->getVendorEarningTrend(from: $from, to: $to, interval: $interval, businessModule: $module),
                        $figures->getVendorEarningTrend(from: $from, to: $to, interval: $interval, businessModule: $module),
                    );
                }

                foreach ([1, 2] as $page) {
                    $liveJournals = $live->getJournalList(from: $from, to: $to, businessModule: $module, events: array_keys(LedgerEvent::labels()), dataLimit: 5, page: $page);
                    $journalPage = $figures->getJournalPage(from: $from, to: $to, businessModule: $module, events: array_keys(LedgerEvent::labels()), dataLimit: 5, page: $page);
                    $figureJournals = $live->getJournalListPage(pageJournalIds: $journalPage['ids'], total: $journalPage['total'], dataLimit: 5, page: $page);

                    $this->assertSame($liveJournals->total(), $figureJournals->total());
                    $this->assertEquals($liveJournals->items(), $figureJournals->items());
                }

                $liveVendorTotals = $live->getVendorEarningTotals(from: $from, to: $to, businessModule: $module);
                $this->assertEqualsWithDelta($liveVendorTotals['total'], $figures->getVendorEarningSummary(from: $from, to: $to, businessModule: $module)['total'], self::DELTA);
                $this->assertEqualsWithDelta($liveVendorTotals['total'] - $liveVendorTotals['other'], $figures->getVendorEarningSummary(from: $from, to: $to, businessModule: $module)['order_total'], self::DELTA);

                $this->assertSameFigures($live->getVendorEarningTotals(from: $from, to: $to, businessModule: $module), $figures->getVendorEarningTotals(from: $from, to: $to, businessModule: $module));

                foreach ([LedgerReportService::EARNING_SCOPE_ALL, LedgerReportService::EARNING_SCOPE_ADMIN, LedgerReportService::EARNING_SCOPE_VENDOR] as $scope) {
                    $liveList = $live->getEarningJournalList(from: $from, to: $to, businessModule: $module, scope: $scope, dataLimit: 1000);
                    $figureList = $figures->getEarningJournalList(from: $from, to: $to, businessModule: $module, scope: $scope, dataLimit: 1000);

                    $this->assertSame($liveList->total(), $figureList->total());
                    $this->assertSameFigures($this->earningRows($liveList->items()), $this->earningRows($figureList->items()));
                }
            }
        }
    }

    public function test_syncing_journals_before_the_figure_table_exists_does_nothing(): void
    {
        $figures = new LedgerJournalFigureService((new LedgerJournalFigure)->setTable('ledger_journal_figures_not_migrated'));

        $this->assertSame(0, $figures->syncJournals(journalIds: [1, 2, 3]));
    }

    public function test_a_gap_below_the_last_synced_journal_is_not_caught_up_until_filled(): void
    {
        $journalIds = Journal::query()->orderBy('id')->limit(2)->pluck('id');
        $this->requireFixture($journalIds->count() === 2 ? $journalIds->first() : null, 'two ledger journals');
        $figures = app(LedgerJournalFigureService::class);
        $figures->syncNewJournals();
        $figures->syncMissingJournals();

        LedgerJournalFigure::query()->where('journal_id', $journalIds->first())->delete();

        $this->assertFalse($figures->isCaughtUp());

        $figures->syncMissingJournals();

        $this->assertTrue($figures->isCaughtUp());
    }

    public function test_a_reversal_takes_its_original_out_and_lets_a_repeated_journal_count_again(): void
    {
        $delivered = $this->requireFixture(
            DB::table('ledger_journals AS delivered')
                ->join('ledger_journals AS paid', fn ($join) => $join->on('paid.source_type', '=', 'delivered.source_type')->on('paid.source_id', '=', 'delivered.source_id')->where('paid.event', LedgerEvent::ORDER_PAID))
                ->where('delivered.event', LedgerEvent::ORDER_DELIVERED)
                ->whereNull('paid.reversal_of_id')
                ->select('delivered.id AS delivered_id', 'paid.id AS paid_id')
                ->first(),
            'a delivered order that was paid first',
        );
        $figures = app(LedgerJournalFigureService::class);
        $figures->syncNewJournals();
        $this->assertTrue(LedgerJournalFigure::query()->findOrFail($delivered->delivered_id)->repeats_money);

        $reversal = Ledger::reverse(journal: (int) $delivered->paid_id, reason: 'test');
        $figures->syncJournals(journalIds: [(int) $reversal->getKey()]);

        $this->assertFalse(LedgerJournalFigure::query()->findOrFail($delivered->paid_id)->is_active);
        $this->assertFalse(LedgerJournalFigure::query()->findOrFail($reversal->getKey())->is_active);
        $this->assertFalse(LedgerJournalFigure::query()->findOrFail($delivered->delivered_id)->repeats_money);
    }

    private function earningRows(array $rows): array
    {
        return array_map(fn (object $row): array => [
            'id' => (int) $row->id,
            'number' => $row->number,
            'event' => $row->event,
            'source' => $row->source_type.':'.$row->source_id,
            'occurred_at' => (string) $row->occurred_at,
            'segment' => $row->segment,
            'admin_amount' => (float) $row->admin_amount,
            'vendor_amount' => (float) $row->vendor_amount,
        ], $rows);
    }

    private function assertSameFigures(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);

        $this->assertEqualsWithDelta($expected, $actual, self::DELTA);
    }
}
