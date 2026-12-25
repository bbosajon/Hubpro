<?php

namespace App\Http\Requests\Admin\Report\UnappliedPayment;

use App\Http\Requests\BaseRequest;

class MarkRefundedRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'id' => ['required', 'string', 'max:64'],
            'refund_reference' => ['required', 'string', 'max:191'],
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Select a payment to mark as refunded'),
            'id.string' => translate('Select a valid payment'),
            'id.max' => translate('Select a valid payment'),
            'refund_reference.required' => translate('Enter the refund reference'),
            'refund_reference.string' => translate('Refund reference must be text'),
            'refund_reference.max' => translate('Refund reference may not be longer than 191 characters'),
        ];
    }
}
