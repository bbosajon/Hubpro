<?php

namespace Tests\Feature\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Models\Admin;
use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class DeliverymanDisbursementExportTest extends TestCase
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

        $riderId = (int) DB::table('delivery_men')->insertGetId(['f_name' => 'Exportqa', 'l_name' => 'Rider', 'phone' => '0170033344', 'password' => 'x', 'created_at' => self::PREVIOUS_DATE, 'updated_at' => self::PREVIOUS_DATE]);
        DB::table('withdraw_requests')->insert([
            ['id' => 9370001, 'seller_id' => null, 'delivery_man_id' => $riderId, 'amount' => 20, 'approved' => 0, 'created_at' => self::CURRENT_DATE, 'updated_at' => self::CURRENT_DATE],
            ['id' => 9370002, 'seller_id' => null, 'delivery_man_id' => $riderId, 'amount' => 50, 'approved' => 1, 'created_at' => self::CURRENT_DATE, 'updated_at' => self::CURRENT_DATE],
            ['id' => 9370003, 'seller_id' => null, 'delivery_man_id' => $riderId, 'amount' => 10, 'approved' => 2, 'created_at' => self::CURRENT_DATE, 'updated_at' => self::CURRENT_DATE],
            ['id' => 9370004, 'seller_id' => null, 'delivery_man_id' => $riderId, 'amount' => 15, 'approved' => 1, 'created_at' => self::PREVIOUS_DATE, 'updated_at' => self::PREVIOUS_DATE],
            ['id' => 9370005, 'seller_id' => 9370005, 'delivery_man_id' => null, 'amount' => 999, 'approved' => 0, 'created_at' => self::CURRENT_DATE, 'updated_at' => self::CURRENT_DATE],
        ]);
    }

    #[Test]
    public function the_details_export_lists_the_same_requests_as_the_deliveryman_page(): void
    {
        $page = $this->withSession(['local' => 'en'])->get(route('admin.analytics.deliveryman-disbursement', self::PERIOD_QUERY + ['search' => 'Exportqa']))->assertOk();
        $export = $this->sheet(response: $this->withSession(['local' => 'en'])->get(route('admin.analytics.disbursement-overview.export', self::PERIOD_QUERY + ['search' => 'Exportqa', 'recipient' => WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN])));

        $pageRows = array_map(fn (array $row): array => [$row['id'], $row['recipient'], $row['type'], $row['amount'], $row['date'], $row['status'][1]], $page->viewData('requestRows'));
        $exportRows = array_map(
            fn (array $row): array => [$row[0], $row[1], $row[2], '$'.number_format((float) $row[3], 2), $row[4], $row[5]],
            array_values(array_filter($export, fn (array $row): bool => is_string($row[0] ?? null) && str_contains((string) $row[1], 'Exportqa'))),
        );

        $this->assertCount(3, $pageRows);
        $this->assertSame($pageRows, $exportRows);
        $this->assertSame('Deliveryman disbursement details report', $export[0][0]);
        $this->assertSame("Date range - 10 Jun 2031\nRecipient - Deliveryman\nSearch - Exportqa", $export[1][2]);
    }

    #[Test]
    public function the_overview_export_repeats_the_deliveryman_page_figures(): void
    {
        $page = $this->withSession(['local' => 'en'])->get(route('admin.analytics.deliveryman-disbursement', self::PERIOD_QUERY))->assertOk();
        $export = $this->sheet(response: $this->withSession(['local' => 'en'])->get(route('admin.analytics.disbursement-overview.overview-export', self::PERIOD_QUERY + ['recipient' => WithdrawRequestAnalyticsService::RECIPIENT_DELIVERY_MAN])));
        $exported = [];

        foreach ($export as $row) {
            if (is_numeric($row[0] ?? null)) {
                $exported[$row[1].' · '.$row[2]] = [(string) $row[3], (string) $row[4]];
            }
        }

        foreach ($page->viewData('summary') as $card) {
            $this->assertSame([$card['full_value'], $card['full_previous']], $exported['Disbursement summary · '.$card['label']], $card['label']);
        }

        $strip = $page->viewData('strip');
        $this->assertCount(1, $strip);
        $this->assertSame($strip[0]['pending'], $exported['Withdrawable balance · Deliveryman · Pending requests'][0]);
        $this->assertSame($strip[0]['balance'], $exported['Withdrawable balance · Deliveryman · Withdrawable balance'][0]);
        $this->assertSame($strip[0]['receivable']['full_value'], $exported['Receivable · '.$strip[0]['receivable']['label']][0]);
        $this->assertSame('$50.00', $exported['Disbursement summary · Total disbursed'][0]);
        $this->assertSame('$20.00', $exported['Disbursement summary · Pending'][0]);
        $this->assertArrayNotHasKey('Withdrawable balance · Vendor · Pending requests', $exported);
    }

    private function sheet(TestResponse $response): array
    {
        $response->assertOk();

        return IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false, false);
    }
}
