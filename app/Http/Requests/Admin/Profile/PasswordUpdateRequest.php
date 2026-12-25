<?php

namespace App\Http\Requests\Admin\Profile;

use App\Http\Requests\BaseRequest;
use Illuminate\Contracts\Validation\ValidationRule;

class PasswordUpdateRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (int) $this->route('id') === (int) auth('admin')->id();
    }

    /** @return array<string, ValidationRule|array|string> */
    public function rules(): array
    {
        return [
            'current_password' => 'required|current_password:admin',
            'password' => 'required|regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*\W)(?!.*\s).{8,}$/|same:confirm_password',
            'confirm_password' => 'required',
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => translate(':field is required', ['field' => translate('Current password')]),
            'current_password.current_password' => translate('The current password is incorrect'),
            'password.required' => translate(':field is required', ['field' => translate('Password')]),
            'confirm_password.required' => translate(':field is required', ['field' => translate('Confirm password')]),
            'password.same' => translate('The password and confirm password must match'),
            'password.regex' => getPasswordComplexityMessage(),
        ];
    }
}
