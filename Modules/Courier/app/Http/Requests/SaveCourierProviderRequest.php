<?php

namespace Modules\Courier\app\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Courier\app\Rules\PublicHttpsUrl;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\app\ValueObjects\CourierOwner;

class SaveCourierProviderRequest extends FormRequest
{
    private const API_PATH = 'api/*';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('country')) {
            $this->merge(['country' => strtoupper(trim((string) $this->input('country')))]);
        }

        if ($this->is(self::API_PATH) && is_array($this->input('credentials'))) {
            $registry = app(ProviderRegistry::class);

            $this->merge(['credentials' => $registry->mergeCredentials(
                provider: (string) $this->input('provider'),
                submitted: $this->input('credentials'),
                owner: $this->savingOwner($registry),
            )]);
        }
    }

    private function savingOwner(ProviderRegistry $registry): CourierOwner
    {
        $controller = (string) $this->route()?->getControllerClass();

        return str_contains($controller, '\\Wholesale\\')
            ? $registry->owner()->inBusinessModule(CourierOwner::BUSINESS_MODULE_WHOLESALE)
            : $registry->owner();
    }

    public function rules(): array
    {
        $registry = app(ProviderRegistry::class);
        $provider = (string) $this->input('provider');

        $rules = [
            'provider' => ['required', 'string', Rule::in($registry->available())],
            'is_enabled' => ['nullable', 'boolean'],
            'environment' => ['nullable', 'string'],
            'country' => ['nullable', 'string'],
            'credentials' => ['nullable', 'array'],
            ...$this->businessModuleRules($registry),
        ];

        if (! $registry->has($provider)) {
            return $rules;
        }

        $driver = $registry->driver($provider);
        $driver->setCountry($this->input('country'));

        return [
            ...$rules,
            'environment' => ['nullable', 'string', Rule::in($driver->environments())],
            'country' => ['nullable', 'string', Rule::in($driver->supportedCountries())],
            ...$this->credentialRules($driver->credentialFields()),
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || ! $this->boolean('is_enabled')) {
                return;
            }

            $registry = app(ProviderRegistry::class);
            $savingRegistry = $registry->forOwner($this->savingOwner($registry));

            $isConfigured = $savingRegistry->isConfiguredWith(
                name: (string) $this->input('provider'),
                credentials: $this->has('credentials') ? (array) $this->input('credentials') : null,
                country: $this->input('country'),
            );

            if (! $isConfigured) {
                $validator->errors()->add('is_enabled', translate('Fill in every required credential before turning on this delivery partner.'));
            }
        }];
    }

    public function messages(): array
    {
        return [
            'business_module.string' => translate('Please choose the business module these delivery partner settings belong to.'),
            'business_module.in' => translate('The selected business module is not available for delivery partners.'),
        ];
    }

    private function businessModuleRules(ProviderRegistry $registry): array
    {
        if ($this->is(self::API_PATH)) {
            return [];
        }

        return ['business_module' => ['nullable', 'string', Rule::in(array_keys($registry->businessModules()))]];
    }

    public function attributes(): array
    {
        $registry = app(ProviderRegistry::class);
        $provider = (string) $this->input('provider');

        $attributes = [
            'provider' => 'Delivery Partner',
            'is_enabled' => 'Status',
            'environment' => 'Environment',
            'country' => 'Operating Country',
        ];

        if (! $registry->has($provider)) {
            return $attributes;
        }

        foreach ($registry->driver($provider)->credentialFields() as $field) {
            $attributes['credentials.'.$field['key']] = $field['label'];
        }

        return $attributes;
    }

    private function credentialRules(array $fields): array
    {
        if (! $this->has('credentials')) {
            return [];
        }

        $rules = [];

        foreach ($fields as $field) {
            $fieldRules = [
                empty($field['required']) ? 'nullable' : 'required',
                'string',
                'max:1000',
            ];

            if (($field['type'] ?? 'text') === 'select') {
                $fieldRules[] = Rule::in(array_column($field['options'] ?? [], 'id'));
            }

            if (str_ends_with((string) $field['key'], 'base_url')) {
                $fieldRules[] = new PublicHttpsUrl;
            }

            $rules['credentials.'.$field['key']] = $fieldRules;
        }

        return $rules;
    }
}
