<?php

namespace App\Http\Controllers\Vendor\Report;

use App\Exports\Queued\VendorReportExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\Report\Vat\FilterRequest;
use App\Services\New\ShopService;
use App\Traits\QueuedExportTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class VatController extends Controller
{
    use QueuedExportTrait;

    public function __construct(
        private readonly ShopService $shopService,
    ) {}

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        $shop = $this->vendorShop();

        abort_if($shop === null, 404);

        return $this->downloadOrQueueExport(
            report: VendorReportExports::VAT,
            parameters: [
                'from' => $request->startDate()->toDateString(),
                'to' => $request->endDate()->toDateString(),
                'search' => $request['search'],
                'shopId' => (int) $shop->id,
                'shopName' => (string) $shop->name,
            ],
            extension: $request->exportExtension(),
        );
    }

    private function vendorShop(): ?Model
    {
        return $this->shopService->findBy(params: ['seller_id' => auth('seller')->id()]);
    }
}
