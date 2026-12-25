<?php

namespace Modules\AI\app\Http\Requests;

use Modules\AI\app\Rules\ActiveLanguageCode;

class ProductVariationSetupAutoFillRequest extends ProductGenerationRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'description' => 'required',
            'langCode' => ['nullable', 'string', new ActiveLanguageCode],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => translate('Product name is required to generate product variation'),
            'name.string' => translate('Product name is required to generate product variation'),
            'name.max' => translate('Product name cannot be longer than 255 characters'),
            'description.required' => translate('Product description is required to generate product variation'),
            'langCode.string' => translate('Please choose a valid language'),
        ];
    }
}
