<?php

namespace App\Http\Requests\Admin\Attribute;

use App\Http\Requests\BaseRequest;
use App\Services\New\AttributeService;
use Illuminate\Validation\Validator;

class UpdateRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function __construct(
        private readonly AttributeService $attributeService,
    ) {}

    public function rules(): array
    {
        return [
            'name' => 'required|array',
            'name.'.$this->defaultLanguageIndex() => 'required',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => translate('The name field is required!'),
            'name.array' => translate('Please enter the attribute name for each language.'),
            'name.'.$this->defaultLanguageIndex().'.required' => translate('Please enter an attribute name.'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if (is_null($this['name'][$this->defaultLanguageIndex()] ?? null)) {
                    $validator->errors()->add(
                        'name', translate('Name field is required').'!'
                    );
                }

                foreach ($this->submittedLocaleValues() as $index => $submitted) {
                    if ($this->attributeService->isNameTaken(name: $submitted['value'], locale: $submitted['locale'], excludeId: $this->route('id'))) {
                        $validator->errors()->add('name.'.$index, $this->nameTakenMessage(locale: $submitted['locale']));
                    }
                }
            },
        ];
    }
}
