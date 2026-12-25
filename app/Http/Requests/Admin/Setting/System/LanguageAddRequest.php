<?php

namespace App\Http\Requests\Admin\Setting\System;

use App\Enums\LanguageList;
use App\Http\Requests\BaseRequest;
use App\Services\New\Language\LanguageService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class LanguageAddRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function __construct(
        private readonly LanguageService $languageService,
    ) {}

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', Rule::in(LanguageList::codes())],
            'name' => ['nullable', 'string', 'max:255'],
            'direction' => ['nullable', Rule::in([LanguageService::DIRECTION_LTR, LanguageService::DIRECTION_RTL])],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => translate('Please choose a language'),
            'code.string' => translate('Please choose a language from the list'),
            'code.in' => translate('Please choose a language from the list'),
            'name.string' => translate('Language name must be text'),
            'name.max' => translate('Language name may not be longer than 255 characters'),
            'direction.in' => translate('Please choose a valid direction'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $languages = $this->languageService->getList();
                $name = filled($this['name']) ? $this['name'] : (LanguageList::find(code: $this['code'])['name'] ?? '');

                if ($languages->pluck('code')->map(fn (mixed $code): string => LanguageList::canonical(code: (string) $code))->contains(LanguageList::canonical(code: (string) $this['code']))) {
                    $validator->errors()->add('code', translate('This language has already been added'));
                }

                if ($languages->pluck('name')->contains($name)) {
                    $validator->errors()->add('name', translate('The language name must be unique').'!');
                }
            },
        ];
    }
}
