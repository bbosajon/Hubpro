<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Models\Admin;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class FailRowsReview16NovDisbursementTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PERIOD_QUERY = ['period' => AnalyticsPeriod::CUSTOM, 'from' => '2031-06-10', 'to' => '2031-06-10'];

    private const CURRENT_DATE = '2031-06-10 10:00:00';

    private const PREVIOUS_DATE = '2031-06-09 10:00:00';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');

        DB::table('withdraw_requests')->insert([
            ['id' => 9350001, 'seller_id' => 9350001, 'delivery_man_id' => null, 'amount' => 30, 'approved' => 0, 'created_at' => self::CURRENT_DATE, 'updated_at' => self::CURRENT_DATE],
            ['id' => 9350002, 'seller_id' => 9350001, 'delivery_man_id' => null, 'amount' => 10, 'approved' => 0, 'created_at' => self::PREVIOUS_DATE, 'updated_at' => self::PREVIOUS_DATE],
            ['id' => 9350003, 'seller_id' => null, 'delivery_man_id' => 9350001, 'amount' => 20, 'approved' => 0, 'created_at' => self::CURRENT_DATE, 'updated_at' => self::CURRENT_DATE],
            ['id' => 9350004, 'seller_id' => null, 'delivery_man_id' => 9350001, 'amount' => 10, 'approved' => 0, 'created_at' => self::PREVIOUS_DATE, 'updated_at' => self::PREVIOUS_DATE],
        ]);
    }

    public static function scopes(): array
    {
        return [
            'overview' => ['admin.analytics.disbursement-overview', null, 'disbursement-overview-', 'Disbursement overview report', 'disbursement-details-', 'Disbursement details report'],
            'vendor' => ['admin.analytics.vendor-disbursement', WithdrawRequestAnalyticsService::RECIPIENT_VENDOR, 'vendor-disbursement-overview-', 'Vendor disbursement overview report', 'vendor-disbursement-details-', 'Vendor disbursement details report'],
            'deliveryman' => ['admin.analytics.deliveryman-disbursement', WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN, 'deliveryman-disbursement-overview-', 'Deliveryman disbursement overview report', 'deliveryman-disbursement-details-', 'Deliveryman disbursement details report'],
        ];
    }

    #[Test]
    #[DataProvider('scopes')]
    public function the_pending_card_compares_with_the_previous_period_on_every_scope(string $pageRoute): void
    {
        $page = $this->withSession(['local' => 'en'])->get(route($pageRoute, self::PERIOD_QUERY))->assertOk();
        $pending = $page->viewData('summary')[1];

        $this->assertNotNull($pending['growth']);
        $this->assertSame('up', $pending['growth']['direction']);
        $this->assertSame(3, substr_count($page->getContent(), 'Vs previous period'));
    }

    #[Test]
    #[DataProvider('scopes')]
    public function each_scope_names_and_titles_its_overview_and_details_exports_apart(string $pageRoute, ?string $recipient, string $overviewPrefix, string $overviewTitle, string $detailsPrefix, string $detailsTitle): void
    {
        $query = self::PERIOD_QUERY + ['recipient' => $recipient];

        $overview = $this->download(response: $this->withSession(['local' => 'en'])->get(route('admin.analytics.disbursement-overview.overview-export', $query)));
        $details = $this->download(response: $this->withSession(['local' => 'en'])->get(route('admin.analytics.disbursement-overview.export', $query)));

        $this->assertStringStartsWith($overviewPrefix, $overview['file_name']);
        $this->assertStringStartsWith($detailsPrefix, $details['file_name']);
        $this->assertSame($overviewTitle, $overview['rows'][0][0]);
        $this->assertSame($detailsTitle, $details['rows'][0][0]);
    }

    #[Test]
    #[DataProvider('scopes')]
    public function the_overview_export_fills_the_pending_change_and_marks_live_rows_not_applicable(string $pageRoute, ?string $recipient): void
    {
        $overview = $this->download(response: $this->withSession(['local' => 'en'])->get(route('admin.analytics.disbursement-overview.overview-export', self::PERIOD_QUERY + ['recipient' => $recipient])));
        $rows = array_values(array_filter($overview['rows'], fn (array $row): bool => is_numeric($row[0] ?? null)));
        $pending = array_values(array_filter($rows, fn (array $row): bool => $row[1] === 'Disbursement summary' && $row[2] === 'Pending'));
        $liveRows = array_values(array_filter($rows, fn (array $row): bool => in_array($row[1], ['Withdrawable balance', 'Receivable'], true)));

        $this->assertCount(1, $pending);
        $this->assertNotSame('', (string) $pending[0][5]);
        $this->assertNotEmpty($liveRows);

        foreach ($liveRows as $row) {
            $this->assertSame(['N/A', 'N/A'], [$row[4], $row[5]], $row[2]);
        }
    }

    private function download(TestResponse $response): array
    {
        $response->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);

        return [
            'file_name' => $this->attachmentName(response: $response),
            'rows' => IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false, false),
        ];
    }

    private function attachmentName(TestResponse $response): string
    {
        preg_match('/filename="?([^";]+)"?/', (string) $response->headers->get('Content-Disposition'), $matches);

        return $matches[1] ?? '';
    }
}
