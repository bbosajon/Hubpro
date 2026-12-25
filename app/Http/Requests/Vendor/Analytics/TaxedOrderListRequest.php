<?php

namespace App\Http\Requests\Vendor\Analytics;

use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\Vendor\VendorTaxReportBuilder;
use Illuminate\Validation\Rule;

class TaxedOrderListRequest extends FilterRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'tax_type' => ['nullable', Rule::in(VendorTaxReportBuilder::LIST_TAX_TYPES)],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'tax_type.in' => translate('Choose added at checkout or included in price'),
        ];
    }
}
