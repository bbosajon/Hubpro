<?php

namespace App\Http\Requests\Admin\Brand;

use App\Http\Requests\BaseRequest;
use App\Services\New\BrandService;
use Illuminate\Validation\Validator;

class AddRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function __construct(
        private readonly BrandService $brandService,
    ) {}

    public function rules(): array
    {
        return [
            'name' => 'required|array',
            'name.'.$this->defaultLanguageIndex() => 'required',
            'image' => getRulesStringForImageValidation(
                rules: ['required', 'image'],
                skipMimes: ['.svg', '.gif'],
            ),
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => translate('The name field is required'),
            'name.'.$this->defaultLanguageIndex().'.required' => translate('The name field is required'),
            'image.required' => translate('The image is required'),
            'image.mimes' => translate('Brand image must be jpg jpeg png webp'),
            'image.max' => translate('Brand image must not exceed 2 MB'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                foreach ($this->submittedLocaleValues() as $index => $submitted) {
                    if ($this->brandService->isNameTaken(name: $submitted['value'], locale: $submitted['locale'])) {
                        $validator->errors()->add('name.'.$index, $this->nameTakenMessage(locale: $submitted['locale']));
                    }
                }
            },
        ];
    }
}
