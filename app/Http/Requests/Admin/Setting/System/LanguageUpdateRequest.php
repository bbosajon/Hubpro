<?php

namespace App\Http\Requests\Admin\Setting\System;

use App\Http\Requests\BaseRequest;
use App\Services\New\Language\LanguageService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class LanguageUpdateRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function __construct(
        private readonly LanguageService $languageService,
    ) {}

    public function rules(): array
    {
        return [
            'code' => ['required', 'string'],
            'name' => ['required', 'string', 'max:255'],
            'direction' => ['nullable', Rule::in([LanguageService::DIRECTION_LTR, LanguageService::DIRECTION_RTL])],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => translate('Language code field is required!'),
            'code.string' => translate('Language code field is required!'),
            'name.required' => translate('Language name field is required!'),
            'name.string' => translate('Language name must be text'),
            'name.max' => translate('Language name may not be longer than 255 characters'),
            'direction.in' => translate('Please choose a valid direction'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $namesake = $this->languageService->findBy(params: ['name' => $this['name']]);

                if ($namesake !== null && $namesake['code'] != $this['code']) {
                    $validator->errors()->add('name', translate('The language name must be unique').'!');
                }
            },
        ];
    }
}
