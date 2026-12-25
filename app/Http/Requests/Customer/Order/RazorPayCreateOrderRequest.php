<?php

namespace App\Http\Requests\Customer\Order;

use App\Http\Requests\BaseRequest;
use Illuminate\Contracts\Validation\ValidationRule;

class RazorPayCreateOrderRequest extends BaseRequest
{
    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'payment_request_id' => 'required|uuid',
        ];
    }

    public function messages(): array
    {
        return [
            'payment_request_id.required' => translate(':field is required', ['field' => translate('Payment request id')]),
            'payment_request_id.uuid' => translate(':field must be a valid UUID', ['field' => translate('Payment request id')]),
        ];
    }
}
