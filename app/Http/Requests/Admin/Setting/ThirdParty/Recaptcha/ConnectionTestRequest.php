<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty\Recaptcha;

use App\Http\Requests\BaseRequest;
use App\Services\New\RecaptchaService;
use Illuminate\Validation\Rule;

class ConnectionTestRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'site_key' => 'nullable|string|max:500',
            'secret_key' => 'required|string|max:500',
            'browser_probe_status' => ['nullable', Rule::in([RecaptchaService::BROWSER_PROBE_PASSED, RecaptchaService::BROWSER_PROBE_FAILED])],
            'browser_probe_token' => 'nullable|string|max:4000',
        ];
    }

    public function messages(): array
    {
        return [
            'secret_key.required' => translate('Enter the secret key to test the connection'),
            'secret_key.string' => translate('The secret key must be text'),
            'secret_key.max' => translate('The secret key may not be longer than 500 characters'),
            'browser_probe_status.in' => translate('The site key check did not finish. Try again.'),
            'browser_probe_token.string' => translate('The site key check did not finish. Try again.'),
            'browser_probe_token.max' => translate('The site key check did not finish. Try again.'),
        ];
    }
}
