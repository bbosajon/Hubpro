<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty\Firebase;

use App\Http\Requests\BaseRequest;

class ConnectionTestRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'push_notification_key' => 'required|json',
            'projectId' => 'nullable|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'push_notification_key.required' => translate('Paste the service account content to test the connection'),
            'push_notification_key.json' => translate('The service account content must be valid json'),
            'projectId.string' => translate('The project ID must be text'),
            'projectId.max' => translate('The project ID may not be longer than 500 characters'),
        ];
    }
}
