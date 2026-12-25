<?php

namespace Tests\Feature\Auction;

use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Services\New\ProductService;
use Modules\Auction\app\Services\New\SalesReportService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class ExportStreamOrderTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    #[Test]
    public function the_product_list_export_streams_newest_id_first(): void
    {
        $first = $this->seedAuction();
        $second = $this->seedAuction();
        $third = $this->seedAuction();
        $service = app(ProductService::class);
        $filters = $service->getAdminFilters(query: [], type: ProductService::OWNER_INHOUSE, pageStatus: ProductService::PAGE_STATUS_ALL);

        $streamed = $service->streamAdminExport($filters)->pluck('id')->all();

        $this->assertSame([$third->id, $second->id, $first->id], array_values(array_intersect($streamed, [$first->id, $second->id, $third->id])));
        $this->assertSame($streamed, collect($streamed)->sortDesc()->values()->all());
    }

    #[Test]
    public function the_sales_export_streams_latest_end_time_first_and_breaks_ties_by_newest_id(): void
    {
        $endsLast = $this->seedAuction(['total_participants' => 1, 'end_time' => now()->addDays(3)]);
        $endsFirst = $this->seedAuction(['total_participants' => 1, 'end_time' => now()->addDay()]);
        $tieTime = now()->addDays(2)->startOfSecond();
        $tieOlder = $this->seedAuction(['total_participants' => 1, 'end_time' => $tieTime]);
        $tieNewer = $this->seedAuction(['total_participants' => 1, 'end_time' => $tieTime]);
        $seeded = [$endsLast->id, $tieNewer->id, $tieOlder->id, $endsFirst->id];

        $streamed = app(SalesReportService::class)->streamExportData(ownerTypes: [OwnerType::ADMIN])->pluck('id')->all();

        $this->assertSame($seeded, array_values(array_intersect($streamed, $seeded)));
    }
}
