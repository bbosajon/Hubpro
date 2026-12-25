<?php

namespace App\Http\Requests\Admin\Employee;

use App\Http\Requests\BaseRequest;
use App\Services\New\AdminRoleService;
use Illuminate\Validation\Rule;

class UpdateRequest extends BaseRequest
{
    protected $stopOnFirstFailure = false;

    public function rules(): array
    {
        $rules = [
            'name' => 'required',
            'role_id' => [
                'required',
                'integer',
                Rule::notIn([AdminRoleService::SUPER_ADMIN_ROLE_ID]),
                Rule::exists('admin_roles', 'id')->where(fn ($query) => $query
                    ->where('status', 1)
                    ->orWhereIn('id', fn ($current) => $current->select('admin_role_id')->from('admins')->where('id', $this->route('id')))),
            ],
            'email' => [
                'required',
                'email',
                Rule::unique('admins', 'email')->ignore($this->route('id')),
            ],
            'image' => getRulesStringForImageValidation(
                rules: ['sometimes', 'image'],
                skipMimes: ['.svg', '.gif'],
                maxSize: getFileUploadMaxSize(unit: 'kb'),
                isDisallowed: true
            ),
            'identity_image.*' => getRulesStringForImageValidation(
                rules: ['nullable'],
                skipMimes: ['.svg', '.gif'],
                maxSize: getFileUploadMaxSize(unit: 'kb'),
                isDisallowed: true
            ),
        ];
        if ($this['password']) {
            $rules['password'] = 'required|regex:/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*\W)(?!.*\s).{8,}$/|same:confirm_password';
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'name.required' => translate(':field is required', ['field' => translate('Name')]),
            'role_id.required' => translate(':field is required', ['field' => translate('Role')]),
            'role_id.integer' => translate('Choose a valid role'),
            'role_id.not_in' => translate('Choose a valid role'),
            'role_id.exists' => translate('Choose a valid role'),
            'email.required' => translate(':field is required', ['field' => translate('Email')]),
            'email.email' => translate('Email must be valid'),
            'email.unique' => translate('Email has already been taken'),
            'identity_image.*.mimes' => translate('Each identity image must be a file of type').getFileUploadFormats(skip: ['.svg', '.gif'], asMessage: true),
            'identity_image.*.max' => translate('Each identity image may not be greater than').getFileUploadMaxSize().'MB',
            'image.mimes' => translate('The image type must be').getFileUploadFormats(skip: ['.svg', '.gif'], asMessage: 'true'),
            'image.max' => translate('The image may not be greater than').getFileUploadMaxSize().'MB',
            'password.regex' => getPasswordComplexityMessage(),
        ];
    }
}
