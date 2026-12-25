<?php

namespace App\Http\Requests\Admin\Report\LedgerOutbox;

use App\Http\Requests\BaseRequest;

class FilterRequest extends BaseRequest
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
            'searchValue.string' => translate('Enter a valid search term'),
            'searchValue.max' => translate('The search term may not be longer than 255 characters'),
            'page.integer' => translate('Select a valid page'),
            'page.min' => translate('Select a valid page'),
        ];
    }
}
