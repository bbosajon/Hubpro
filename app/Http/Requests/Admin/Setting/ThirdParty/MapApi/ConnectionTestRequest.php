<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty\MapApi;

use App\Http\Requests\BaseRequest;

class ConnectionTestRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'map_api_key_server' => 'required|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'map_api_key_server.required' => translate('Enter the server key to test the connection'),
            'map_api_key_server.string' => translate('The server key must be text'),
            'map_api_key_server.max' => translate('The server key may not be longer than 500 characters'),
        ];
    }
}
