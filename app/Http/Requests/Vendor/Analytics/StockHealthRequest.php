<?php

namespace App\Http\Requests\Vendor\Analytics;

use App\Enums\AnalyticsPeriod;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\Vendor\VendorStockHealthBuilder;
use Illuminate\Validation\Rule;

class StockHealthRequest extends FilterRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'business_module' => ['nullable', Rule::in([AnalyticsPeriod::ALL_MODULES, ...VendorStockHealthBuilder::LIST_MODULES])],
            'band' => ['nullable', Rule::in(VendorStockHealthBuilder::LIST_BANDS)],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'band.in' => translate('Choose low or out of stock'),
        ];
    }
}
