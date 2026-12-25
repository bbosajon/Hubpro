<?php

namespace Tests\Feature\Ledger;

use App\Enums\LedgerEvent;
use App\Services\New\Ledger\LedgerReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class MoneyMovementTotalsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OCCURRED_AT = '2099-03-10 10:00:00';

    private const SEGMENT = 'retail';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    #[Test]
    public function a_prepaid_order_counts_once_and_a_cash_on_delivery_order_counts_at_delivery(): void
    {
        $this->journal(event: LedgerEvent::ORDER_PAID, sourceType: 'order', sourceId: '990001', debitCode: '1010', creditCode: '2050', amount: 475);
        $this->journal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: '990001', debitCode: '2050', creditCode: '4010', amount: 475);
        $this->journal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: '990002', debitCode: '1100', creditCode: '4010', amount: 200);

        $totals = $this->moneyMovementTotals();

        $this->assertSame(1, $totals[LedgerEvent::ORDER_PAID]['journals']);
        $this->assertSame(475.0, $totals[LedgerEvent::ORDER_PAID]['amount']);
        $this->assertSame(1, $totals[LedgerEvent::ORDER_DELIVERED]['journals']);
        $this->assertSame(200.0, $totals[LedgerEvent::ORDER_DELIVERED]['amount']);
    }

    #[Test]
    public function only_an_approved_payout_counts_as_withdrawal_money(): void
    {
        $this->journal(event: LedgerEvent::PAYOUT_REQUESTED, sourceType: 'withdraw_request', sourceId: '990011', debitCode: '2100', creditCode: '2101', amount: 100);
        $this->journal(event: LedgerEvent::PAYOUT_APPROVED, sourceType: 'withdraw_request', sourceId: '990011', debitCode: '2101', creditCode: '1020', amount: 100);
        $this->journal(event: LedgerEvent::PAYOUT_REQUESTED, sourceType: 'withdraw_request', sourceId: '990012', debitCode: '2100', creditCode: '2101', amount: 50);
        $this->journal(event: LedgerEvent::PAYOUT_DENIED, sourceType: 'withdraw_request', sourceId: '990012', debitCode: '2101', creditCode: '2100', amount: 50);

        $totals = $this->moneyMovementTotals();

        $this->assertSame(['journals' => 1, 'amount' => 100.0], $totals[LedgerEvent::PAYOUT_APPROVED]);
        $this->assertArrayNotHasKey(LedgerEvent::PAYOUT_REQUESTED, $totals);
        $this->assertArrayNotHasKey(LedgerEvent::PAYOUT_DENIED, $totals);
    }

    #[Test]
    public function opening_balances_are_left_out_of_the_money_movement_totals(): void
    {
        $this->journal(event: LedgerEvent::OPENING_BALANCE, sourceType: null, sourceId: null, debitCode: '3000', creditCode: '1100', amount: 1000);

        $this->assertArrayNotHasKey(LedgerEvent::OPENING_BALANCE, $this->moneyMovementTotals());
    }

    #[Test]
    public function the_journal_totals_still_count_every_journal(): void
    {
        $this->journal(event: LedgerEvent::ORDER_PAID, sourceType: 'order', sourceId: '990021', debitCode: '1010', creditCode: '2050', amount: 300);
        $this->journal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: '990021', debitCode: '2050', creditCode: '4010', amount: 300);
        $this->journal(event: LedgerEvent::OPENING_BALANCE, sourceType: null, sourceId: null, debitCode: '3000', creditCode: '1100', amount: 1000);

        $totals = app(LedgerReportService::class)->getJournalTotalsByEvent(from: $this->periodStart(), to: $this->periodEnd(), businessModule: self::SEGMENT);

        $this->assertSame(1, $totals[LedgerEvent::ORDER_PAID]['journals']);
        $this->assertSame(1, $totals[LedgerEvent::ORDER_DELIVERED]['journals']);
        $this->assertSame(1, $totals[LedgerEvent::OPENING_BALANCE]['journals']);
    }

    #[Test]
    public function the_money_movement_trend_matches_the_money_movement_totals(): void
    {
        $this->journal(event: LedgerEvent::ORDER_PAID, sourceType: 'order', sourceId: '990031', debitCode: '1010', creditCode: '2050', amount: 120);
        $this->journal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: '990031', debitCode: '2050', creditCode: '4010', amount: 120);
        $this->journal(event: LedgerEvent::PAYOUT_REQUESTED, sourceType: 'withdraw_request', sourceId: '990032', debitCode: '2100', creditCode: '2101', amount: 80);

        $trend = app(LedgerReportService::class)->getJournalTrend(from: $this->periodStart(), to: $this->periodEnd(), interval: 'daily', businessModule: self::SEGMENT, moneyMovementsOnly: true);

        $this->assertSame(1, array_sum(array_column($trend, 'transactions')));
        $this->assertSame(120.0, (float) array_sum(array_column($trend, 'amount')));
    }

    private function moneyMovementTotals(): array
    {
        return app(LedgerReportService::class)->getJournalTotalsByEvent(from: $this->periodStart(), to: $this->periodEnd(), businessModule: self::SEGMENT, moneyMovementsOnly: true);
    }

    private function periodStart(): Carbon
    {
        return Carbon::parse(self::OCCURRED_AT)->startOfDay();
    }

    private function periodEnd(): Carbon
    {
        return Carbon::parse(self::OCCURRED_AT)->endOfDay();
    }

    private function journal(string $event, ?string $sourceType, ?string $sourceId, string $debitCode, string $creditCode, float $amount): void
    {
        $key = 'test-'.Str::uuid();
        $journalId = DB::table('ledger_journals')->insertGetId([
            'number' => 'JV-TEST-'.Str::upper(Str::random(12)),
            'event' => $event,
            'idempotency_key' => $key,
            'payload_hash' => hash('sha256', $key),
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'occurred_at' => self::OCCURRED_AT,
            'period' => '2099-03',
            'segment' => self::SEGMENT,
            'currency' => 'USD',
            'origin' => 'live',
            'created_at' => now(),
        ]);

        foreach ([[$debitCode, $amount, 0], [$creditCode, 0, $amount]] as $lineNumber => [$code, $debit, $credit]) {
            DB::table('ledger_entries')->insert([
                'journal_id' => $journalId,
                'line_no' => $lineNumber + 1,
                'account_id' => DB::table('ledger_accounts')->where('code', $code)->value('id'),
                'debit' => $debit,
                'credit' => $credit,
                'segment' => self::SEGMENT,
                'occurred_at' => self::OCCURRED_AT,
                'period' => '2099-03',
                'origin' => 'live',
            ]);
        }
    }
}
