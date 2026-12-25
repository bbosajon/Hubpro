<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty\Mail;

use App\Http\Requests\BaseRequest;

class ConnectionTestRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        return [
            'host' => 'required|string|max:255',
            'port' => 'required|integer|between:1,65535',
            'encryption' => 'nullable|string|max:20',
            'username' => 'required|string|max:255',
            'password' => 'required|string|max:500',
        ];
    }

    public function messages(): array
    {
        return [
            'host.required' => translate('Enter the mailer host to test the connection'),
            'host.string' => translate('The mailer host must be text'),
            'host.max' => translate('The mailer host may not be longer than 255 characters'),
            'port.required' => translate('Enter the port to test the connection'),
            'port.integer' => translate('The port must be a number'),
            'port.between' => translate('Enter a valid port number'),
            'encryption.string' => translate('The encryption must be text'),
            'encryption.max' => translate('The encryption may not be longer than 20 characters'),
            'username.required' => translate('Enter the username to test the connection'),
            'username.string' => translate('The username must be text'),
            'username.max' => translate('The username may not be longer than 255 characters'),
            'password.required' => translate('Enter the password to test the connection'),
            'password.string' => translate('The password must be text'),
            'password.max' => translate('The password may not be longer than 500 characters'),
        ];
    }
}
