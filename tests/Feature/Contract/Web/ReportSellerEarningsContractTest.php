<?php

namespace Tests\Feature\Contract\Web;

use App\Services\New\EarningReportService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\ContractTestCase;
use Tests\Feature\Contract\Support\SeedsCatalog;

class ReportSellerEarningsContractTest extends ContractTestCase
{
    use SeedsCatalog;

    private const SEEDED_SELLER_COUNT = 6;

    #[Test]
    public function seller_names_are_loaded_with_a_single_query(): void
    {
        $this->seedSellerEarnings(sellers: self::SEEDED_SELLER_COUNT);
        $seededSellerIds = DB::table('sellers')->where('email', 'like', 'contract.vendor.%@example.test')->pluck('id')->all();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $result = app(EarningReportService::class)->getVendorEarningList(
            dateType: EarningReportService::DATE_TYPE_CUSTOM,
            from: now()->subDay()->toDateString(),
            to: now()->toDateString(),
        );
        $sellerQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'from `sellers`'))
            ->count();
        DB::disableQueryLog();

        $seededRows = collect($result['rows'])->whereIn('vendor_id', $seededSellerIds);

        $this->assertCount(self::SEEDED_SELLER_COUNT, $seededRows, 'the seeded vendors were not counted by the earning report');

        foreach ($seededRows as $row) {
            $this->assertStringContainsString('Vend', $row['vendor_info']);
            $this->assertSame(10.0, $row['commission_given']);
        }

        $this->assertLessThanOrEqual(1, $sellerQueries, "Ran {$sellerQueries} sellers queries, vendor names are loaded per row.");
    }
}
