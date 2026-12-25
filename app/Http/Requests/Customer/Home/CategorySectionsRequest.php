<?php

namespace App\Http\Requests\Customer\Home;

use App\Http\Requests\BaseRequest;

class CategorySectionsRequest extends BaseRequest
{
    private const MAX_PAGE = 10000;

    public function rules(): array
    {
        return [
            'page' => ['required', 'integer', 'min:2', 'max:'.self::MAX_PAGE],
        ];
    }

    public function messages(): array
    {
        return [
            'page.required' => translate('Please select a page'),
            'page.integer' => translate('The selected page is not valid'),
            'page.min' => translate('The selected page is not valid'),
            'page.max' => translate('The selected page is not valid'),
        ];
    }
}
