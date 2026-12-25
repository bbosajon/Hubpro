<?php

namespace Modules\Courier\app\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class RecordCodRemittanceRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'consignment_id' => ['required', 'string', 'max:191'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'remitted_at' => ['nullable', 'date', 'before_or_equal:now'],
        ];
    }

    public function messages(): array
    {
        return [
            'consignment_id.required' => translate('The shipment could not be identified'),
            'consignment_id.string' => translate('The shipment could not be identified'),
            'consignment_id.max' => translate('The shipment could not be identified'),
            'amount.required' => translate('Enter the amount the delivery partner paid you'),
            'amount.numeric' => translate('The received amount must be a number'),
            'amount.gt' => translate('The received amount must be more than zero'),
            'remitted_at.date' => translate('Enter a valid received date'),
            'remitted_at.before_or_equal' => translate('The received date can not be in the future'),
        ];
    }
}
