<?php

namespace Tests\Feature\Exports;

use App\Models\Admin;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class AnalyticsOverviewExportTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OVERVIEW_HEADERS = ['Serial', 'Section', 'Metric', 'Current period', 'Previous period', 'Change'];

    private const HEADER_ROW = 3;

    private const LIST_SECTION_PATTERN = '/trend|^top |\bby (module|type|category|recipient|product type)\b|status mix|order status|distribution|breakdown|comparison|requiring attention|inventory risk|withdraw methods|most (wishlisted|saved)|out of stock$/i';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
    }

    public static function adminOverviewExports(): array
    {
        return [
            'sales overview' => ['admin.analytics.sales-overview', 'admin.analytics.sales-overview.overview-export', 'admin.analytics.sales-overview.export'],
            'order overview' => ['admin.analytics.order-overview', 'admin.analytics.order-overview.overview-export', 'admin.analytics.order-overview.export'],
            'product overview' => ['admin.analytics.product-overview', 'admin.analytics.product-overview.overview-export', 'admin.analytics.product-overview.export'],
            'stock health' => ['admin.analytics.stock-health', 'admin.analytics.stock-health.overview-export', 'admin.analytics.stock-health.export'],
            'vendor report' => ['admin.analytics.vendor-report', 'admin.analytics.vendor-report.overview-export', 'admin.analytics.vendor-report.export'],
            'customer report' => ['admin.analytics.customer-report', 'admin.analytics.customer-report.overview-export', 'admin.analytics.customer-report.export'],
            'deliveryman report' => ['admin.analytics.deliveryman-report', 'admin.analytics.deliveryman-report.overview-export', 'admin.analytics.deliveryman-report.export'],
            'coupon performance' => ['admin.analytics.coupon-performance', 'admin.analytics.coupon-performance.overview-export', 'admin.analytics.coupon-performance.export'],
            'discount performance' => ['admin.analytics.discount-performance', 'admin.analytics.discount-performance.overview-export', 'admin.analytics.discount-performance.export'],
            'promotional deals' => ['admin.analytics.promotional-deals', 'admin.analytics.promotional-deals.overview-export', 'admin.analytics.promotional-deals.export'],
            'transaction overview' => ['admin.analytics.transaction-overview', 'admin.analytics.transaction-overview.overview-export', 'admin.analytics.transaction-overview.export'],
            'disbursement overview' => ['admin.analytics.disbursement-overview', 'admin.analytics.disbursement-overview.overview-export', 'admin.analytics.disbursement-overview.export'],
            'business overview' => ['admin.analytics.business-overview', 'admin.analytics.business-overview.export', null],
            'marketing overview' => ['admin.analytics.marketing-overview', 'admin.analytics.marketing-overview.export', null],
            'user overview' => ['admin.analytics.user-overview', 'admin.analytics.user-overview.export', null],
        ];
    }

    public static function vendorOverviewExports(): array
    {
        return [
            'sales' => ['vendor.analytics.sales', 'vendor.analytics.sales.overview-export', 'vendor.analytics.sales.export'],
            'orders' => ['vendor.analytics.orders', 'vendor.analytics.orders.overview-export', 'vendor.analytics.orders.export'],
            'products' => ['vendor.analytics.products', 'vendor.analytics.products.overview-export', 'vendor.analytics.products.export'],
            'stock health' => ['vendor.analytics.stock-health', 'vendor.analytics.stock-health.overview-export', 'vendor.analytics.stock-health.export'],
            'earnings' => ['vendor.analytics.earnings', 'vendor.analytics.earnings.overview-export', 'vendor.analytics.earnings.export'],
            'withdrawals' => ['vendor.analytics.withdrawals', 'vendor.analytics.withdrawals.overview-export', 'vendor.analytics.withdrawals.export'],
            'store overview' => ['vendor.analytics.store-overview', 'vendor.analytics.store-overview.export', null],
            'module performance' => ['vendor.analytics.module-performance', 'vendor.analytics.module-performance.export', null],
        ];
    }

    #[Test]
    #[DataProvider('adminOverviewExports')]
    public function the_admin_top_export_downloads_the_overview_as_one_table(string $pageRoute, string $overviewRoute, ?string $tableRoute): void
    {
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');

        $this->assertOverviewExport(pageRoute: $pageRoute, overviewRoute: $overviewRoute, tableRoute: $tableRoute);
    }

    #[Test]
    #[DataProvider('vendorOverviewExports')]
    public function the_vendor_top_export_downloads_the_overview_as_one_table(string $pageRoute, string $overviewRoute, ?string $tableRoute): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->whereHas('shop')->orderBy('id')->first(), 'approved seller');
        $this->actingAs($seller, 'seller');

        $this->assertOverviewExport(pageRoute: $pageRoute, overviewRoute: $overviewRoute, tableRoute: $tableRoute);
    }

    private function assertOverviewExport(string $pageRoute, string $overviewRoute, ?string $tableRoute): void
    {
        $page = $this->withSession(['local' => 'en'])->get(route($pageRoute));
        $page->assertOk();
        $page->assertSee(route($overviewRoute), false);

        if ($tableRoute !== null) {
            $page->assertSee(route($tableRoute), false);
        }

        $response = $this->withSession(['local' => 'en'])->get(route($overviewRoute));
        $response->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);

        $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
        $rows = $sheet->toArray(null, false, false, false);
        $header = array_slice($rows[self::HEADER_ROW - 1], 0, count(self::OVERVIEW_HEADERS));

        $this->assertSame(self::OVERVIEW_HEADERS, $header);
        $this->assertGreaterThan(self::HEADER_ROW, count($rows));
        $this->assertSame(1, count(array_filter($rows, fn (array $row): bool => ($row[1] ?? null) === 'Section')), 'The overview export holds a single table.');
        $this->assertSame([], array_values(array_filter(array_column(array_slice($rows, self::HEADER_ROW), 3), fn (mixed $cell): bool => is_string($cell) && preg_match('/\d(\.\d)?[kKM]$/', $cell) === 1)), 'Overview values are full amounts, never shortened.');
        $this->assertSame([], array_values(array_filter(array_slice($rows, self::HEADER_ROW), fn (array $row): bool => ($row[0] ?? null) !== null && (($row[4] ?? null) === null || $row[4] === '' || ($row[5] ?? null) === null || $row[5] === ''))), 'Every overview row fills its Previous period and Change cells.');
        $this->assertSame([], array_values(array_unique(array_filter(array_column(array_slice($rows, self::HEADER_ROW), 1), fn (mixed $section): bool => is_string($section) && preg_match(self::LIST_SECTION_PATTERN, $section) === 1))), 'The overview export holds only KPI figures, never lists or chart points.');

        if ($tableRoute !== null) {
            $this->assertTableExport(tableRoute: $tableRoute);
        }
    }

    private function assertTableExport(string $tableRoute): void
    {
        $response = $this->withSession(['local' => 'en'])->get(route($tableRoute));
        $response->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);

        $rows = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, false, false, false);

        $this->assertSame([], array_values(array_filter($rows, fn (array $row): bool => ($row[1] ?? null) === 'Section')), 'The table export never carries the overview.');
        $this->assertLessThanOrEqual(1, count(array_filter($rows, fn (array $row): bool => ($row[0] ?? null) === 'Serial')), 'The table export holds a single table.');
    }
}
