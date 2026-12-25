<?php

namespace App\Http\Requests\Customer\Cart;

use App\Http\Requests\BaseRequest;

class UpdateCartRequest extends BaseRequest
{
    public function rules(): array
    {
        if ($this->isApiRequest()) {
            return [
                'quantity' => 'required|integer|min:1',
            ];
        }

        return [
            'key' => 'required',
            'quantity' => 'required|integer|min:1',
        ];
    }

    public function messages(): array
    {
        return [
            'key.required' => translate(':field is required', ['field' => translate('Cart item')]),
            'quantity.required' => translate(':field is required', ['field' => translate('Quantity')]),
            'quantity.integer' => translate(':field must be a whole number', ['field' => translate('Quantity')]),
            'quantity.min' => translate(':field must be at least 1', ['field' => translate('Quantity')]),
        ];
    }
}
