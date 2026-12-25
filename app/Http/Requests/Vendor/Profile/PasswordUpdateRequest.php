<?php

namespace App\Http\Requests\Vendor\Profile;

use App\Http\Requests\BaseRequest;

class PasswordUpdateRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'password' => 'required|regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*\W)(?!.*\s).{8,}$/|same:confirm_password',
            'confirm_password' => 'required',
        ];
    }

    public function messages(): array
    {
        return [
            'password.required' => translate('The password field is required'),
            'confirm_password.required' => translate('The confirm password field is required'),
            'password.same' => translate('The password and confirm password must match'),
            'password.regex' => getPasswordComplexityMessage(),
        ];
    }
}
