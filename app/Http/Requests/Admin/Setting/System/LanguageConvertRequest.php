<?php

namespace App\Http\Requests\Admin\Setting\System;

use App\Enums\LanguageList;
use App\Http\Requests\BaseRequest;
use App\Services\New\Language\LanguageService;
use Illuminate\Validation\Rule;

class LanguageConvertRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function __construct(
        private readonly LanguageService $languageService,
    ) {}

    public function rules(): array
    {
        return [
            'from' => ['required', 'string', Rule::in($this->languageService->getList()->pluck('code')->all())],
            'to' => ['required', 'string', Rule::in(LanguageList::codes())],
        ];
    }

    public function messages(): array
    {
        return [
            'from.required' => translate('Language to convert is missing'),
            'from.string' => translate('Language to convert is missing'),
            'from.in' => translate('This language no longer exists'),
            'to.required' => translate('Please choose a language'),
            'to.string' => translate('Please choose a language from the list'),
            'to.in' => translate('Please choose a language from the list'),
        ];
    }
}
