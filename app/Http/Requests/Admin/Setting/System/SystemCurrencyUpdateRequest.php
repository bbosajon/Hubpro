<?php

namespace App\Http\Requests\Admin\Setting\System;

use App\Http\Requests\BaseRequest;

class SystemCurrencyUpdateRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'default_currency_id' => 'required|integer',
            'exchange_rate' => 'nullable|array',
            'exchange_rate.*' => 'required|numeric|gt:0',
        ];
    }

    public function messages(): array
    {
        return [
            'default_currency_id.required' => translate('Currency is required'),
            'default_currency_id.integer' => translate('Currency not found'),
            'exchange_rate.array' => translate('Exchange rates must be a list'),
            'exchange_rate.*.required' => translate('Exchange rate cannot be zero'),
            'exchange_rate.*.numeric' => translate('Currency exchange rate must be a number'),
            'exchange_rate.*.gt' => translate('Exchange rate cannot be zero'),
        ];
    }
}
