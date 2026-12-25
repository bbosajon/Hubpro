<?php

namespace App\Http\Requests\Vendor\Review;

use App\Http\Requests\BaseRequest;

class StatusUpdateRequest extends BaseRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['id' => $this->route('id')]);
    }

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'in:0,1'],
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Choose a review'),
            'id.integer' => translate('Choose a valid review'),
            'id.min' => translate('Choose a valid review'),
            'status.required' => translate('Choose a review status'),
            'status.in' => translate('Choose a valid review status'),
        ];
    }
}
