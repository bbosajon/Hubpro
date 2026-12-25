<?php

namespace App\Http\Requests\Customer\Wallet;

use App\Http\Requests\BaseRequest;
use App\Services\New\LoyaltyPointTransactionService;
use Illuminate\Validation\Rule;

class LoyaltyPointListRequest extends BaseRequest
{
    private const TYPE_ALL = 'all';

    protected function prepareForValidation(): void
    {
        $this->clampListLimit();
    }

    public function rules(): array
    {
        if ($this->isApiRequest()) {
            return [
                'limit' => 'required',
                'offset' => 'required',
            ];
        }

        return [
            'type' => ['nullable', 'string', Rule::in([
                self::TYPE_ALL,
                LoyaltyPointTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
                LoyaltyPointTransactionService::TRANSACTION_TYPE_POINT_TO_WALLET,
                LoyaltyPointTransactionService::TRANSACTION_TYPE_REFUND_ORDER,
            ])],
            'types' => 'nullable|array',
            'transaction_range' => 'nullable|string',
        ];
    }

    public function messages(): array
    {
        return [
            'limit.required' => translate('The limit is required'),
            'offset.required' => translate('The offset is required'),
            'type.string' => translate('Please select valid transaction types'),
            'type.in' => translate('Please select valid transaction types'),
            'types.array' => translate('Please select valid transaction types'),
            'transaction_range.string' => translate('Invalid date range format'),
        ];
    }
}
