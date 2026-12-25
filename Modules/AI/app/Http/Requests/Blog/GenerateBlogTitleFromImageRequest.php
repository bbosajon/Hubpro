<?php

namespace Modules\AI\app\Http\Requests\Blog;

use App\Traits\ResponseHandler;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Modules\AI\app\Rules\ActiveLanguageCode;

class GenerateBlogTitleFromImageRequest extends FormRequest
{
    use ResponseHandler;

    public function rules(): array
    {
        return [
            'description' => 'nullable|string',
            'image' => 'required|image|'.getFileUploadFormats(skip: '.svg', asRule: 'true').'|max:'.getFileUploadMaxSize(unit: 'kb'),
            'langCode' => ['nullable', 'string', new ActiveLanguageCode],
        ];
    }

    public function messages(): array
    {
        return [
            'description.string' => 'Description must be a string.',
            'image.image' => translate('The uploaded file must be an image.'),
            'image.mimes' => translate('Only :formats are allowed', ['formats' => getFileUploadFormats(skip: '.svg', asMessage: 'true')]),
            'image.max' => translate('Image size must not exceed 1MB.'),
            'langCode.string' => translate('Please choose a valid language'),
        ];
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(response()->json(['errors' => $this->errorProcessor($validator)]));
    }

    public function authorize(): bool
    {
        return true;
    }
}
