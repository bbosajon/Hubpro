<?php

namespace Modules\Blog\app\Http\Requests\Admin\DownloadApp;

use Modules\Blog\app\Http\Requests\BaseRequest;

class UpdateRequest extends BaseRequest
{
    protected $stopOnFirstFailure = false;

    public function rules(): array
    {
        return [
            'title' => 'nullable|array',
            'title.*' => 'nullable|string|max:255',
            'sub_title' => 'nullable|array',
            'sub_title.*' => 'nullable|string|max:255',
            'google_app_status' => 'nullable|in:0,1',
            'apple_app_status' => 'nullable|in:0,1',
            'icon' => getRulesStringForImageValidation(rules: ['nullable', 'image'], skipMimes: ['.svg'], isDisallowed: true),
            'image' => getRulesStringForImageValidation(rules: ['nullable', 'image'], skipMimes: ['.svg'], isDisallowed: true),
        ];
    }

    public function messages(): array
    {
        return [
            'title.array' => translate('The title is not in a valid format'),
            'title.*.string' => translate('Please enter a valid title'),
            'title.*.max' => translate('The title may not be greater than 255 characters'),
            'sub_title.array' => translate('The sub title is not in a valid format'),
            'sub_title.*.string' => translate('Please enter a valid sub title'),
            'sub_title.*.max' => translate('The sub title may not be greater than 255 characters'),
            'google_app_status.in' => translate('The Google Play button status is not valid'),
            'apple_app_status.in' => translate('The App Store button status is not valid'),
            'icon.image' => translate('The icon must be an image file'),
            'icon.mimes' => translate('The icon must be one of these formats: :formats', ['formats' => getFileUploadFormats(skip: '.svg', asBladeMessage: true)]),
            'icon.max' => translate('The icon may not be greater than :size MB', ['size' => getFileUploadMaxSize()]),
            'image.image' => translate('The image must be an image file'),
            'image.mimes' => translate('The image must be one of these formats: :formats', ['formats' => getFileUploadFormats(skip: '.svg', asBladeMessage: true)]),
            'image.max' => translate('The image may not be greater than :size MB', ['size' => getFileUploadMaxSize()]),
        ];
    }
}
