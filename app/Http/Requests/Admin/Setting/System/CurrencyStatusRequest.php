<?php

namespace App\Http\Requests\Admin\Setting\System;

use App\Http\Requests\BaseRequest;

class CurrencyStatusRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'id' => 'required|integer',
            'status' => 'nullable|in:0,1',
            'searchValue' => 'nullable|string',
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Currency is required'),
            'id.integer' => translate('Currency not found'),
            'status.in' => translate('Select a valid status'),
            'searchValue.string' => translate('Search must be text'),
        ];
    }
}
