<?php

namespace Modules\AI\app\Http\Requests\Blog;

use App\Traits\ResponseHandler;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Modules\AI\app\Rules\ActiveLanguageCode;

class BlogDescriptionRequest extends FormRequest
{
    use ResponseHandler;

    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'langCode' => ['nullable', 'string', new ActiveLanguageCode],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => translate('Blog title is required to generate description'),
            'langCode.string' => translate('Please choose a valid language'),
        ];
    }

    public function authorize(): bool
    {
        return true;
    }

    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(response()->json(['errors' => $this->errorProcessor($validator)]));
    }
}
