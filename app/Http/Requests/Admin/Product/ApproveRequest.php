<?php

namespace App\Http\Requests\Admin\Product;

use App\Http\Requests\BaseRequest;

class ApproveRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Please select a product request to approve.'),
            'id.integer' => translate('Please select a product request to approve.'),
        ];
    }
}
