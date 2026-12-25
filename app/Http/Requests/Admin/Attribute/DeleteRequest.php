<?php

namespace App\Http\Requests\Admin\Attribute;

use App\Http\Requests\BaseRequest;
use App\Services\New\AttributeService;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class DeleteRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    protected AttributeService $attributeService;

    protected ProductService $productService;

    public function __construct(AttributeService $attributeService, ProductRetailService $productService)
    {
        $this->attributeService = $attributeService;
        $this->productService = $productService;
    }

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', Rule::in($this->attributeService->getIds())],
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Attribute not found.'),
            'id.integer' => translate('Attribute not found.'),
            'id.in' => translate('Attribute not found.'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if ($this->productService->exists(params: [ProductService::FILTER_ATTRIBUTE_ID => (int) $this['id']])) {
                    $validator->errors()->add('id', translate('This attribute is used by products. Remove it from those products before deleting it.'));
                }
            },
        ];
    }
}
