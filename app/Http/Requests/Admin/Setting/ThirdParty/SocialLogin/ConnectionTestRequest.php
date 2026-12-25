<?php

namespace App\Http\Requests\Admin\Setting\ThirdParty\SocialLogin;

use App\Http\Requests\BaseRequest;
use App\Services\New\SocialProfileService;
use Closure;
use Illuminate\Validation\Rule;

class ConnectionTestRequest extends BaseRequest
{
    private const APPLE_KEY_EXTENSION = 'p8';

    protected $stopOnFirstFailure = true;

    protected function prepareForValidation(): void
    {
        $this->merge(['service' => (string) $this->route('service')]);
    }

    public function rules(): array
    {
        return [
            'service' => ['required', Rule::in(SocialProfileService::mediums())],
            'client_id' => 'required|string|max:500',
            'client_secret' => ['nullable', 'string', 'max:500', Rule::requiredIf($this->isAppleLogin() === false)],
            'team_id' => ['nullable', 'string', 'max:500', Rule::requiredIf($this->isAppleLogin())],
            'key_id' => ['nullable', 'string', 'max:500', Rule::requiredIf($this->isAppleLogin())],
            'redirect_url' => ['nullable', 'string', 'max:500', Rule::requiredIf($this->isAppleLogin())],
            'service_file' => [
                'nullable',
                Rule::requiredIf($this->isAppleLogin()),
                'file',
                'max:2048',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (strtolower($value->getClientOriginalExtension()) !== self::APPLE_KEY_EXTENSION) {
                        $fail(translate('File must be of type .p8'));
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'service.required' => translate('This login method cannot be tested here'),
            'service.in' => translate('This login method cannot be tested here'),
            'client_id.required' => translate('Enter the client ID to test the connection'),
            'client_secret.required' => translate('Enter the client secret to test the connection'),
            'team_id.required' => translate('Enter the team ID to test the connection'),
            'key_id.required' => translate('Enter the key ID to test the connection'),
            'redirect_url.required' => translate('Enter the redirect URL to test the connection'),
            'string' => translate('Every credential field must be text'),
            'max' => translate('A credential field may not be longer than 500 characters'),
            'service_file.required' => translate('Upload the key file to test the connection.'),
            'service_file.file' => translate('Upload the key file to test the connection.'),
            'service_file.max' => translate('The key file may not be larger than 2 MB'),
        ];
    }

    public function isAppleLogin(): bool
    {
        return $this->input('service') === SocialProfileService::MEDIUM_APPLE;
    }
}
