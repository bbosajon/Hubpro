<?php

namespace App\Http\Requests\Customer\Cart;

use App\Http\Requests\BaseRequest;

class AddToCartRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'id' => 'required',
            'quantity' => 'required|integer|min:1',
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate(':field is required', ['field' => translate('Product')]),
            'quantity.required' => translate(':field is required', ['field' => translate('Quantity')]),
            'quantity.integer' => translate(':field must be a whole number', ['field' => translate('Quantity')]),
            'quantity.min' => translate(':field must be at least 1', ['field' => translate('Quantity')]),
        ];
    }
}
