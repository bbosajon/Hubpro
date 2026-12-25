<?php

namespace App\Http\Requests\Vendor\Analytics;

use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\Vendor\VendorExpenseReportBuilder;
use Illuminate\Validation\Rule;

class ExpenseListRequest extends FilterRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'type' => ['nullable', Rule::in(VendorExpenseReportBuilder::LIST_TYPES)],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'type.in' => translate('Choose a valid expense type'),
        ];
    }
}
