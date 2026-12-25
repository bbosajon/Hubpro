<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Http\Controllers\Admin\Analytics\FinancialBaseController;
use App\Http\Controllers\Admin\Analytics\FinancialOverviewController;
use App\Models\Admin;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use App\Services\New\Ledger\LedgerDailySummaryService;
use App\Traits\AnalyticsExportSheetTrait;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class FailRowsReview16NovDecisionsTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PERIOD_QUERY = ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-06-10', 'to' => '2031-06-10'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
        session(['local' => 'en']);
        app()->setLocale('en');
    }

    #[Test]
    public function disbursement_search_finds_requests_by_vendor_or_deliveryman_name_and_keeps_wildcards_literal(): void
    {
        $sellerId = (int) DB::table('sellers')->insertGetId(['f_name' => 'Zebedee', 'l_name' => 'Quillfeather', 'email' => 'qa-zebedee@example.test', 'created_at' => now(), 'updated_at' => now()]);
        $deliveryManId = (int) DB::table('delivery_men')->insertGetId(['f_name' => 'Ottoline', 'l_name' => 'Brackwater', 'phone' => '0170099917', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('withdraw_requests')->insert([
            ['id' => 9360001, 'seller_id' => $sellerId, 'delivery_man_id' => null, 'amount' => 10, 'approved' => 0, 'created_at' => '2031-06-10 10:00:00', 'updated_at' => '2031-06-10 10:00:00'],
            ['id' => 9360002, 'seller_id' => null, 'delivery_man_id' => $deliveryManId, 'amount' => 20, 'approved' => 0, 'created_at' => '2031-06-10 10:00:00', 'updated_at' => '2031-06-10 10:00:00'],
        ]);

        $this->assertSame([9360001], $this->disbursementSearch(search: 'Zebedee Quill'));
        $this->assertSame([9360002], $this->disbursementSearch(search: 'brackwater'));
        $this->assertSame([9360001], $this->disbursementSearch(search: '9360001'));
        $this->assertSame([], $this->disbursementSearch(search: '%'));
        $this->assertSame([], $this->disbursementSearch(search: '_'));
        $this->assertSame([], $this->disbursementSearch(search: 'Zebedee', isRecipientNameSearchable: false));

        $this->withSession(['local' => 'en'])->get(route('admin.analytics.disbursement-overview', self::PERIOD_QUERY + ['search' => 'Ottoline']))
            ->assertOk()
            ->assertSee('Ottoline Brackwater')
            ->assertDontSee('Zebedee Quillfeather')
            ->assertSee('Search by request ID or name');
    }

    #[Test]
    public function recipient_bars_share_one_scale_and_every_details_table_has_an_action_heading(): void
    {
        DB::table('withdraw_requests')->insert([
            ['id' => 9360011, 'seller_id' => 9360011, 'delivery_man_id' => null, 'amount' => 10, 'approved' => 0, 'created_at' => '2031-06-10 10:00:00', 'updated_at' => '2031-06-10 10:00:00'],
            ['id' => 9360012, 'seller_id' => null, 'delivery_man_id' => 9360012, 'amount' => 230, 'approved' => 0, 'created_at' => '2031-06-10 10:00:00', 'updated_at' => '2031-06-10 10:00:00'],
        ]);

        $response = $this->withSession(['local' => 'en'])->get(route('admin.analytics.disbursement-overview', self::PERIOD_QUERY))->assertOk();
        $rows = $response->viewData('recipients')['rows'];

        $this->assertSame(100.0, $rows['delivery_man']['bar']);
        $this->assertSame(4.3, $rows['vendor']['bar']);
        $this->assertSame(0.0, $rows['vendor']['previous_bar']);
        $this->assertSame('Deliverymen', $response->viewData('recipients')['top']['label']);
        $this->assertStringContainsString('<th class="text-end">Action</th>', $response->getContent());
    }

    #[Test]
    public function the_delivery_expense_row_names_deliveryman_incentives_and_courier_fees(): void
    {
        $labels = (new ReflectionMethod(FinancialOverviewController::class, 'expenseTypeLabels'))->invoke(app(FinancialOverviewController::class));

        $this->assertSame('Deliveryman incentives and courier fees', $labels['delivery']);
    }

    #[Test]
    public function auction_commission_counts_as_commission_and_entry_fees_keep_their_own_row(): void
    {
        $this->mock(LedgerDailySummaryService::class, fn ($ledgerDailySummaryService) => $ledgerDailySummaryService->shouldReceive('getAccountTotals')->andReturn([
            'revenue' => [LedgerAccount::COMMISSION_REVENUE => 50.0, LedgerAccount::AUCTION_COMMISSION_REVENUE => 25.0, LedgerAccount::AUCTION_ENTRY_FEE_REVENUE => 5.0],
            'expenses' => [],
        ]));
        $controller = app(FinancialOverviewController::class);

        $window = (new ReflectionMethod(FinancialBaseController::class, 'ledgerWindow'))->invoke($controller, now()->startOfDay(), now()->endOfDay(), null, null);
        $labels = (new ReflectionMethod(FinancialBaseController::class, 'earningSourceLabels'))->invoke($controller);

        $this->assertEqualsWithDelta(75.0, $window['sources']['commission'], 0.001);
        $this->assertEqualsWithDelta(5.0, $window['sources']['auction'], 0.001);
        $this->assertEqualsWithDelta(80.0, $window['earnings'], 0.001);
        $this->assertSame('Auction entry fees', $labels['auction']);
    }

    #[Test]
    public function transactions_name_the_order_category_order_payments_and_explain_why_the_list_can_be_longer(): void
    {
        $this->assertSame('Order payments', LedgerEvent::categoryLabels()[LedgerEvent::CATEGORY_ORDERS]);

        $content = $this->withSession(['local' => 'en'])->get(route('admin.analytics.transaction-overview', self::PERIOD_QUERY))->assertOk()->getContent();

        $this->assertStringContainsString('This list also shows steps the summary above does not count again', $content);
        $this->assertStringContainsString('Order payments count each money movement of an order, not orders', $content);
    }

    #[Test]
    public function earnings_lists_call_an_approved_refund_refunded_while_other_reports_keep_the_event_name(): void
    {
        $this->assertSame('Refunded', LedgerEvent::earningLabel(event: LedgerEvent::REFUND_APPROVED));
        $this->assertSame('Refund approved', LedgerEvent::label(event: LedgerEvent::REFUND_APPROVED));
        $this->assertSame(LedgerEvent::label(event: LedgerEvent::ORDER_DELIVERED), LedgerEvent::earningLabel(event: LedgerEvent::ORDER_DELIVERED));
    }

    #[Test]
    public function the_disbursement_details_export_has_no_serial_column(): void
    {
        $rows = $this->download(response: $this->withSession(['local' => 'en'])->get(route('admin.analytics.disbursement-overview.export', self::PERIOD_QUERY)));
        $headingRows = array_values(array_filter($rows, fn (array $row): bool => in_array('Disbursement ID', $row, true)));

        $this->assertCount(1, $headingRows);
        $this->assertSame('Disbursement ID', $headingRows[0][0]);
        $this->assertNotContains('Serial', $headingRows[0]);
    }

    #[Test]
    public function other_single_list_exports_keep_their_serial_column(): void
    {
        $sheet = new class
        {
            use AnalyticsExportSheetTrait;

            public function sections(array $sections): array
            {
                return $this->reportSections(sections: $sections);
            }
        };

        $sections = $sheet->sections(sections: [['title' => 'List', 'headers' => ['Name'], 'rows' => [['A']], 'total' => null]]);

        $this->assertSame(['Serial', 'Name'], $sections[0]['headers']);
        $this->assertSame([[1, 'A']], $sections[0]['rows']);
    }

    public static function scopes(): array
    {
        return [
            'overview' => ['admin.analytics.disbursement-overview', 2],
            'vendor' => ['admin.analytics.vendor-disbursement', 1],
            'deliveryman' => ['admin.analytics.deliveryman-disbursement', 1],
        ];
    }

    #[Test]
    #[DataProvider('scopes')]
    public function the_pending_card_follows_the_figma_caption_and_share_layout(string $pageRoute): void
    {
        $response = $this->withSession(['local' => 'en'])->get(route($pageRoute, self::PERIOD_QUERY))->assertOk();
        $pending = $response->viewData('summary')[1];

        $this->assertSame('Awaiting processing', $pending['caption']);
        $this->assertStringEndsWith('% of total', $pending['note']);
        $this->assertStringNotContainsString('Awaiting', $pending['note']);
        $this->assertNotNull($pending['growth']);
        $this->assertSame(1, substr_count($response->getContent(), 'class="bo-disb-summary__caption"'));
    }

    #[Test]
    #[DataProvider('scopes')]
    public function receivable_and_pending_request_cards_say_they_cover_all_time_and_the_guide_explains_them(string $pageRoute, int $receivableCards): void
    {
        $content = $this->withSession(['local' => 'en'])->get(route($pageRoute, self::PERIOD_QUERY))->assertOk()->getContent();

        $this->assertSame($receivableCards * 2, substr_count($content, 'All time, ignores your dates'));
        $this->assertSame($receivableCards, substr_count($content, 'This figure covers all time and ignores your dates.'));
    }

    private function disbursementSearch(string $search, bool $isRecipientNameSearchable = true): array
    {
        $list = app(WithdrawRequestAnalyticsService::class)->getPeriodList(
            from: Carbon::parse('2031-06-10')->startOfDay(),
            to: Carbon::parse('2031-06-10')->endOfDay(),
            recipient: null,
            searchValue: $search,
            dataLimit: 50,
            isRecipientNameSearchable: $isRecipientNameSearchable,
        );

        return array_values(array_intersect(array_map(fn ($request): int => (int) $request->id, $list->items()), [9360001, 9360002]));
    }

    private function download(TestResponse $response): array
    {
        $response->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);

        return IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false, false);
    }
}
