<?php

namespace App\Http\Requests\Admin\People\WithdrawMethod;

use App\Http\Requests\BaseRequest;

class StatusUpdateRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    protected function prepareForValidation(): void
    {
        $this->merge(['status' => (int) $this->boolean('status')]);
    }

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Choose a valid withdraw method'),
            'id.integer' => translate('Choose a valid withdraw method'),
            'id.min' => translate('Choose a valid withdraw method'),
            'status.required' => translate('This setting can only be turned on or off'),
            'status.boolean' => translate('This setting can only be turned on or off'),
        ];
    }
}
