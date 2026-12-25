<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty\FirebaseOtp;

use App\Http\Requests\BaseRequest;

class ConnectionTestRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'web_api_key' => 'required|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'web_api_key.required' => translate('Enter the web API key to test the connection'),
            'web_api_key.string' => translate('The web API key must be text'),
            'web_api_key.max' => translate('The web API key may not be longer than 500 characters'),
        ];
    }
}
