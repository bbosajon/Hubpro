<?php

namespace Modules\Blog\app\Http\Requests\Admin\Blog;

use Illuminate\Validation\Validator;
use Modules\Blog\app\Http\Requests\BaseRequest;

class AddRequest extends BaseRequest
{
    protected $stopOnFirstFailure = false;

    public function rules(): array
    {
        return [
            'title' => 'required|array',
            'description' => 'required|array',
            'image' => getRulesStringForImageValidation(rules: ['required', 'image'], skipMimes: ['.svg'], isDisallowed: true),
            'meta_image' => getRulesStringForImageValidation(rules: ['nullable', 'image'], skipMimes: ['.svg'], isDisallowed: true),
            'writer' => 'nullable|string|max:255',
            'category_id' => 'nullable|integer|exists:blog_categories,id',
            'publish_date' => 'nullable|date',
        ];
    }

    public function messages(): array
    {
        $messages = [
            'title.required' => translate('The title field is required'),
            'title.string' => translate('Please enter a valid title'),
            'title.max' => translate('The title may not be greater than 255 characters'),
            'description.required' => translate('The description field is required'),
            'description.array' => translate('The description is not in a valid format'),
            'image.required' => translate('The image field is required'),
            'image.image' => translate('The image must be an image file'),
            'image.mimes' => translate('The image must be one of these formats: :formats', ['formats' => getFileUploadFormats(skip: '.svg', asBladeMessage: true)]),
            'image.max' => translate('The image may not be greater than :size MB', ['size' => getFileUploadMaxSize()]),
            'meta_image.image' => translate('The meta image must be an image file'),
            'meta_image.mimes' => translate('The meta image must be one of these formats: :formats', ['formats' => getFileUploadFormats(skip: '.svg', asBladeMessage: true)]),
            'meta_image.max' => translate('The meta image may not be greater than :size MB', ['size' => getFileUploadMaxSize()]),
            'writer.string' => translate('Please enter a valid writer name'),
            'writer.max' => translate('The writer may not be greater than 255 characters'),
            'category_id.integer' => translate('Please select a valid category'),
            'category_id.exists' => translate('The selected category is not valid'),
            'publish_date.date' => translate('The publish date is not a valid date'),
        ];

        foreach (array_keys($this['lang']) as $locale) {
            $languageName = $this->getLanguageName(code: $locale);
            if ($locale === getSystemDefaultLanguage()) {
                $messages["title.$locale.required"] = translate('The title in :language is required', ['language' => $languageName]);
                $messages["description.$locale.required"] = translate('The description in :language is required', ['language' => $languageName]);
            }
            $messages["title.$locale.string"] = translate('The title in :language must be a string', ['language' => $languageName]);
            $messages["title.$locale.max"] = translate('The title in :language may not exceed 255 characters', ['language' => $languageName]);
            $messages["description.$locale.string"] = translate('The description in :language must be a string', ['language' => $languageName]);
        }

        return $messages;
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $description = $this->input('description');

                if (is_array($description)) {
                    $defaultDescription = $description[getSystemDefaultLanguage()] ?? null;
                    $cleanedDescription = is_string($defaultDescription) ? trim(strip_tags($defaultDescription)) : null;
                } else {
                    $cleanedDescription = is_string($description) ? trim(strip_tags($description)) : null;
                }

                if (is_null($this['title'][getSystemDefaultLanguage()] ?? null)) {
                    $validator->errors()->add(
                        'title', translate('Title field is required').'!'
                    );
                }
                if (empty($cleanedDescription)) {
                    $validator->errors()->add(
                        'description',
                        translate(':field is required', ['field' => translate('Description')]).'!'
                    );
                }
            },
        ];
    }

    public function getLanguageName($code): mixed
    {
        $name = 'english';
        foreach (getWebConfig('language') as $language) {
            if ($language['code'] == $code) {
                $name = $language['name'];
            }
        }

        return $name;
    }
}
