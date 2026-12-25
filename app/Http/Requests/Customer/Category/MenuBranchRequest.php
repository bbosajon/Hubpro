<?php

namespace App\Http\Requests\Customer\Category;

use App\Http\Requests\BaseRequest;

class MenuBranchRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Please select a category'),
            'id.integer' => translate('The selected category is not valid'),
            'id.min' => translate('The selected category is not valid'),
        ];
    }
}
