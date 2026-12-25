<?php

namespace App\Http\Requests\Shared\Pos\Product;

use App\Http\Requests\BaseRequest;
use App\Services\New\ProductRetailService;
use Illuminate\Validation\Validator;

class QuickViewRequest extends BaseRequest
{
    public function __construct(
        private readonly ProductRetailService $productService,
    ) {}

    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'product_id.required' => translate(':field is required', ['field' => translate('Product')]),
            'product_id.integer' => translate(':field must be a valid product', ['field' => translate('Product')]),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('product_id') || ! $this->filled('product_id') || $this->isVendorPanelRequest()) {
                    return;
                }

                if ($this->productService->find(id: $this->input('product_id')) === null) {
                    $validator->errors()->add('product_id', translate('Selected product could not be found'));
                }
            },
        ];
    }
}
