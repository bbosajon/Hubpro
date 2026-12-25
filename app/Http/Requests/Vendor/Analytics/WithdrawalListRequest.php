<?php

namespace App\Http\Requests\Vendor\Analytics;

use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\Vendor\VendorWithdrawalReportBuilder;
use Illuminate\Validation\Rule;

class WithdrawalListRequest extends FilterRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'status' => ['nullable', Rule::in(VendorWithdrawalReportBuilder::statuses())],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'status.in' => translate('Choose a valid status'),
        ];
    }
}
