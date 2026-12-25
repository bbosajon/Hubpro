<?php

namespace App\Http\Requests\Customer\RestockRequest;

use App\Http\Requests\BaseRequest;

class ListRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'searchValue' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'searchValue.string' => translate('Please enter a valid search keyword'),
            'searchValue.max' => translate('The search keyword may not be greater than 255 characters'),
            'page.integer' => translate('Please select a valid page'),
            'page.min' => translate('Please select a valid page'),
        ];
    }
}
