<?php

namespace App\Http\Requests\Customer\Category;

use App\Http\Requests\BaseRequest;

class FindWhatYouNeedRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'page' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'page.required' => translate('Please select a page'),
            'page.integer' => translate('The selected page is not valid'),
            'page.min' => translate('The selected page is not valid'),
        ];
    }
}
