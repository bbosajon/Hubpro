<?php

namespace App\Http\Requests\Customer\Order;

use App\Http\Requests\BaseRequest;
use Illuminate\Contracts\Validation\ValidationRule;

class RefundAddRequest extends BaseRequest
{
    private const MAX_IMAGE_COUNT = 5;

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'order_details_id' => 'required',
            'amount' => 'required',
            'refund_reason' => 'required',
            'images' => 'nullable|array|max:'.self::MAX_IMAGE_COUNT,
            'images.*' => getRulesStringForImageValidation(
                rules: ['nullable'],
                skipMimes: ['.svg'],
                maxSize: getFileUploadMaxSize(unit: 'kb'),
                isDisallowed: true
            ),
        ];
    }

    public function messages(): array
    {
        return [
            'order_details_id.required' => translate('Order item is required'),
            'amount.required' => translate(':field is required', ['field' => translate('Amount')]),
            'refund_reason.required' => translate('Refund reason is required'),
            'images.array' => translate('Please upload a valid image'),
            'images.max' => translate('You can upload up to :count images', ['count' => self::MAX_IMAGE_COUNT]),
            'images.*.mimes' => translate('Image type must be').': '.getFileUploadFormats(skip: ['.svg'], asMessage: true),
            'images.*.max' => translate('Image size must not exceed').' '.getFileUploadMaxSize().'MB',
        ];
    }
}
