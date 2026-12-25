<?php

namespace App\Http\Requests\Shared\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Enums\BusinessModule;
use App\Enums\LedgerEvent;
use App\Http\Requests\BaseRequest;
use App\Traits\ReportPageRedirectTrait;
use Illuminate\Validation\Rule;

class FilterRequest extends BaseRequest
{
    use ReportPageRedirectTrait;

    public function rules(): array
    {
        return [
            'period' => ['nullable', Rule::in(AnalyticsPeriod::values())],
            'from' => ['nullable', 'required_if:period,'.AnalyticsPeriod::CUSTOM, 'date'],
            'to' => ['nullable', 'required_if:period,'.AnalyticsPeriod::CUSTOM, 'date', 'after_or_equal:from'],
            'business_module' => ['nullable', Rule::in(array_merge([AnalyticsPeriod::ALL_MODULES], BusinessModule::values()))],
            'interval' => ['nullable', Rule::in(AnalyticsPeriod::intervals())],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string', 'alpha_dash', 'max:40'],
            'direction' => ['nullable', Rule::in([AnalyticsPeriod::SORT_ASC, AnalyticsPeriod::SORT_DESC])],
            'ranking' => ['nullable', Rule::in([AnalyticsPeriod::RANK_BY_SALES, AnalyticsPeriod::RANK_BY_QUANTITY])],
            'page' => ['nullable', 'integer', 'min:1'],
            'scope' => ['nullable', Rule::in([AnalyticsPeriod::SCOPE_ALL, AnalyticsPeriod::SCOPE_ADMIN, AnalyticsPeriod::SCOPE_VENDOR])],
            'status' => ['nullable', 'string', 'alpha_dash', 'max:40'],
            'type' => ['nullable', Rule::in(array_keys(LedgerEvent::labels()))],
            'category' => ['nullable', Rule::in(array_keys(LedgerEvent::CATEGORIES))],
        ];
    }

    public function messages(): array
    {
        return [
            'period.in' => translate('Choose a valid date range'),
            'from.required_if' => translate('Select a start date for the custom date range'),
            'from.date' => translate('Enter a valid start date'),
            'to.required_if' => translate('Select an end date for the custom date range'),
            'to.date' => translate('Enter a valid end date'),
            'to.after_or_equal' => translate('The end date must be on or after the start date'),
            'business_module.in' => translate('Choose a valid business module'),
            'interval.in' => translate('Choose a valid interval'),
            'search.max' => translate('Search text can be at most 100 characters'),
            'sort.alpha_dash' => translate('Choose a valid column to sort by'),
            'sort.max' => translate('Choose a valid column to sort by'),
            'direction.in' => translate('Choose ascending or descending order'),
            'ranking.in' => translate('Rank by sales or by quantity'),
            'page.integer' => translate('Choose a valid page'),
            'page.min' => translate('Choose a valid page'),
            'scope.in' => translate('Choose all, admin or vendor'),
            'status.alpha_dash' => translate('Choose a valid status'),
            'status.max' => translate('Choose a valid status'),
            'type.in' => translate('Choose a valid transaction type'),
            'category.in' => translate('Choose a valid transaction category'),
        ];
    }

    public function period(): string
    {
        return $this->validated('period') ?? AnalyticsPeriod::LAST_30_DAYS;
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
        return array_values(array_diff(array_keys(businessModuleManager()->permittedBusinessModules()), $this->excludedModules()));
    }

    public function hasModuleChoice(): bool
    {
        return count($this->permittedModules()) > 1;
    }

    public function excludedModules(): array
    {
        return [];
    }

    public function sortDirection(): string
    {
        return $this->validated('direction') ?? AnalyticsPeriod::SORT_DESC;
    }

    public function scope(): string
    {
        return $this->validated('scope') ?? AnalyticsPeriod::SCOPE_ALL;
    }

    public function ranking(): string
    {
        return $this->validated('ranking') ?? AnalyticsPeriod::RANK_BY_SALES;
    }
}
