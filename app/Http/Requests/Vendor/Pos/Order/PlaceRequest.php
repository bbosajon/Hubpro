<?php

namespace App\Http\Requests\Vendor\Pos\Order;

use App\Http\Requests\Shared\Pos\Order\PlaceRequest as SharedPlaceRequest;
use App\Services\New\Pos\PosCartService;
use Illuminate\Validation\Rule;

class PlaceRequest extends SharedPlaceRequest
{
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in([PosCartService::PAYMENT_TYPE_CASH, PosCartService::PAYMENT_TYPE_CARD])],
        ] + parent::rules();
    }

    public function messages(): array
    {
        return [
            'type.in' => translate('Payment type must be cash or card'),
        ] + parent::messages();
    }
}
