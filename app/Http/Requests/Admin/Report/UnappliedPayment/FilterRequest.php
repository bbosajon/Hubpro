<?php

namespace App\Http\Requests\Admin\Report\UnappliedPayment;

use App\Http\Requests\BaseRequest;
use App\Services\New\PaymentRequestService;
use Illuminate\Validation\Rule;

class FilterRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'searchValue' => ['nullable', 'string', 'max:255'],
            PaymentRequestService::FILTER_REFUND_STATUS => ['nullable', 'string', Rule::in(PaymentRequestService::REFUND_STATUSES)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'searchValue.string' => translate('Enter a valid search term'),
            'searchValue.max' => translate('The search term may not be longer than 255 characters'),
            PaymentRequestService::FILTER_REFUND_STATUS.'.string' => translate('Select a valid refund status'),
            PaymentRequestService::FILTER_REFUND_STATUS.'.in' => translate('Select a valid refund status'),
            'page.integer' => translate('Select a valid page'),
            'page.min' => translate('Select a valid page'),
        ];
    }

    public function refundStatus(): string
    {
        return $this->validated(PaymentRequestService::FILTER_REFUND_STATUS) ?? PaymentRequestService::REFUND_STATUS_AWAITING;
    }
}
