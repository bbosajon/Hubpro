<?php

namespace App\Http\Requests\Admin\Setting\System;

use App\Http\Requests\BaseRequest;

class CurrencyDeleteRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'id' => 'required|integer',
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Currency is required'),
            'id.integer' => translate('Currency not found'),
        ];
    }
}
