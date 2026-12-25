<?php

namespace Modules\Courier\app\Http\Requests;

use Illuminate\Validation\Validator;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\app\ValueObjects\CourierOwner;

class TestCourierConnectionRequest extends SaveCourierProviderRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->filled('country')) {
            $this->merge(['country' => strtoupper(trim((string) $this->input('country')))]);
        }

        $this->merge(['credentials' => is_array($this->input('credentials')) ? $this->input('credentials') : []]);
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $registry = app(ProviderRegistry::class);
            $isConfigured = $registry->forOwner($this->testingOwner(registry: $registry))->isConfiguredWith(
                name: (string) $this->input('provider'),
                credentials: (array) $this->input('credentials'),
                country: $this->input('country'),
            );

            if (! $isConfigured) {
                $validator->errors()->add('credentials', translate('Fill in every required credential to test the connection.'));
            }
        }];
    }

    public function testingOwner(ProviderRegistry $registry): CourierOwner
    {
        $businessModule = (string) $this->input('business_module');

        return array_key_exists($businessModule, $registry->businessModules())
            ? $registry->owner()->inBusinessModule($businessModule)
            : $registry->owner();
    }
}
