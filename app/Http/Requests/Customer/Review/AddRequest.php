<?php

namespace App\Http\Requests\Customer\Review;

use App\Http\Requests\BaseRequest;
use App\Services\New\ProductRetailService;
use Closure;

class AddRequest extends BaseRequest
{
    private const MAX_IMAGE_COUNT = 5;

    private const MAX_IMAGE_SIZE_KB = 2048;

    public function __construct(private readonly ProductRetailService $productService) {}

    public function rules(): array
    {
        return [
            'rating' => 'required|integer|between:1,5',
            'comment' => 'required|string',
            'product_id' => ['required', $this->storedProductRule()],
            'order_id' => 'required',
            'fileUpload' => ['nullable', 'array', 'max:'.self::MAX_IMAGE_COUNT],
            'fileUpload.*' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_IMAGE_SIZE_KB],
        ];
    }

    public function messages(): array
    {
        return [
            'rating.required' => translate('Please rate the quality').'!',
            'rating.integer' => translate('Please rate the quality between 1 and 5 stars'),
            'rating.between' => translate('Please rate the quality between 1 and 5 stars'),
            'comment.required' => translate('The comment is required').'!',
            'comment.string' => translate('The comment is required').'!',
            'product_id.required' => translate('Please select a product'),
            'order_id.required' => translate('Please select an order'),
            'fileUpload.array' => translate('Please upload a valid image'),
            'fileUpload.max' => translate('You can upload up to 5 images'),
            'fileUpload.*.image' => translate('Please upload a valid image'),
            'fileUpload.*.mimes' => translate('Please upload a valid image'),
            'fileUpload.*.max' => translate('Each image must be 2 MB or smaller'),
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('comment'))) {
            $this->merge(['comment' => strip_tags($this->input('comment'))]);
        }
    }

    private function storedProductRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_scalar($value) || ! $this->productService->existsInAnyBusinessModule(id: $value)) {
                $fail(translate('Product not found'));
            }
        };
    }
}
