<?php

namespace App\Http\Requests\Admin\Erp;

use App\Http\Requests\BaseRequest;

class ConnectionTestRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'webhook_url' => 'required|url|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'webhook_url.required' => translate('Webhook url is required'),
            'webhook_url.url' => translate('Please provide a valid webhook url'),
            'webhook_url.max' => translate('Webhook url may not be greater than 500 characters'),
        ];
    }
}
