<?php

namespace App\Http\Requests\Customer\Order;

use App\Http\Requests\BaseRequest;

class TrackOrderIndexRequest extends BaseRequest
{
    public const FIELD_MAX_LENGTH = 20;

    protected $redirectRoute = 'track-order.index';

    public function rules(): array
    {
        return [
            'order_id' => 'nullable|string|max:'.self::FIELD_MAX_LENGTH,
            'phone_number' => 'nullable|string|max:'.self::FIELD_MAX_LENGTH,
        ];
    }

    public function messages(): array
    {
        return [
            'order_id.string' => translate('Enter a valid order ID'),
            'order_id.max' => translate('Enter a valid order ID'),
            'phone_number.string' => translate('Enter a valid phone number'),
            'phone_number.max' => translate('The phone number may not be greater than 20 characters'),
        ];
    }
}
