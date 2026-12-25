<?php

namespace App\Http\Requests\Shared\DeliveryMan;

use App\Http\Requests\BaseRequest;

class StatusUpdateRequest extends BaseRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->isApiRequest()) {
            $this->merge(['status' => (int) $this->boolean('status')]);
        }
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'boolean'],
            'id' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.required' => translate('Send whether the delivery man is active or inactive'),
            'status.boolean' => translate('This setting can only be turned on or off'),
            'id.integer' => translate('Choose a valid delivery man'),
            'id.min' => translate('Choose a valid delivery man'),
        ];
    }
}
