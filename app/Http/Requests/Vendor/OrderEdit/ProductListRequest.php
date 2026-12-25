<?php

namespace App\Http\Requests\Vendor\OrderEdit;

use App\Http\Requests\BaseRequest;

class ProductListRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'min_price' => 'nullable|numeric|min:0',
            'max_price' => 'nullable|numeric|min:0',
            'currency_code' => 'nullable|string|max:10',
        ];
    }

    public function messages(): array
    {
        return [
            'min_price.numeric' => translate('Minimum price must be a number'),
            'min_price.min' => translate('Minimum price cannot be negative'),
            'max_price.numeric' => translate('Maximum price must be a number'),
            'max_price.min' => translate('Maximum price cannot be negative'),
            'currency_code.string' => translate('The selected currency could not be identified'),
            'currency_code.max' => translate('Please select a valid currency'),
        ];
    }
}
