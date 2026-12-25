<?php

namespace App\Http\Requests\Admin\Wallet;

use App\Http\Requests\BaseRequest;
use App\Services\New\Ledger\LedgerPostingService;
use Illuminate\Validation\Rule;

class AddFundRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        return [
            'customer_id' => 'required|exists:users,id',
            'amount' => 'required|numeric|min:.01|max:10000000',
            'reference' => ['required', 'string', 'max:30', Rule::notIn([LedgerPostingService::REFERENCE_EARNED_BY_REFERRAL])],
        ];
    }

    public function messages(): array
    {
        return [
            'customer_id.required' => translate('Select a customer to add fund'),
            'customer_id.exists' => translate('The selected customer does not exist'),
            'amount.required' => translate('Amount field is required'),
            'amount.numeric' => translate('The amount must be a number'),
            'amount.min' => translate('The amount must be at least 0.01'),
            'amount.max' => translate('The amount cannot exceed 10000000'),
            'reference.required' => translate('Enter the reason for adding this fund'),
            'reference.string' => translate('Enter the reason for adding this fund'),
            'reference.max' => translate('The reason can be at most 30 characters'),
            'reference.not_in' => translate('This reason is reserved for referral rewards. Enter a different reason.'),
        ];
    }
}
