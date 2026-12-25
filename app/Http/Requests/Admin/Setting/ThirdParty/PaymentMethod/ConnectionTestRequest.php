<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty\PaymentMethod;

use App\Http\Requests\Admin\Setting\ThirdParty\GatewayConnectionTestRequest;
use App\Services\New\PaymentGatewayConnectionService;
use Illuminate\Validation\Rule;

class ConnectionTestRequest extends GatewayConnectionTestRequest
{
    public function rules(): array
    {
        return [
            'gateway' => ['required', 'string', Rule::in(array_keys(PaymentGatewayConnectionService::CREDENTIAL_FIELDS))],
            'mode' => ['required', Rule::in([PaymentGatewayConnectionService::MODE_LIVE, PaymentGatewayConnectionService::MODE_TEST])],
        ] + $this->credentialRules();
    }

    public function messages(): array
    {
        return [
            'gateway.required' => translate('Choose a payment gateway to test'),
            'gateway.string' => translate('Choose a payment gateway to test'),
            'gateway.in' => translate('This payment gateway cannot be tested here'),
            'mode.required' => translate('Choose live or test mode to test the connection'),
            'mode.in' => translate('Choose live or test mode to test the connection'),
        ] + $this->credentialMessages();
    }

    protected function credentialFieldMap(): array
    {
        return PaymentGatewayConnectionService::CREDENTIAL_FIELDS;
    }
}
