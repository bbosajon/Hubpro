<?php

namespace App\Http\Requests\Admin\Vendor\CommissionDuePayment;

use App\Http\Requests\BaseRequest;

class RejectRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'rejection_note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'rejection_note.string' => translate('Please enter a valid note'),
            'rejection_note.max' => translate('The note may not be longer than 500 characters'),
        ];
    }
}
