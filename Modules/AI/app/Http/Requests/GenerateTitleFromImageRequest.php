<?php

namespace Modules\AI\app\Http\Requests;

use Modules\AI\app\Rules\ActiveLanguageCode;

class GenerateTitleFromImageRequest extends ProductGenerationRequest
{
    public function rules(): array
    {
        return [
            'image' => 'required|image|mimes:jpeg,png,jpg,gif|max:1024',
            'langCode' => ['nullable', 'string', new ActiveLanguageCode],
        ];
    }

    public function messages(): array
    {
        return [
            'image.required' => translate('Image is required for analysis.'),
            'image.image' => translate('The uploaded file must be an image.'),
            'image.mimes' => translate('Only JPEG, PNG, JPG, and GIF images are allowed.'),
            'image.max' => translate('Image size must not exceed 1MB.'),
            'langCode.string' => translate('Please choose a valid language'),
        ];
    }
}
