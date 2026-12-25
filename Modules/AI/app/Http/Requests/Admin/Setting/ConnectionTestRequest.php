<?php

namespace Modules\AI\app\Http\Requests\Admin\Setting;

use App\Http\Requests\BaseRequest;

class ConnectionTestRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'api_key' => 'required|string|max:500',
            'organization_id' => 'nullable|string|max:255',
        ];
    }

    public function messages(): array
    {
        return [
            'api_key.required' => translate('Enter the API key to test the connection'),
            'api_key.string' => translate('The API key must be text'),
            'api_key.max' => translate('The API key may not be longer than 500 characters'),
            'organization_id.string' => translate('The organization ID must be text'),
            'organization_id.max' => translate('The organization ID may not be longer than 255 characters'),
        ];
    }
}
