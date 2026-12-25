<?php

namespace App\Http\Requests\Shared\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Http\Requests\BaseRequest;
use App\Services\BusinessModule\BusinessModuleManager;
use Illuminate\Validation\Rule;

class SearchRequest extends BaseRequest
{
    private const MAX_PAGE = 20;

    public function rules(): array
    {
        return [
            'keyword' => ['nullable', 'string', 'max:255'],
            'business_module' => ['nullable', Rule::in(BusinessModule::values())],
            'type' => ['nullable', 'string', 'max:60', 'regex:/^[a-z_]+$/'],
            'page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE],
        ];
    }

    public function messages(): array
    {
        return [
            'keyword.string' => translate('Please enter a valid search keyword'),
            'keyword.max' => translate('A keyword cannot be longer than 255 characters'),
            'business_module.in' => translate('Invalid business module selected!'),
            'type.string' => translate('The search result type is invalid'),
            'type.max' => translate('The search result type is invalid'),
            'type.regex' => translate('The search result type is invalid'),
            'page.integer' => translate('The result page must be a number'),
            'page.min' => translate('The result page must be at least 1'),
            'page.max' => translate('The result page cannot be higher than :max', ['max' => self::MAX_PAGE]),
        ];
    }

    public function searchKeyword(): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $this->validated('keyword')));
    }

    public function resultType(): ?string
    {
        $type = $this->validated('type');

        return is_string($type) && $type !== '' ? $type : null;
    }

    public function resultPage(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function resolvedBusinessModule(BusinessModuleManager $manager): string
    {
        $postedModule = $this->validated('business_module');

        return is_string($postedModule) && array_key_exists($postedModule, $manager->permittedBusinessModules())
            ? $postedModule
            : $manager->activeKey();
    }
}
