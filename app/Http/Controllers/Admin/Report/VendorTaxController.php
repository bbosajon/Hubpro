<?php

namespace App\Http\Controllers\Admin\Report;

use App\Exports\Queued\AdminReportExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Report\VendorTax\DetailsRequest;
use App\Http\Requests\Admin\Report\VendorTax\FilterRequest;
use App\Services\New\ShopService;
use App\Services\New\TaxReportService;
use App\Traits\QueuedExportTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class VendorTaxController extends Controller
{
    use QueuedExportTrait;

    private const SHOP_OPTION_LIMIT = 20;

    private const SHOP_RELATIONS = ['seller'];

    public function __construct(
        private readonly TaxReportService $taxReportService,
        private readonly ShopService $shopService,
    ) {}

    public function getShopOptionSearch(Request $request): JsonResponse
    {
        $shops = $this->shopService->getList(
            searchValue: $request['searchValue'],
            dataLimit: self::SHOP_OPTION_LIMIT,
            filters: [ShopService::FILTER_SELLER_APPROVED => true],
            sortBy: ShopService::SORT_NAME_ASC,
        );

        return response()->json(collect($shops->items())->map(fn (Model $shop): array => [
            'id' => $shop->id,
            'text' => $shop->name,
        ])->values());
    }

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminReportExports::VENDOR_TAX,
            parameters: $this->reportParameters(request: $request),
            extension: $this->exportExtension(exportType: $request['export_type']),
        );
    }

    public function exportDetails(DetailsRequest $request): BinaryFileResponse|RedirectResponse
    {
        $summary = $this->shopDetails(request: $request);

        return $this->downloadOrQueueExport(
            report: AdminReportExports::VENDOR_TAX_DETAILS,
            parameters: $this->reportParameters(request: $request) + ['shopName' => $summary['shop']['name']],
            extension: $this->exportExtension(exportType: $request['export_type']),
        );
    }

    private function shopDetails(DetailsRequest $request): array
    {
        [$startDate, $endDate] = $request->dateRange();
        $shop = $this->shopService->find(id: $request->shopId(), relations: self::SHOP_RELATIONS);

        abort_if($shop === null, 404);

        return $this->taxReportService->getVendorTaxDetails(shop: $shop, from: $startDate, to: $endDate, searchValue: $request['search']);
    }

    private function reportParameters(FilterRequest $request): array
    {
        [$startDate, $endDate] = $request->dateRange();

        return [
            'from' => $startDate->toIso8601String(),
            'to' => $endDate->toIso8601String(),
            'search' => $request['search'],
            'shopId' => $request->shopId(),
        ];
    }
}
