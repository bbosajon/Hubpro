<?php

namespace App\Http\Requests\Admin\Brand;

use App\Http\Requests\BaseRequest;
use App\Services\New\BrandService;
use Illuminate\Validation\Validator;

class UpdateRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function __construct(
        private readonly BrandService $brandService,
    ) {}

    public function rules(): array
    {
        return [
            'name' => 'required|array',
            'image' => getRulesStringForImageValidation(
                rules: ['nullable', 'image'],
                skipMimes: ['.svg', '.gif'],
            ),
            'name.'.$this->defaultLanguageIndex() => 'required',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => translate('The name field is required'),
            'name.'.$this->defaultLanguageIndex().'.required' => translate('The name field is required'),
            'image.mimes' => translate('Brand image must be jpg jpeg png'),
            'image.max' => translate('Brand image must not exceed 2 MB'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $brandId = $this->route('id');
                $storedBusinessModule = $this->brandService->getBusinessModule($brandId);

                foreach ($this->submittedLocaleValues() as $index => $submitted) {
                    $isTaken = $this->brandService->isNameTaken(
                        name: $submitted['value'],
                        locale: $submitted['locale'],
                        excludeId: $brandId,
                        businessModule: $storedBusinessModule,
                    );

                    if ($isTaken) {
                        $validator->errors()->add('name.'.$index, $this->nameTakenMessage(locale: $submitted['locale']));
                    }
                }
            },
        ];
    }
}
