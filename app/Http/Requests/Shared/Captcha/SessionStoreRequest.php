<?php

namespace App\Http\Requests\Shared\Captcha;

use App\Http\Requests\BaseRequest;
use App\Services\New\RecaptchaService;
use Illuminate\Validation\Rule;

class SessionStoreRequest extends BaseRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'sessionKey' => ['required', 'string', Rule::in(RecaptchaService::CAPTCHA_SESSION_KEYS)],
        ];
    }

    public function messages(): array
    {
        return [
            'sessionKey.required' => translate('Captcha session key is required'),
            'sessionKey.in' => translate('Captcha session key is invalid'),
            'sessionKey.string' => translate('Captcha session key is invalid'),
        ];
    }

    protected function wantsJsonErrorResponse(): bool
    {
        return true;
    }
}
