<?php

namespace App\Http\Requests\Admin\Setting\System;

use App\Http\Requests\BaseRequest;

class EmailTemplateStatusUpdateRequest extends BaseRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['status' => (int) $this->boolean('status')]);
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.required' => translate('This setting can only be turned on or off'),
            'status.boolean' => translate('This setting can only be turned on or off'),
        ];
    }
}
