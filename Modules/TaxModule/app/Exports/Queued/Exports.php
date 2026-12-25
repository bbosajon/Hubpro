<?php

namespace Modules\TaxModule\app\Exports\Queued;

use App\Enums\BusinessModule;
use Illuminate\Support\Collection;
use Modules\TaxModule\app\Exports\TaxVatExport;
use Modules\TaxModule\app\Services\New\TaxService;
use Modules\TaxModule\app\Traits\VatTaxConfiguration;

class Exports
{
    use VatTaxConfiguration;

    public const REPORT_PREFIX = 'vat-tax-list-';

    private const FILE_NAME = 'TaxList';

    public function reports(): array
    {
        $reports = [];

        foreach (BusinessModule::values() as $businessModule) {
            $reports[self::REPORT_PREFIX.$businessModule] = [
                'title' => translate('VAT/TAX list'),
                'module' => $businessModule,
                'file_name' => self::FILE_NAME,
                'count' => fn (array $parameters): int => app(TaxService::class)->count(
                    filters: $this->taxFilters(parameters: $parameters),
                    searchValue: $parameters['searchValue'] ?? null,
                ),
                'build' => fn (array $parameters): TaxVatExport => new TaxVatExport([
                    'data' => $this->taxList(parameters: $parameters),
                    'search' => $parameters['searchValue'] ?? null,
                ]),
            ];
        }

        return $reports;
    }

    private function taxList(array $parameters): Collection
    {
        return app(TaxService::class)->getList(
            searchValue: $parameters['searchValue'] ?? null,
            dataLimit: 'all',
            filters: $this->taxFilters(parameters: $parameters),
            sortBy: TaxService::SORT_LATEST,
        );
    }

    private function taxFilters(array $parameters): array
    {
        return ['business_module' => $parameters['business_module']] + self::getCountryFilters($parameters['country_code'] ?? null);
    }
}
