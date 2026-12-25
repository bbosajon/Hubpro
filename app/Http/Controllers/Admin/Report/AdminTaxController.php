<?php

namespace App\Http\Controllers\Admin\Report;

use App\Exports\Queued\AdminReportExports;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Report\Tax\DetailsRequest;
use App\Http\Requests\Admin\Report\Tax\FilterRequest;
use App\Services\New\TaxReportService;
use App\Traits\QueuedExportTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Modules\TaxModule\app\Services\New\TaxService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AdminTaxController extends Controller
{
    use QueuedExportTrait;

    private const DETAILS_PER_PAGE = 10;

    public function __construct(
        private readonly TaxReportService $taxReportService,
        private readonly TaxService $taxService,
    ) {}

    public function exportList(FilterRequest $request): BinaryFileResponse|RedirectResponse
    {
        return $this->downloadOrQueueExport(
            report: AdminReportExports::ADMIN_TAX,
            parameters: $this->reportParameters(request: $request),
            extension: $this->exportExtension(exportType: $request['export_type']),
        );
    }

    public function details(DetailsRequest $request): View
    {
        [$startDate, $endDate] = $request->dateRange();

        return view('admin-views.report.admin-tax-details', [
            ...$this->sourceDetails(request: $request),
            'sourceLabels' => $this->getSourceLabels(),
            'transactions' => $this->taxReportService->getAdminTaxSourceTransactions(
                source: $request['source'],
                from: $startDate,
                to: $endDate,
                searchValue: $request['search'],
                dataLimit: self::DETAILS_PER_PAGE,
                page: $request['page'],
            )->withQueryString(),
        ]);
    }

    public function exportDetails(DetailsRequest $request): BinaryFileResponse|RedirectResponse
    {
        $this->sourceDetails(request: $request);

        return $this->downloadOrQueueExport(
            report: AdminReportExports::ADMIN_TAX_DETAILS,
            parameters: $this->reportParameters(request: $request) + ['source' => $request['source']],
            extension: $this->exportExtension(exportType: $request['export_type']),
        );
    }

    private function sourceDetails(DetailsRequest $request): array
    {
        [$startDate, $endDate] = $request->dateRange();

        $details = $this->taxReportService->getAdminTaxSourceDetails(
            source: $request['source'],
            canGenerateReport: $request->canGenerateReport(),
            from: $startDate,
            to: $endDate,
            taxes: $this->selectedTaxes(request: $request),
            calculateTaxOn: $request->calculateTaxOn(),
            taxRateIds: $request->taxRateIds(),
            orderCommissionTaxIds: $request->orderCommissionTaxIds(),
            deliveryChargeTaxIds: $request->deliveryChargeTaxIds(),
            searchValue: $request['search'],
        );

        abort_if($details === null, 404);

        return $details;
    }

    private function selectedTaxes(FilterRequest $request): Collection
    {
        return $this->taxService->getList(
            dataLimit: 'all',
            filters: $this->taxReportService->getTaxFilters(
                taxRateIds: $request->taxRateIds(),
                orderCommissionTaxIds: $request->orderCommissionTaxIds(),
                deliveryChargeTaxIds: $request->deliveryChargeTaxIds(),
            ),
            sortBy: TaxService::SORT_OLDEST_ID,
        );
    }

    private function reportParameters(FilterRequest $request): array
    {
        [$startDate, $endDate] = $request->dateRange();

        return [
            'from' => $startDate->toIso8601String(),
            'to' => $endDate->toIso8601String(),
            'search' => $request['search'],
            'canGenerateReport' => $request->canGenerateReport(),
            'calculateTaxOn' => $request->calculateTaxOn(),
            'taxRateIds' => $request->taxRateIds(),
            'orderCommissionTaxIds' => $request->orderCommissionTaxIds(),
            'deliveryChargeTaxIds' => $request->deliveryChargeTaxIds(),
        ];
    }

    /** @return array<string, string> */
    private function getSourceLabels(): array
    {
        return [
            TaxReportService::SOURCE_ADMIN_COMMISSION => translate('Admin Commission'),
            TaxReportService::SOURCE_DELIVERY_CHARGE => translate('Delivery Charge'),
        ];
    }
}
