<?php

namespace Modules\AI\app\Http\Requests;

use Modules\AI\app\Rules\ActiveLanguageCode;

class ProductDescriptionAutoFillRequest extends ProductGenerationRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'langCode' => ['nullable', 'string', new ActiveLanguageCode],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => translate('Product name is required to generate description'),
            'name.string' => translate('Product name is required to generate description'),
            'name.max' => translate('Product name cannot be longer than 255 characters'),
            'langCode.string' => translate('Please choose a valid language'),
        ];
    }
}
