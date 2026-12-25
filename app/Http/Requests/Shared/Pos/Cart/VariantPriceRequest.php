<?php

namespace App\Http\Requests\Shared\Pos\Cart;

use App\Http\Requests\BaseRequest;
use App\Services\New\ProductRetailService;
use Illuminate\Validation\Validator;

class VariantPriceRequest extends BaseRequest
{
    public function __construct(
        private readonly ProductRetailService $productService,
    ) {}

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate(':field is required', ['field' => translate('Product')]),
            'id.integer' => translate(':field must be a valid product', ['field' => translate('Product')]),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('id') || ! $this->filled('id') || $this->isVendorPanelRequest()) {
                    return;
                }

                if ($this->productService->find(id: $this->input('id')) === null) {
                    $validator->errors()->add('id', translate('Selected product could not be found'));
                }
            },
        ];
    }
}
