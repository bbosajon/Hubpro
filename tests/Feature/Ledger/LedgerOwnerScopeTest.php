<?php

namespace Tests\Feature\Ledger;

use App\Enums\LedgerEvent;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use App\Services\New\WithdrawRequestService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LedgerOwnerScopeTest extends TestCase
{
    use AnalyticsPresentationTrait;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OCCURRED_AT = '2099-04-10 10:00:00';

    private const SEGMENT = 'retail';

    private int $inHouseOrderId;

    private int $vendorOrderId;

    private int $vendorWithdrawId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->inHouseOrderId = $this->order(sellerIs: 'admin');
        $this->vendorOrderId = $this->order(sellerIs: 'seller');
        $vendorRefundId = $this->refund(orderId: $this->vendorOrderId);
        $this->vendorWithdrawId = DB::table('withdraw_requests')->insertGetId(['seller_id' => 9320001, 'amount' => 40, 'approved' => 1, 'created_at' => self::OCCURRED_AT, 'updated_at' => self::OCCURRED_AT]);

        $this->journal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: (string) $this->inHouseOrderId, debitCode: '1100', creditCode: '4010', amount: 300);
        $this->journal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: (string) $this->inHouseOrderId, debitCode: '5000', creditCode: '1100', amount: 20);
        $this->journal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: (string) $this->vendorOrderId, debitCode: '2100', creditCode: '4000', amount: 50);
        $this->journal(event: LedgerEvent::ORDER_DELIVERED, sourceType: 'order', sourceId: (string) $this->vendorOrderId, debitCode: '5010', creditCode: '2100', amount: 15);
        $this->journal(event: LedgerEvent::REFUND_APPROVED, sourceType: 'refund', sourceId: (string) $vendorRefundId, debitCode: '4000', creditCode: '2100', amount: 5);
        $this->journal(event: LedgerEvent::WALLET_TOPUP, sourceType: 'wallet_transaction', sourceId: (string) Str::uuid(), debitCode: '5100', creditCode: '2000', amount: 7);
        $this->journal(event: LedgerEvent::PAYOUT_APPROVED, sourceType: 'withdraw_request', sourceId: (string) $this->vendorWithdrawId, debitCode: '2101', creditCode: '1020', amount: 40);
    }

    #[Test]
    public function in_house_and_vendor_totals_split_order_money_and_leave_platform_wide_costs_under_all(): void
    {
        $service = app(LedgerReportService::class);
        $all = $service->getAccountTotals(from: $this->periodStart(), to: $this->periodEnd(), businessModule: self::SEGMENT);
        $inHouse = $service->getAccountTotals(from: $this->periodStart(), to: $this->periodEnd(), businessModule: self::SEGMENT, ownerScope: $this->ownerScopeFor(sellerIs: 'admin'));
        $vendor = $service->getAccountTotals(from: $this->periodStart(), to: $this->periodEnd(), businessModule: self::SEGMENT, ownerScope: $this->ownerScopeFor(sellerIs: 'seller'));

        $this->assertEquals(['4010' => 300.0], $inHouse['revenue']);
        $this->assertEquals(['5000' => 20.0], $inHouse['expenses']);
        $this->assertEquals(['4000' => 45.0], $vendor['revenue']);
        $this->assertEquals(['5010' => 15.0], $vendor['expenses']);
        $this->assertEquals(['4010' => 300.0, '4000' => 45.0], $all['revenue']);
        $this->assertEquals(['5000' => 20.0, '5010' => 15.0, '5100' => 7.0], $all['expenses']);
    }

    #[Test]
    public function the_unscoped_account_totals_match_the_income_statement(): void
    {
        $service = app(LedgerReportService::class);
        $statement = $service->getIncomeStatement(from: $this->periodStart(), to: $this->periodEnd(), businessModule: self::SEGMENT);
        $totals = $service->getAccountTotals(from: $this->periodStart(), to: $this->periodEnd(), businessModule: self::SEGMENT);

        $this->assertEqualsWithDelta((float) (string) $statement->totalRevenue, array_sum($totals['revenue']), 0.001);
        $this->assertEqualsWithDelta((float) (string) $statement->totalExpenses, array_sum($totals['expenses']), 0.001);
    }

    #[Test]
    public function expense_lines_and_the_trend_follow_the_scope(): void
    {
        $service = app(LedgerReportService::class);
        $vendorLines = $service->getExpenseLines(from: $this->periodStart(), to: $this->periodEnd(), businessModule: self::SEGMENT, searchValue: null, ownerScope: $this->ownerScopeFor(sellerIs: 'seller'));
        $inHouseTrend = $service->getIncomeTrend(from: $this->periodStart(), to: $this->periodEnd(), interval: 'daily', businessModule: self::SEGMENT, ownerScope: $this->ownerScopeFor(sellerIs: 'admin'));

        $this->assertSame(1, $vendorLines->total());
        $this->assertSame('5010', $vendorLines->items()[0]->account_code);
        $this->assertEqualsWithDelta(20.0, array_sum(array_column($inHouseTrend, 'expenses')), 0.001);
        $this->assertEqualsWithDelta(300.0, array_sum(array_column($inHouseTrend, 'revenue')), 0.001);
    }

    #[Test]
    public function the_vendor_journal_list_holds_vendor_orders_refunds_and_vendor_payouts_only(): void
    {
        $scope = $this->ownerScopeFor(sellerIs: 'seller');
        $scope['sources'][LedgerReportService::OWNER_SOURCE_WITHDRAW_REQUEST] = app(WithdrawRequestService::class)->getVendorIdQuery();
        $journals = app(LedgerReportService::class)->getJournalList(from: $this->periodStart(), to: $this->periodEnd(), businessModule: self::SEGMENT, ownerScope: $scope);

        $this->assertEqualsCanonicalizing(['order', 'order', 'refund', 'withdraw_request'], array_map(fn (object $journal): string => $journal->source_type, $journals->items()));
    }

    private function ownerScopeFor(string $sellerIs): array
    {
        return $this->ledgerOwnerScope(scope: $sellerIs === 'admin' ? 'admin' : 'vendor', sources: [
            LedgerReportService::OWNER_SOURCE_ORDER => app(OrderService::class)->getSellerIsIdQuery(sellerIs: $sellerIs),
            LedgerReportService::OWNER_SOURCE_REFUND => app(RefundRequestService::class)->getOrderSellerIsIdQuery(sellerIs: $sellerIs),
        ]);
    }

    private function periodStart(): Carbon
    {
        return Carbon::parse(self::OCCURRED_AT)->startOfDay();
    }

    private function periodEnd(): Carbon
    {
        return Carbon::parse(self::OCCURRED_AT)->endOfDay();
    }

    private function order(string $sellerIs): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => 1,
            'is_guest' => 0,
            'seller_id' => $sellerIs === 'admin' ? 1 : 9320001,
            'seller_is' => $sellerIs,
            'order_status' => 'delivered',
            'payment_status' => 'paid',
            'order_type' => 'default_type',
            'business_module' => self::SEGMENT,
            'order_amount' => 100,
            'admin_commission' => 0,
            'created_at' => self::OCCURRED_AT,
            'updated_at' => self::OCCURRED_AT,
        ]);
    }

    private function refund(int $orderId): int
    {
        return DB::table('refund_requests')->insertGetId([
            'order_details_id' => 1,
            'customer_id' => 1,
            'status' => 'approved',
            'approved_count' => 1,
            'denied_count' => 0,
            'amount' => 5,
            'order_id' => $orderId,
            'refund_reason' => 'Owner scope test',
            'created_at' => self::OCCURRED_AT,
            'updated_at' => self::OCCURRED_AT,
        ]);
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
            'period' => '2099-04',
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
                'period' => '2099-04',
                'origin' => 'live',
            ]);
        }
    }
}
