<?php

namespace App\Http\Requests\Admin\Profile;

use App\Http\Requests\BaseRequest;
use App\Services\New\AdminService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class UpdateRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (int) $this->route('id') === (int) auth('admin')->id();
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'name' => 'required',
            'email' => [
                'required',
                'email',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (app(AdminService::class)->isEmailTaken(email: (string) $value, exceptId: auth('admin')->id())) {
                        $fail(translate('Email has already been taken'));
                    }
                },
            ],
            'phone' => 'required|max:20|min:4',
            'current_password' => [
                $this->isEmailChange() ? 'required' : 'nullable',
                'current_password:admin',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => translate(':field is required', ['field' => translate('Name')]).'!',
            'email.required' => translate(':field is required', ['field' => translate('Email')]).'!',
            'email.email' => translate('Email must be valid'),
            'phone.required' => translate(':field is required', ['field' => translate('Phone number')]).'!',
            'phone.max' => translate('Enter a valid phone number of up to 20 characters.'),
            'phone.min' => translate('Phone number with a minimum length requirement of 4 characters'),
            'current_password.required' => translate(':field is required', ['field' => translate('Current password')]),
            'current_password.current_password' => translate('The current password is incorrect'),
        ];
    }

    private function isEmailChange(): bool
    {
        return (string) $this['email'] !== (string) auth('admin')->user()?->email;
    }
}
