<?php

namespace Modules\AI\app\Http\Requests\Shared\AuctionProduct;

use App\Http\Requests\BaseRequest;
use Modules\AI\app\Rules\ActiveLanguageCode;

class TitleFromImageRequest extends BaseRequest
{
    private const SKIPPED_FORMATS = ['.svg', '.webp'];

    public function rules(): array
    {
        return [
            'image' => getRulesStringForImageValidation(
                rules: ['required', 'image'],
                skipMimes: self::SKIPPED_FORMATS,
                maxSize: getFileUploadMaxSize(unit: 'kb'),
                isDisallowed: true,
            ),
            'langCode' => ['nullable', 'string', new ActiveLanguageCode],
        ];
    }

    public function messages(): array
    {
        return [
            'image.required' => translate('Image is required for analysis.'),
            'image.image' => translate('The uploaded file must be an image.'),
            'image.mimes' => translate('The image must be a file of type:').getFileUploadFormats(skip: self::SKIPPED_FORMATS, asMessage: true),
            'image.max' => translate('Image size must not exceed').getFileUploadMaxSize().' MB.',
            'langCode.string' => translate('Please choose a valid language'),
        ];
    }
}
