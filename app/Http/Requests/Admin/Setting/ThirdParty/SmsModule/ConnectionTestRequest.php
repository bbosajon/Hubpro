<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty\SmsModule;

use App\Http\Requests\Admin\Setting\ThirdParty\GatewayConnectionTestRequest;
use App\Services\New\SmsGatewayConnectionService;
use Illuminate\Validation\Rule;

class ConnectionTestRequest extends GatewayConnectionTestRequest
{
    public function rules(): array
    {
        return [
            'gateway' => ['required', 'string', Rule::in(array_keys(SmsGatewayConnectionService::CREDENTIAL_FIELDS))],
        ] + $this->credentialRules();
    }

    public function messages(): array
    {
        return [
            'gateway.required' => translate('Choose an SMS gateway to test'),
            'gateway.string' => translate('Choose an SMS gateway to test'),
            'gateway.in' => translate('This SMS gateway cannot be tested here'),
        ] + $this->credentialMessages();
    }

    protected function credentialFieldMap(): array
    {
        return SmsGatewayConnectionService::CREDENTIAL_FIELDS;
    }
}
