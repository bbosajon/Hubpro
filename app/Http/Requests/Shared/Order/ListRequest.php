<?php

namespace App\Http\Requests\Shared\Order;

use App\Http\Requests\BaseRequest;
use Illuminate\Contracts\Validation\ValidationRule;

class ListRequest extends BaseRequest
{
    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'date_type' => ['nullable', 'string'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'date_type.string' => translate('Choose a valid date range'),
            'from.date' => translate('Enter a valid start date'),
            'to.date' => translate('Enter a valid end date'),
        ];
    }
}
