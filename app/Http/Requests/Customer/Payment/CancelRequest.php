<?php

namespace App\Http\Requests\Customer\Payment;

use App\Http\Requests\BaseRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

class CancelRequest extends BaseRequest
{
    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'payment_id' => 'required|uuid',
        ];
    }

    public function messages(): array
    {
        return [
            'payment_id.required' => translate(':field is required', ['field' => translate('Payment request id')]),
            'payment_id.uuid' => translate(':field must be a valid UUID', ['field' => translate('Payment request id')]),
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(redirect()->route('payment-fail'));
    }
}
