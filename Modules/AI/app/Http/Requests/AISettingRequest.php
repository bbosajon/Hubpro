<?php

namespace Modules\AI\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\AI\app\Services\New\AISettingService;

class AISettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $stored = app(AISettingService::class)->findBy(params: []);

        foreach (['api_key', 'organization_id'] as $field) {
            if (blank($this->input($field)) && filled($stored?->{$field})) {
                $this->merge([$field => $stored->{$field}]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'api_key' => ['nullable', 'required_if:status,1', 'string'],
            'organization_id' => ['nullable', 'required_if:status,1', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'api_key.required_if' => translate('The API Key is required when status is enabled.'),
            'organization_id.required_if' => translate('The Organization ID is required when status is enabled.'),
        ];
    }
}
