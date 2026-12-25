<?php

namespace App\Http\Requests\Deliveryman\Auth;

use App\Http\Requests\BaseRequest;

class LoginRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'country_code' => 'nullable|string|max:20',
            'phone' => 'required|string|max:20',
            'password' => 'required|string|min:8',
        ];
    }

    public function messages(): array
    {
        return [
            'country_code.max' => translate('Country code must not be longer than 20 characters'),
            'phone.required' => translate('Phone number is required'),
            'phone.max' => translate('Phone number must not be longer than 20 characters'),
            'password.required' => translate('Password is required'),
            'password.min' => translate('Password must be at least 8 characters'),
        ];
    }
}
