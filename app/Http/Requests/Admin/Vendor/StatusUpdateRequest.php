<?php

namespace App\Http\Requests\Admin\Vendor;

use App\Enums\VendorStatus;
use App\Http\Requests\BaseRequest;
use Illuminate\Validation\Rule;

class StatusUpdateRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'string', Rule::in(VendorStatus::adminDecisions())],
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Vendor not found It may be deleted'),
            'id.integer' => translate('Vendor not found It may be deleted'),
            'id.min' => translate('Vendor not found It may be deleted'),
            'status.required' => translate('Choose a vendor status'),
            'status.string' => translate('Choose a valid vendor status'),
            'status.in' => translate('Choose a valid vendor status'),
        ];
    }
}
