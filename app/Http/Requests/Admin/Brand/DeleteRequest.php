<?php

namespace App\Http\Requests\Admin\Brand;

use App\Http\Requests\BaseRequest;
use App\Services\New\BrandService;
use App\Services\New\ProductRetailService;
use App\Services\New\ProductService;
use Illuminate\Validation\Rule;

class DeleteRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    protected BrandService $brandService;

    protected ProductService $productService;

    private ?array $brandIds = null;

    public function __construct(BrandService $brandService, ProductRetailService $productService)
    {
        $this->brandService = $brandService;
        $this->productService = $productService;
    }

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', Rule::in($this->brandIds())],
            'brand_id' => [
                Rule::requiredIf(fn (): bool => $this->hasProducts()),
                'nullable',
                'integer',
                'different:id',
                Rule::in($this->brandIds()),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => translate('Brand not found.'),
            'id.integer' => translate('Brand not found.'),
            'id.in' => translate('Brand not found.'),
            'brand_id.required' => translate('This brand has products. Select a brand to move them to before deleting it.'),
            'brand_id.integer' => translate('Select a valid brand to move the products to.'),
            'brand_id.different' => translate('Select a different brand to move the products to.'),
            'brand_id.in' => translate('Select a valid brand to move the products to.'),
        ];
    }

    private function hasProducts(): bool
    {
        return $this->productService->exists(params: ['brand_id' => (int) $this['id']]);
    }

    private function brandIds(): array
    {
        return $this->brandIds ??= $this->brandService->getIds();
    }
}
