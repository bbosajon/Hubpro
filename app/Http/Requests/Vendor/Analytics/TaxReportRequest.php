<?php

namespace App\Http\Requests\Vendor\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Http\Requests\BaseRequest;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\TaxReportService;
use App\Traits\ReportPageRedirectTrait;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class TaxReportRequest extends BaseRequest
{
    use ReportPageRedirectTrait;

    public const MODULES = [BusinessModule::RETAIL, BusinessModule::WHOLESALE];

    public function rules(): array
    {
        return [
            'generate' => ['nullable', 'boolean'],
            'date_range_type' => ['nullable', Rule::in(TaxReportService::DATE_RANGE_TYPES)],
            'from' => ['nullable', 'required_if:date_range_type,'.TaxReportService::DATE_RANGE_CUSTOM, 'date'],
            'to' => ['nullable', 'required_if:date_range_type,'.TaxReportService::DATE_RANGE_CUSTOM, 'date', 'after_or_equal:from'],
            'business_module' => ['nullable', Rule::in([AnalyticsPeriod::ALL_MODULES, ...self::MODULES])],
            'group_by' => ['nullable', Rule::in(OrderDetailAnalyticsService::TAX_GROUPS)],
            'reports_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'generate.boolean' => translate('Choose a valid action'),
            'date_range_type.in' => translate('Choose a valid date range'),
            'from.required_if' => translate('Select a start date for the custom date range'),
            'from.date' => translate('Enter a valid start date'),
            'to.required_if' => translate('Select an end date for the custom date range'),
            'to.date' => translate('Enter a valid end date'),
            'to.after_or_equal' => translate('The end date must be on or after the start date'),
            'business_module.in' => translate('Choose a valid business module'),
            'group_by.in' => translate('Group the report by month or by category'),
            'reports_page.integer' => translate('Choose a valid page'),
            'reports_page.min' => translate('Choose a valid page'),
        ];
    }

    public function isGenerating(): bool
    {
        return (bool) $this->validated('generate');
    }

    public function dateRangeType(): string
    {
        return $this->validated('date_range_type') ?? TaxReportService::DATE_RANGE_THIS_FISCAL_YEAR;
    }

    public function dateRange(): array
    {
        if ($this->dateRangeType() === TaxReportService::DATE_RANGE_CUSTOM && $this->validated('from') && $this->validated('to')) {
            return [Carbon::parse($this->validated('from'))->startOfDay(), Carbon::parse($this->validated('to'))->endOfDay()];
        }

        return [Carbon::now()->startOfYear(), Carbon::now()->endOfDay()];
    }

    public function businessModule(): ?string
    {
        $module = $this->validated('business_module') ?? AnalyticsPeriod::ALL_MODULES;

        if ($module !== AnalyticsPeriod::ALL_MODULES) {
            return $module;
        }

        $permitted = $this->permittedModules();

        return count($permitted) === 1 ? $permitted[0] : null;
    }

    public function permittedModules(): array
    {
        return array_values(array_intersect(self::MODULES, array_keys(businessModuleManager()->permittedBusinessModules())));
    }

    public function hasModuleChoice(): bool
    {
        return count($this->permittedModules()) > 1;
    }

    public function groupBy(): string
    {
        return $this->validated('group_by') ?? OrderDetailAnalyticsService::TAX_GROUP_MONTH;
    }
}
